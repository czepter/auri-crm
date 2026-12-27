<?php

namespace App\Quotes\Actions;

use App\Crm\Models\Contact;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Documents\Support\DocumentMergeData;
use App\Documents\Support\DocumentRenderer;
use App\Documents\Support\InlineHtmlSanitizer;
use App\Documents\Support\MergeFieldResolver;
use App\Models\StudioSettings;
use App\Quotes\Enums\DiscountType;
use App\Quotes\Enums\QuoteLayout;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Quotes\Support\DiscountCalculator;
use App\Quotes\Support\Layouts\ClassicQuoteLayout;
use App\Quotes\Support\Layouts\HeaderBandQuoteLayout;
use App\Quotes\Support\Layouts\LetterheadQuoteLayout;
use App\Quotes\Support\Layouts\LetterQuoteLayout;
use App\Quotes\Support\Layouts\MinimalQuoteLayout;
use App\Quotes\Support\Layouts\QuoteLayoutRenderer;
use App\Quotes\Support\Layouts\StructuredQuoteLayout;
use App\Quotes\Support\QuoteRange;
use App\Quotes\Support\VatLines;
use App\Support\GotenbergClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;

/**
 * Der Weg, den RenderInvoiceJob schon geht: Vorlage,
 * MergeFieldResolver, DocumentRenderer, Gotenberg. Was hier dazukommt, ist
 * das, was keine Vorlage tragen kann — die Positionen und die Summen des
 * Angebots selbst, zwischen Einleitung und Schluss.
 *
 * ponytail: rendert bei jedem Download neu statt einmal in den Speicher.
 * Ein Angebot ist nach dem Versenden unveränderlich (Quote::booted()), die
 * Bytes sind also bei jedem Lauf dieselben. Eine artifact_path-Spalte lohnt
 * erst, wenn der Gotenberg-Aufruf pro Klick weh tut.
 */
class RenderQuotePdf
{
    public function __construct(
        private readonly GotenbergClient $gotenberg,
        private readonly DocumentMergeData $mergeData,
        private readonly DocumentRenderer $renderer,
    ) {}

    public function __invoke(Quote $quote): string
    {
        return $this->gotenberg->htmlToPdf($this->html($quote));
    }

    /**
     * @return array{merge_data: array<string, mixed>, template_body: string, layout: ?string, letterhead_html: string, footer_html: string, recipient: array{name: ?string, street: ?string, postcode: ?string, city: ?string}}
     */
    public function snapshot(Quote $quote): array
    {
        if ($quote->vat_mode === null) {
            $quote = (clone $quote)->forceFill(Quote::computeVat($quote->net, $quote->items, $quote->vatTime()));
        }

        if ($quote->recipient_street === null && $quote->recipient_postcode === null && $quote->recipient_city === null) {
            $contact = $quote->recipientContact ?? $quote->case->primaryContact();
            $recipient = [
                'name' => $contact?->name,
                'street' => $contact?->street,
                'postcode' => $contact?->postcode,
                'city' => $contact?->city,
            ];
        } else {
            $recipient = [
                'name' => $quote->recipientContact?->name,
                'street' => $quote->recipient_street,
                'postcode' => $quote->recipient_postcode,
                'city' => $quote->recipient_city,
            ];
        }

        // latestQuote filters by whereNotNull('sent_at'), which has not landed in Postgres yet while sending.
        $project = (clone $quote->case)->setRelation('latestQuote', $quote);
        $template = DocumentTemplate::query()
            ->current()
            ->ofType(DocumentTemplateType::Quote)
            ->forShootKind($project->primaryShoot?->kind)
            ->orderBy('id')
            ->first();
        $settings = StudioSettings::current();

        return [
            'merge_data' => $this->mergeData->forCase($project),
            'template_body' => $template?->body ?? '',
            'layout' => $settings->document_layout,
            'letterhead_html' => $settings->document_letterhead_html ?: $this->logoHtml($settings->logo_path),
            'footer_html' => $settings->document_footer_html ?? '',
            'recipient' => $recipient,
        ];
    }

    public function html(Quote $quote, ?QuoteLayout $layoutOverride = null): string
    {
        $snapshot = $quote->status !== QuoteStatus::Draft && is_array($quote->pdf_snapshot)
            ? $quote->pdf_snapshot
            : null;
        $quote = $quote->asSeenByClient();

        if ($quote->vat_mode === null) {
            $quote = clone $quote;
            $quote->forceFill(Quote::computeVat($quote->net, $quote->items, $quote->vatTime()));
        }

        if ($snapshot !== null) {
            $quote = clone $quote;
            $recipient = $snapshot['recipient'] ?? [];
            $quote->setRelation(
                'recipientContact',
                ($recipient['name'] ?? null) === null ? null : (new Contact)->forceFill(['name' => $recipient['name']]),
            );
            $quote->forceFill([
                'recipient_street' => $recipient['street'] ?? null,
                'recipient_postcode' => $recipient['postcode'] ?? null,
                'recipient_city' => $recipient['city'] ?? null,
            ]);
            $data = $snapshot['merge_data'] ?? [];
            $rawTemplateBody = $snapshot['template_body'] ?? '';
        } else {
            if ($quote->recipient_street === null && $quote->recipient_postcode === null && $quote->recipient_city === null) {
                $quote = clone $quote;
                $contact = $quote->recipientContact ?? $quote->case->primaryContact();
                $quote->setRelation('recipientContact', $contact);
                $quote->forceFill([
                    'recipient_street' => $contact?->street,
                    'recipient_postcode' => $contact?->postcode,
                    'recipient_city' => $contact?->city,
                ]);
            }

            $project = $quote->case;
            $data = $this->mergeData->forCase($project);

            $template = DocumentTemplate::query()
                ->current()
                ->ofType(DocumentTemplateType::Quote)
                ->forShootKind($project->primaryShoot?->kind)
                ->orderBy('id')
                ->first();
            $rawTemplateBody = $template?->body ?? '';
        }

        $templateBody = MergeFieldResolver::resolve($rawTemplateBody, $data, escape: true)
            .$this->letter($quote->intro, $data);

        $layout = $layoutOverride ?? ($snapshot !== null ? QuoteLayout::tryFrom((string) ($snapshot['layout'] ?? '')) : null);

        $body = $quote->isConfigurable()
            ? $this->recipient($quote).$templateBody.$this->sliderItems($quote)
            : $this->layoutRenderer($layout)->render($quote, $data, $templateBody);

        $body .= $this->paymentStages($quote);
        $body .= $this->letter($quote->outro, $data);

        if ($snapshot !== null) {
            return StudioSettings::withUnsaved([
                'document_letterhead_html' => $snapshot['letterhead_html'] ?? '',
                'document_footer_html' => $snapshot['footer_html'] ?? '',
                'logo_path' => null,
            ], fn () => $this->renderer->wrap(DocumentTemplateType::Quote, $body, trim('Angebot '.$quote->number)));
        }

        return $this->renderer->wrap(DocumentTemplateType::Quote, $body, trim('Angebot '.$quote->number));
    }

    private function logoHtml(?string $path): string
    {
        $disk = Storage::disk('documents');

        if ($path === null || ! $disk->exists($path)) {
            return '';
        }

        $source = 'data:'.$disk->mimeType($path).';base64,'.base64_encode($disk->get($path));

        return '<img class="doc-logo" src="'.$source.'" alt="">';
    }

    private function layoutRenderer(?QuoteLayout $override = null): QuoteLayoutRenderer
    {
        $layout = $override ?? QuoteLayout::tryFrom(StudioSettings::current()->document_layout) ?? QuoteLayout::Classic;

        return match ($layout) {
            QuoteLayout::Classic => new ClassicQuoteLayout,
            QuoteLayout::Minimal => new MinimalQuoteLayout,
            QuoteLayout::Letter => new LetterQuoteLayout,
            QuoteLayout::HeaderBand => new HeaderBandQuoteLayout,
            QuoteLayout::Structured => new StructuredQuoteLayout,
            QuoteLayout::Letterhead => new LetterheadQuoteLayout,
        };
    }

    /**
     * Name kommt aus der Kontakt-Relation (das Angebot speichert ihn nicht),
     * Straße/PLZ/Ort aus den eigenen Spalten des Angebots — ein Umzug nach
     * dem Versenden darf das verschickte Dokument nicht mehr ändern.
     */
    private function recipient(Quote $quote): string
    {
        $name = $quote->recipientContact?->name;

        if ($name === null) {
            return '';
        }

        $lines = [e($name)];

        if ($quote->recipient_street !== null) {
            $lines[] = e($quote->recipient_street);
        }

        $cityLine = trim(($quote->recipient_postcode ?? '').' '.($quote->recipient_city ?? ''));

        if ($cityLine !== '') {
            $lines[] = e($cityLine);
        }

        return '<p>'.implode('<br>', $lines).'</p>';
    }

    /** #480: Editor.js-HTML, bereinigt wie beim Speichern; die Felder escaped. */
    private function letter(?string $html, array $data): string
    {
        return MergeFieldResolver::resolve(InlineHtmlSanitizer::letter($html) ?? '', $data, escape: true);
    }

    /**
     * The same split CreatePaymentPlan uses at booking (PaymentStageSplitter),
     * against the quote's own would-be gross total — so a client reading the
     * quote sees the same shares the plan eventually charges, not a second
     * arithmetic invented for the document.
     */
    private function paymentStages(Quote $quote): string
    {
        if ($quote->paymentStages->isEmpty()) {
            return '';
        }

        $rows = $quote->paymentSplit();

        if ($rows === []) {
            return '';
        }

        $body = collect($rows)->map(fn (array $row) => $this->row(e($row['label']), $this->money($row['amount'])))->implode('');

        return '<table class="doc-table"><thead><tr><th colspan="2">Zahlungsplan</th></tr></thead><tbody>'.$body.'</tbody></table>';
    }

    private function sliderItems(Quote $quote): string
    {
        return '<table><tbody>'.$this->sliderRows($quote).'</tbody></table>';
    }

    /**
     * Q-15: a slider quote in print. Accepted, it is the configuration the
     * client chose and a single sum — the same breakdown the portal rail
     * shows, in the order the amount comes about. Not yet accepted, it has
     * no sum at all, so the last row is the range.
     */
    private function sliderRows(Quote $quote): string
    {
        $accepted = $quote->status === QuoteStatus::Accepted;
        $hours = $quote->hours ?? $quote->min_hours ?? 0;
        $hideDiscount = $quote->discount_hidden && $quote->discount_amount > 0;

        // Accepted with a hidden discount: the rows carry it, pro rata.
        $amounts = $quote->hasSlider() ? ['time' => $hours * (int) $quote->hourly_rate] : [];

        foreach ($quote->items->values() as $index => $item) {
            if (! $item->isIncluded() && (! $item->selectable || ($accepted && $item->selected))) {
                $amounts[$index] = $item->discountedLineTotal();
            }
        }

        if ($accepted && $hideDiscount) {
            $amounts = DiscountCalculator::spread($amounts, (int) $quote->net);
        }

        $timeRow = match (true) {
            ! $quote->hasSlider() => '',
            $accepted => $this->row($this->timeLine($quote, $hours), $this->money($amounts['time'])),
            default => $this->row(
                $quote->time_title === null
                    ? e(sprintf('%d–%d Stunden', $quote->min_hours ?? 0, $quote->max_hours ?? 0))
                    : $this->timeLine($quote, $hours),
                $this->money($quote->hourly_rate).' je Stunde',
            ),
        };

        $html = '';
        $position = $quote->time_sort_order ?? 0;

        foreach ($quote->items->values() as $index => $item) {
            if ($index === $position) {
                $html .= $timeRow;
            }

            // Before the acceptance an optional block is an offer, not a
            // line: it prints with its price and no claim that it is in.
            $chosen = ! $item->selectable || ($accepted && $item->selected);

            if ($accepted && ! $chosen) {
                continue;
            }

            $html .= $this->row(
                ($item->selectable && ! $accepted && ! $quote->hasSlider() ? 'Optional: ' : '').e($item->title).($item->outcome === null ? '' : '<br><small>'.e($item->outcome).'</small>'),
                $item->isIncluded() ? 'enthalten' : $this->money($amounts[$index] ?? $item->discountedLineTotal()),
            );
        }

        if ($position >= $quote->items->count()) {
            $html .= $timeRow;
        }

        // ponytail: vor der Zusage bleiben Stundensatz und Bausteine beim
        // verborgenen Rabatt Listenpreise, nur die Spanne ist rabattiert.
        $discount = match (true) {
            $quote->discount_hidden || $quote->discount_type === null => '',
            $accepted => $quote->discount_amount > 0
                ? $this->row('Zwischensumme', $this->money($quote->total)).$this->row('Rabatt', '−'.$this->money($quote->discount_amount))
                : '',
            default => $this->row('Rabatt', $quote->discount_type === DiscountType::Percentage
                ? VatLines::percent((int) $quote->discount_value).' %'
                : '−'.$this->money((int) $quote->discount_value)),
        };

        return $html.$discount.($accepted ? $this->acceptedTotal($quote) : $this->range($quote));
    }

    /** The summary chain of the classic layouts, against what AcceptQuote stored. */
    private function acceptedTotal(Quote $quote): string
    {
        if ($quote->vat_mode !== 'standard') {
            return $this->row('Gesamt', $this->money($quote->net));
        }

        $rows = $this->row('Netto', $this->money($quote->net));

        foreach ($quote->vatLines() as $line) {
            $rows .= $this->row('USt. '.VatLines::percent($line['rate']).' %', $this->money($line['vat']));
        }

        return $rows.$this->row('Gesamt', $this->money($quote->gross()));
    }

    /** Both ends as AcceptQuote would store them: VatLines over the lines that end charges. */
    private function range(Quote $quote): string
    {
        $selectable = QuoteRange::selectable($quote)->pluck('id');
        $min = $this->payable($quote, $quote->min_hours ?? 0, collect());
        $max = $this->payable($quote, $quote->max_hours ?? $quote->min_hours ?? 0, $selectable);
        $rates = collect($max['lines'])->pluck('rate')->unique();

        $label = match (true) {
            $quote->vat_mode !== 'standard' => 'Spanne',
            $rates->count() === 1 => 'Spanne inkl. '.VatLines::percent($rates->first()).' % USt.',
            default => 'Spanne inkl. USt.',
        };

        return $this->row($label, $this->money($min['gross']).' – '.$this->money($max['gross']));
    }

    /**
     * @param  Collection<int, int>  $selectedItemIds
     * @return array{gross: int, lines: list<array{rate: int, net: int, vat: int}>}
     */
    private function payable(Quote $quote, int $hours, Collection $selectedItemIds): array
    {
        $net = QuoteRange::totalFor($quote, $hours, $selectedItemIds);

        if ($quote->vat_mode !== 'standard') {
            return ['gross' => $net, 'lines' => []];
        }

        $items = $quote->items->map(function (QuoteItem $item) use ($selectedItemIds) {
            $item = clone $item;
            $item->selected = $selectedItemIds->contains($item->id);

            return $item;
        });
        $lines = VatLines::fromItems($items, (int) $quote->vat_rate, $net, $quote->vatTime($hours));

        return ['gross' => $net + array_sum(array_column($lines, 'vat')), 'lines' => $lines];
    }

    /** Ohne Titel die alte Zeile; mit Titel dessen Name, darunter Beschreibung, Stunden und Bildschätzung. */
    private function timeLine(Quote $quote, int $hours): string
    {
        if ($quote->time_title === null) {
            return e($hours.' Stunden');
        }

        $detail = implode(' · ', array_filter([
            $quote->time_description,
            $hours.' Stunden',
            $quote->images_per_hour ? 'ca. '.($hours * $quote->images_per_hour).' bearbeitete Bilder' : null,
        ]));

        return e($quote->time_title).($detail === '' ? '' : '<br><small>'.e($detail).'</small>');
    }

    private function row(string $label, string $value): string
    {
        return '<tr><td>'.$label.'</td><td align="right">'.$value.'</td></tr>';
    }

    private function money(int $minorUnits): string
    {
        return Number::currency($minorUnits / 100, in: 'EUR', locale: 'de');
    }
}

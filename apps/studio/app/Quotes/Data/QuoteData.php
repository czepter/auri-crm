<?php

namespace App\Quotes\Data;

use App\Documents\Support\InlineHtmlSanitizer;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Support\QuoteFigures;
use App\Quotes\Support\QuoteRange;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class QuoteData extends Data
{
    /**
     * @param  list<QuoteItemData>  $items
     * @param  list<array{rate: int, net: int, vat: int}>  $vatLines
     */
    public function __construct(
        public string $id,
        public ?string $predecessorId,
        // Nachtrag statt Revision: der Vorgänger bleibt angenommen, dieses
        // Angebot führt nur, was dazukommt.
        public bool $isAddendum,
        public ?string $predecessorNumber,
        public string $status,
        public string $statusLabel,
        public string $pricingMode,
        public string $currency,
        public ?string $validUntil,
        public ?string $number,
        public ?string $sentAt,
        public ?string $acceptedAt,
        public ?string $createdAt,
        // §4.6: beide Wege enden im selben Zustand, die Kopfzeile sagt welcher.
        public ?string $sentChannel,
        public int $total,
        public ?string $discountType,
        public ?int $discountValue,
        public int $discountAmount,
        public bool $discountHidden,
        public int $net,
        public bool $pricesIncludeVat,
        // Q-04: frozen by Q-06's send onto the quote's own columns — read
        // straight off the row once populated, so a later change to the
        // tenant's VAT mode alters nothing an already-sent quote shows.
        // Never null here, though: a draft has nothing frozen yet, so
        // fromModel() fills these with what sending it right now would
        // produce (Quote::computeVat()) — a live preview, not a value this
        // quote's row carries.
        public string $vatMode,
        public int $vatRate,
        public ?string $vatNote,
        public int $vatAmount,
        // #412: das Entgelt je Steuersatz (§ 14 Abs. 4 Nr. 7 UStG). Ein
        // Angebot mit einem Satz hat genau einen Eintrag; leer bei
        // Kleinunternehmerregelung, wo kein Satz auszuweisen ist.
        public array $vatLines,
        // Anschreiben, roh mit Merge-Feldern — aufgelöst wird erst beim
        // Rendern (App\Quotes\Actions\RenderQuotePdf), damit der Schirm
        // bearbeitet, was gespeichert ist.
        public ?string $intro,
        public ?string $outro,
        public array $items,
        public ?int $hourlyRate = null,
        public ?int $minHours = null,
        public ?int $maxHours = null,
        public ?int $imagesPerHour = null,
        public ?int $hours = null,
        public ?string $timeTitle = null,
        public ?string $timeDescription = null,
        public int $timeSortOrder = 0,
        // Q-15: vor der Zusage hat ein Regler-Angebot keinen Betrag, sondern
        // einen Bereich — berechnet, nie gespeichert.
        public ?int $rangeMin = null,
        public ?int $rangeMax = null,
        /** @var list<array{id: string, percent: int, label: string, minimum: int, note: ?string, dueOn: ?string}> */
        public array $paymentStages = [],
        public ?string $recipientContact = null,
        public ?string $recipientStreet = null,
        public ?string $recipientPostcode = null,
        public ?string $recipientCity = null,
        // Der Freigabe-Link (QuoteShareController) — unabhängig von
        // portal_visible und ohne Login, share_token ist sein ganzer
        // Zugriffsschutz. Wie in App\Quotes\Notifications\QuoteSent:
        // config('portal.url') statt route(), die Route existiert im
        // Admin-Prozess nicht.
        public ?string $portalUrl = null,
        // Q-10: die Bilder des Reglerrasters liegen am Angebot; die Zahl
        // reicht, jede Kachel holt ihres über ihren Index.
        public int $showcaseCount = 0,
        public bool $imported = false,
        public ?string $fileName = null,
        // Nur im Portal: der Zeitbetrag, wenn ein verborgener Rabatt schon in den Preisen steckt.
        public ?int $timeAmount = null,
        // Who gave the yes, as quote_acceptances.via; null where none was written.
        public ?string $acceptedVia = null,
        public bool $vatCoversTime = false,
        public ?QuoteFiguresData $figures = null,
    ) {}

    public static function forPortal(Quote $quote): self
    {
        $data = self::fromModel($quote->asSeenByClient());
        // The share link outlives a contact's place on the project; the client never needs it handed back.
        $data->portalUrl = null;
        $data->recipientContact = null;
        $data->recipientStreet = null;
        $data->recipientPostcode = null;
        $data->recipientCity = null;

        // asSeenByClient() has folded the lines; the choice is still counted from the quote itself.
        if ($quote->isConfigurable() && ($quote->status !== QuoteStatus::Accepted || $quote->hasSlider())) {
            $data->figures = QuoteFigures::of($quote, ['vat_mode' => $data->vatMode, 'vat_rate' => $data->vatRate]);
        }

        $data->figures = QuoteFigures::asClient($quote, $data->figures);

        if (! $quote->discount_hidden || $quote->discount_amount <= 0 || ! $quote->isConfigurable()) {
            return $data;
        }

        // The same ratio and rounding as QuoteSlider's price() before the acceptance.
        $share = fn (int $amount): int => (int) round($amount * $quote->priced() / ($quote->priced() + $quote->discount_amount));
        $timed = $quote->hasSlider();

        foreach ($quote->items as $index => $item) {
            // Without a rate asSeenByClient() has already folded the charged lines.
            if ($item->isIncluded() || (! $timed && $item->isCharged() && $quote->status === QuoteStatus::Accepted)) {
                continue;
            }

            $line = $data->items[$index];
            $line->netTotal = $line->lineTotal = $share($item->discountedLineTotal());
            $line->unitPrice = intdiv($line->netTotal, $line->quantity);
            $line->discountType = $line->discountValue = null;
            $line->discountAmount = 0;
        }

        $data->total = $quote->priced();
        $data->discountType = $data->discountValue = null;
        $data->discountAmount = 0;

        if ($timed) {
            $data->timeAmount = $share((int) $quote->hours * (int) $quote->hourly_rate);
            $data->hourlyRate = $share((int) $quote->hourly_rate);
        }

        return $data;
    }

    public static function fromModel(Quote $quote): self
    {
        // Frozen once sent; for a draft, computeVat() gives the screen the
        // same shape from the tenant's current settings instead of nulls.
        $vat = $quote->vat_mode !== null
            ? ['vat_mode' => $quote->vat_mode, 'vat_rate' => $quote->vat_rate, 'vat_note' => $quote->vat_note, 'vat_amount' => $quote->vat_amount]
            : Quote::computeVat($quote->priced(), $quote->items, $quote->vatTime(), (bool) $quote->prices_include_vat);

        return new self(
            id: $quote->public_id,
            // The predecessor is a Quote row too, referenced here the same
            // way every other cross-model FK this Data layer exposes is —
            // by public_id, never the raw predecessor_id column.
            predecessorId: $quote->predecessor?->public_id,
            isAddendum: $quote->is_addendum,
            predecessorNumber: $quote->predecessor?->number,
            status: $quote->status->value,
            statusLabel: $quote->status->label(),
            pricingMode: $quote->pricing_mode->value,
            currency: $quote->currency,
            validUntil: $quote->valid_until?->format('Y-m-d'),
            number: $quote->number,
            sentAt: $quote->sent_at?->toIso8601String(),
            acceptedAt: $quote->accepted_at?->toIso8601String(),
            createdAt: $quote->created_at?->toIso8601String(),
            sentChannel: $quote->sent_channel,
            total: $quote->subtotal(),
            discountType: $quote->discount_type?->value,
            discountValue: $quote->discount_value,
            discountAmount: $quote->discount_amount,
            discountHidden: $quote->discount_hidden,
            // A draft in end prices has no rate frozen yet, so its net follows today's.
            net: $quote->prices_include_vat && $quote->vat_mode === null ? $quote->priced() - $vat['vat_amount'] : $quote->net,
            pricesIncludeVat: (bool) $quote->prices_include_vat,
            vatMode: $vat['vat_mode'],
            vatRate: $vat['vat_rate'],
            vatNote: $vat['vat_note'],
            vatAmount: $vat['vat_amount'],
            vatLines: match (true) {
                $vat['vat_mode'] !== 'standard' => [],
                $quote->isImported() => $quote->vatLines(),
                default => Quote::rateLines($quote->items, (int) $vat['vat_rate'], $quote->priced(), $quote->vatTime(), (bool) $quote->prices_include_vat),
            },
            intro: InlineHtmlSanitizer::letter($quote->intro),
            outro: InlineHtmlSanitizer::letter($quote->outro),
            items: $quote->items->map(QuoteItemData::fromModel(...))->all(),
            hourlyRate: $quote->hourly_rate,
            minHours: $quote->min_hours,
            maxHours: $quote->max_hours,
            imagesPerHour: $quote->images_per_hour,
            hours: $quote->hours,
            timeTitle: $quote->time_title,
            timeDescription: $quote->time_description,
            timeSortOrder: $quote->time_sort_order,
            showcaseCount: count($quote->showcasePaths()),
            rangeMin: $quote->isConfigurable() ? QuoteRange::min($quote) : null,
            rangeMax: $quote->isConfigurable() ? QuoteRange::max($quote) : null,
            paymentStages: $quote->paymentStages->map(fn ($stage) => [
                'id' => $stage->public_id,
                'percent' => $stage->percent,
                'label' => $stage->label,
                'minimum' => $stage->minimum,
                'note' => $stage->note,
                'dueOn' => $stage->due_on?->toDateString(),
            ])->all(),
            recipientContact: $quote->recipientContact?->public_id,
            recipientStreet: $quote->recipient_street,
            recipientPostcode: $quote->recipient_postcode,
            recipientCity: $quote->recipient_city,
            portalUrl: $quote->share_token === null ? null : config('portal.url')."/angebot/{$quote->share_token}/teilen",
            imported: $quote->isImported(),
            fileName: $quote->file_name,
            acceptedVia: $quote->status === QuoteStatus::Accepted ? $quote->acceptances()->latest('id')->value('via') : null,
            vatCoversTime: $quote->vat_covers_time,
            figures: QuoteFigures::of($quote, $vat),
        );
    }
}

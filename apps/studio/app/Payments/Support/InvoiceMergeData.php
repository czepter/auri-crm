<?php

namespace App\Payments\Support;

use App\Crm\Models\ClientCase;
use App\Crm\Support\CaseMergeData;
use App\Documents\Contracts\MergeDataProvider;
use App\Documents\Support\DocumentMergeData;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceItem;
use App\Payments\Models\PaymentInstallment;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Tax\Data\TaxContext;
use App\Tax\Enums\TaxCategory;
use App\Tax\Support\TaxRates;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The invoice and Gutschrift blocks: empty on every other document, filled
 * by forInvoice(). An invoice and a Gutschrift are the two things a merge
 * array cannot derive from the case — an invoice is about some of the
 * amounts due and a Gutschrift about one refund of it, and only the caller
 * rendering one knows which.
 */
class InvoiceMergeData implements MergeDataProvider
{
    private const INVOICE_KEYS = ['number', 'date', 'servicePeriod', 'description', 'net', 'vatRate', 'vat', 'gross', 'vatNote', 'dueOn', 'paymentTerm'];

    /** @return array<string, array<string, mixed>> */
    public function blocks(?Model $case): array
    {
        return [
            'invoice' => array_fill_keys(self::INVOICE_KEYS, '')
                + ['vatLines' => [], 'smallBusiness' => false, 'lines' => [], 'deposits' => [], 'totalNet' => '', 'totalVat' => '', 'totalGross' => '', 'deviation' => ''],
            'creditNote' => $this->creditNote(null, null),
        ];
    }

    /**
     * #480: the invoice names its own recipient — the primary contact at
     * issue, and still the addressee after the project changed hands. An
     * invoice without a project (a print order years after the event) gets
     * the same shape, with what only a project knows left empty.
     *
     * DocumentMergeData is resolved here rather than injected: it gathers
     * this class as one of its providers.
     *
     * @return array<string, mixed>
     */
    public function forInvoice(Invoice $invoice, ?CreditNote $creditNote = null): array
    {
        $case = $invoice->case;

        return [
            ...app(DocumentMergeData::class)->forCase($case),
            'contact' => $this->resolveRecipient($invoice, $case, $creditNote !== null),
            'invoice' => $this->invoice($invoice, $case),
            'creditNote' => $this->creditNote($creditNote, $case),
        ];
    }

    /**
     * Recipient frozen on the issued original invoice, if any. Never falls
     * back to another contact; returns null when nothing usable is stored.
     *
     * @return array<string, string>|null
     */
    public static function storedRecipient(Invoice $invoice): ?array
    {
        if ($invoice->pdf_path === null) {
            return null;
        }

        $stored = MergeDataSnapshot::stored($invoice->pdf_path);
        $contact = is_array($stored['contact'] ?? null) ? $stored['contact'] : null;
        $name = is_string($contact['name'] ?? null) ? trim($contact['name']) : '';

        if ($name === '' || $name === '[gelöscht]') {
            return null;
        }

        return $contact;
    }

    /** @return array<string, string> */
    private function resolveRecipient(Invoice $invoice, ?ClientCase $case, bool $forCreditNote): array
    {
        $stored = self::storedRecipient($invoice);

        if ($stored !== null) {
            return $stored;
        }

        if ($invoice->contact !== null) {
            return CaseMergeData::contact($invoice->contact);
        }

        if ($forCreditNote) {
            return [
                ...CaseMergeData::contact(null),
                'name' => '[gelöscht]',
            ];
        }

        return CaseMergeData::contact($case?->primaryContact());
    }

    /**
     * AURIC-79: frozen print data as a screen shows it. The stored file and
     * its snapshot stay as issued.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function forScreen(array $data, Invoice $invoice): array
    {
        $strip = fn (string $line) => $invoice->installments->reduce(fn (string $line, PaymentInstallment $rate) => $rate->withoutUnclearQuote($line), $line);

        $data['invoice']['description'] = $strip($data['invoice']['description'] ?? '');
        $data['invoice']['lines'] = array_map(fn (array $line) => [...$line, 'title' => $strip($line['title'])], $data['invoice']['lines'] ?? []);

        if ($invoice->isPaid()) {
            $data['invoice']['dueOn'] = '';
            $data['invoice']['paymentTerm'] = '';
        }

        return $data;
    }

    /**
     * The §14 UStG particulars.
     *
     * The Leistungszeitraum is the primary shoot's date rather than the
     * invoice's own — the supply happened on the shoot day, and an invoice
     * issued three weeks later that claims otherwise is wrong in the one
     * field a Betriebsprüfung reads first. A project with no primary shoot
     * yet leaves it empty rather than guessing. An invoice without a project
     * bills a supply made when it is issued, and says so.
     *
     * An invoice written ahead of the service for money already received
     * prints the day it arrived instead, and says so.
     *
     * @return array<string, string|list<array<string, string>>>
     */
    private function invoice(Invoice $invoice, ?ClientCase $project): array
    {
        $figures = InvoiceFigures::forInvoice($invoice);
        $installments = $invoice->installments;
        $dueOn = $invoice->isPaid()
            ? ''
            : ($installments->map(fn (PaymentInstallment $row) => $invoice->payableOn($row))->max()?->format('d.m.Y') ?? '');
        // § 14 Abs. 4 Nr. 6 UStG: the day of receipt only stands in for a supply still ahead of the invoice.
        $receivedOn = $invoice->service_on === null || $invoice->issued_at->toDateString() < $invoice->service_on->toDateString()
            ? $this->receivedOn($invoice, $installments)
            : null;
        // An unsaved preview prints what the form holds: issuing refuses it without a date.
        $servicePeriod = match (true) {
            ! $invoice->exists => '',
            $project === null => $invoice->issued_at->format('d.m.Y'),
            default => $project->shoots()->where('is_primary', true)->first()?->date?->format('d.m.Y') ?? '',
        };

        return [
            'number' => $invoice->number,
            'date' => $invoice->issued_at->format('d.m.Y'),
            'servicePeriod' => $receivedOn?->format('d.m.Y') ?? $invoice->service_on?->format('d.m.Y') ?? $servicePeriod,
            ...($receivedOn === null ? [] : ['serviceLabel' => 'Zahlungseingang']),
            'description' => $this->description($invoice),
            'net' => DocumentMergeData::money($figures->net),
            'vatRate' => $figures->ratePercentage(),
            'vat' => DocumentMergeData::money($figures->vat),
            'gross' => DocumentMergeData::money($figures->gross),
            'vatNote' => $figures->vatNote ?? $invoice->zero_rate_note ?? '',
            // #412: structured rather than a `{{ }}` path — a template body
            // cannot loop, so this is read by the layouts
            // (App\Payments\Support\InvoiceDocument) and by nothing else.
            'vatLines' => array_map(fn (array $line) => [
                'rate' => TaxRates::percent($line['rate']).' %',
                'net' => DocumentMergeData::money($line['net']),
                'vat' => DocumentMergeData::money($line['vat']),
            ], $figures->rates),
            'smallBusiness' => $figures->smallBusiness,
            'offset' => $figures->offset > 0 ? DocumentMergeData::money($figures->offset) : '',
            'offsetTotal' => $figures->offset > 0 ? DocumentMergeData::money($figures->net + $figures->vat) : '',
            'dueOn' => $dueOn,
            'paymentTerm' => $dueOn === '' ? '' : "Zahlbar bis {$dueOn} ohne Abzug.",
            // #411: rates alone print as the one line of what they bill, or as
            // the quote's whole Leistung on an Endrechnung; positions written
            // with the builder print as themselves.
            ...($invoice->items->whereNull('payment_installment_id')->isEmpty()
                ? $this->finalInvoice($invoice)
                : $this->positionLines($invoice, $figures)),
            // Typed positions: the payment taken off is part of what they total.
            ...($figures->offset > 0 && $invoice->items->whereNull('payment_installment_id')->isNotEmpty() ? [
                'totalNet' => DocumentMergeData::money($figures->net),
                'totalVat' => DocumentMergeData::money($figures->vat),
                'totalGross' => DocumentMergeData::money($figures->net + $figures->vat),
            ] : []),
        ];
    }

    /**
     * A payment date backfilled, recorded or edited after the invoice was issued
     * must not rewrite its Leistungszeitraum retroactively (AURIC-781).
     *
     * @param  Collection<int, PaymentInstallment>  $installments
     */
    private function receivedOn(Invoice $invoice, Collection $installments): ?CarbonInterface
    {
        if ($installments->isEmpty()) {
            return null;
        }

        $earliestPostIssue = $invoice->exists ? $this->earliestPostIssueDateEvents($invoice, $installments) : collect();

        $atIssue = $installments->map(function (PaymentInstallment $row) use ($earliestPostIssue): ?CarbonInterface {
            $event = $earliestPostIssue->get($row->public_id);

            if ($event === null) {
                return $row->paid_on;
            }

            $from = match ($event->event) {
                'payment_installment.paid_on_changed' => $event->context['from'] ?? null,
                'payment_installment.payment_undone' => $event->context['paid_on'] ?? null,
                default => null,
            };

            return is_string($from) && $from !== '' ? CarbonImmutable::parse($from) : null;
        });

        if (! $atIssue->every(fn (?CarbonInterface $date) => $date !== null && $date->toDateString() < $invoice->issued_at->toDateString())) {
            return null;
        }

        return $atIssue->max();
    }

    /**
     * @param  Collection<int, PaymentInstallment>  $installments
     * @return Collection<string, AuditLog>
     */
    private function earliestPostIssueDateEvents(Invoice $invoice, Collection $installments): Collection
    {
        $subjects = $installments->pluck('public_id')->filter()->all();

        if ($subjects === []) {
            return collect();
        }

        $events = AuditLog::query()
            ->whereIn('event', [
                'payment_installment.tick_dated',
                'payment_installment.paid',
                'payment_installment.paid_on_changed',
                'payment_installment.payment_undone',
            ])
            ->whereIn('subject', $subjects)
            ->orderBy('id')
            ->get();

        if ($events->isEmpty()) {
            return collect();
        }

        $issuedAuditId = AuditLog::query()
            ->whereIn('event', ['payments.invoice.issued', 'payments.invoice.imported'])
            ->where('subject', $invoice->public_id)
            ->value('id');

        $cutoff = $invoice->created_at ?? $invoice->issued_at;

        return $events
            ->filter(fn (AuditLog $log) => $issuedAuditId !== null
                ? $log->id > $issuedAuditId
                : $log->created_at->gt($cutoff))
            ->unique('subject')
            ->keyBy('subject');
    }

    /**
     * The positions' titles as written at issue (AURIC-79). An invoice issued
     * before that stored the bare rate label and printed it after the
     * project's name, "Hochzeit Kranz — Anzahlung, 2. Rate", and keeps doing so.
     */
    private function description(Invoice $invoice): string
    {
        if ($invoice->items->whereNull('payment_installment_id')->isNotEmpty()) {
            return $invoice->items->pluck('title')->implode(', ');
        }

        if ($invoice->items->contains(fn (InvoiceItem $item) => $item->installment !== null && $item->title !== PaymentPlanData::labelForInstallment($item->installment))) {
            return $invoice->items->pluck('title')->implode('; ');
        }

        $rates = $invoice->installments
            ->map(fn (PaymentInstallment $row) => PaymentPlanData::labelForInstallment($row))
            ->implode(', ');

        return collect([$invoice->case?->name, $rates])->filter()->implode(' — ');
    }

    /**
     * The same numbers the document prints, for the form it is written in.
     *
     * @return array<string, mixed>
     */
    public function editorFigures(Invoice $invoice): array
    {
        $figures = InvoiceFigures::forInvoice($invoice);
        [$smallBusiness, $defaultRate] = $this->lineTax($invoice);
        $lines = $invoice->items->map(function (InvoiceItem $item) use ($invoice, $smallBusiness, $defaultRate): int {
            if ($item->payment_installment_id === null) {
                return $item->asQuoteItem()->discountedLineTotal();
            }

            $picked = InvoiceFigures::forInstallment($item->installment, $item->vat_rate, $smallBusiness, $defaultRate, $invoice);

            return $invoice->prices_include_vat ? $picked->gross : $picked->net;
        })->values()->all();
        $free = $invoice->items->whereNull('payment_installment_id')->map(fn (InvoiceItem $item) => $item->asQuoteItem());

        return [
            'figures' => [
                'lines' => $lines,
                'subtotal' => array_sum($lines),
                'discountAmount' => Quote::computeTotals($free, $invoice->discount_type, $invoice->discount_value)['discount_amount'],
                'net' => $figures->net,
                'vatLines' => $figures->rates,
                'vatAmount' => $figures->vat,
                'total' => $figures->net + $figures->vat,
                'offset' => $figures->offset,
                'gross' => $figures->gross,
            ],
            'vatSettings' => [
                'mode' => $figures->smallBusiness ? 'small_business' : 'standard',
                'rate' => $figures->rate,
                'note' => $figures->vatNote,
            ],
        ];
    }

    /** @return array{0: bool, 1: int} whether the positions are untaxed, and the rate of one without its own */
    private function lineTax(Invoice $invoice): array
    {
        $frozen = $invoice->exists && $invoice->vat_mode !== null;

        return [
            ($frozen ? $invoice->vat_mode : StudioSettings::current()->vat_mode) === 'small_business',
            $frozen ? (int) $invoice->vat_rate : TaxContext::for(now())->rate(TaxCategory::Standard),
        ];
    }

    /**
     * #480: the positions as the quote's builder wrote them. A position picked
     * from a payment plan prints the installment in the invoice's price mode,
     * so the lines add up to what the plan asks for.
     *
     * @return array{lines: list<array<string, string>>, deposits: list<array<string, string>>, totalNet: string, totalVat: string, totalGross: string, deviation: string}
     */
    private function positionLines(Invoice $invoice, InvoiceFigures $figures): array
    {
        [$smallBusiness, $defaultRate] = $this->lineTax($invoice);
        $included = (bool) $invoice->prices_include_vat;
        $free = $invoice->items->whereNull('payment_installment_id')->map(fn (InvoiceItem $item) => $item->asQuoteItem());
        $discount = Quote::computeTotals($free, $invoice->discount_type, $invoice->discount_value)['discount_amount'];

        $lines = $invoice->items->map(function (InvoiceItem $item) use ($invoice, $smallBusiness, $defaultRate, $included) {
            if ($item->payment_installment_id !== null) {
                $picked = InvoiceFigures::forInstallment($item->installment, $item->vat_rate, $smallBusiness, $defaultRate, $invoice);
                $rateLabel = $picked->smallBusiness
                    ? ''
                    : implode(' / ', array_map(fn (array $line) => TaxRates::percent($line['rate']).' %', $picked->rates));

                $price = DocumentMergeData::money($included ? $picked->gross : $picked->net);

                return ['title' => $item->title, 'description' => (string) $item->description, 'quantity' => '1', 'unitPrice' => $price, 'discount' => '', 'total' => $price, 'vatRate' => $rateLabel];
            }

            $rate = (int) ($item->vat_rate ?? $defaultRate);
            $line = $item->asQuoteItem();

            return [
                'title' => $item->title,
                'description' => (string) $item->description,
                'quantity' => (string) $item->quantity,
                'unitPrice' => DocumentMergeData::money((int) $item->unit_price),
                'discount' => $line->discount_amount > 0 ? '−'.DocumentMergeData::money((int) $line->discount_amount) : '',
                'total' => DocumentMergeData::money($line->discountedLineTotal()),
                'vatRate' => $smallBusiness ? '' : TaxRates::percent($rate).' %',
            ];
        })->values()->all();

        // § 14 Abs. 4 Nr. 7 UStG: an agreed Minderung is stated, never folded into the prices.
        if ($discount > 0) {
            $lines[] = ['title' => 'Rabatt', 'description' => '', 'quantity' => '', 'unitPrice' => '', 'discount' => '', 'total' => '−'.DocumentMergeData::money($discount), 'vatRate' => ''];
        }

        return [
            'lines' => $lines,
            'deposits' => [],
            'deviation' => '',
            'totalNet' => DocumentMergeData::money($figures->net),
            'totalVat' => DocumentMergeData::money($figures->vat),
            'totalGross' => DocumentMergeData::money($figures->gross),
        ];
    }

    /**
     * The Endrechnung's three additions: the whole Leistung line by line, its
     * own totals, and every Teilentgelt already invoiced.
     *
     * The Leistung comes from the accepted quote rather than from the plan's
     * total — the quote is what the client agreed to, and a plan can hold a
     * Nachtrag or a voided rate that never described a supply.
     *
     * @return array{lines: list<array<string, string>>, deposits: list<array<string, string>>, totalNet: string, totalVat: string, totalGross: string, deviation: string}
     */
    private function finalInvoice(Invoice $invoice): array
    {
        // was_final is what was issued; null on a preview and on invoices older than the column.
        $final = $invoice->installments->first(fn (PaymentInstallment $row) => $invoice->was_final ?? $row->isFinal());
        $assigned = $final?->assignedQuote();
        $source = $assigned ?? ($final?->hasUnclearQuote() ? null : $final?->acceptedQuote());
        $quote = $source?->asSeenByClient();

        if ($quote === null) {
            return ['lines' => [], 'deposits' => [], 'totalNet' => '', 'totalVat' => '', 'totalGross' => '', 'deviation' => ''];
        }

        $remaining = QuoteLines::remainingForFinal($quote, $invoice);

        if ($remaining !== null) {
            if ($remaining['lines'] === []) {
                return ['lines' => [], 'deposits' => [], 'totalNet' => '', 'totalVat' => '', 'totalGross' => '', 'deviation' => ''];
            }

            $deposits = InvoiceFigures::deposits($invoice);
            $deviation = $this->deviation($invoice, $final, $deposits, $remaining['gross']);

            return [
                'lines' => $remaining['lines'],
                'deposits' => $this->deposits($deposits),
                'deviation' => $deviation === 0 ? '' : ($deviation > 0 ? '+' : '−').DocumentMergeData::money(abs($deviation)),
                'totalNet' => DocumentMergeData::money($remaining['net']),
                'totalVat' => DocumentMergeData::money($remaining['vat']),
                'totalGross' => DocumentMergeData::money($remaining['gross']),
            ];
        }

        $switched = InvoiceFigures::taxedAfterSwitch($quote, $invoice);
        $repriced = $switched === null ? null : QuoteLines::repriced($source, $invoice);
        $vat = match (true) {
            $repriced !== null => array_sum(array_column($repriced, 'vat')),
            $quote->vat_mode === 'standard' => (int) $quote->vat_amount,
            default => 0,
        };
        $net = $repriced === null ? (int) $quote->net : array_sum(array_column($repriced, 'net'));
        $deposits = InvoiceFigures::deposits($invoice);
        $deviation = $this->deviation($invoice, $final, $deposits);

        return [
            'lines' => $quote->hasSlider() ? $this->sliderLine($quote, $switched) : $this->quoteLines($quote, $switched),
            'deposits' => $this->deposits($deposits),
            'deviation' => $deviation === 0 ? '' : ($deviation > 0 ? '+' : '−').DocumentMergeData::money(abs($deviation)),
            'totalNet' => DocumentMergeData::money($net),
            'totalVat' => DocumentMergeData::money($vat),
            'totalGross' => DocumentMergeData::money($net + $vat),
        ];
    }

    /**
     * The quote's own positions, plus the quote-level discount as a line of
     * its own — § 14 Abs. 4 Nr. 7 counts any Minderung agreed in advance as
     * part of the Entgelt and wants it stated.
     *
     * @return list<array<string, string>>
     */
    private function quoteLines(Quote $quote, ?TaxContext $switched = null): array
    {
        $lines = $quote->items
            ->reject(fn (QuoteItem $item) => $quote->isConfigurable() && ! $item->isCharged())
            ->map(fn (QuoteItem $item) => [
                'title' => $item->label(),
                'description' => (string) $item->description,
                'quantity' => (string) $item->quantity,
                'unitPrice' => $item->isIncluded() ? '' : DocumentMergeData::money((int) $item->unit_price),
                'discount' => $item->discount_amount > 0 ? '−'.DocumentMergeData::money((int) $item->discount_amount) : '',
                'total' => $item->isIncluded() ? 'enthalten' : DocumentMergeData::money($item->discountedLineTotal()),
                'vatRate' => TaxRates::percent($switched?->rate($item->taxCategory()) ?? (int) ($item->vat_rate ?? $quote->vat_rate)).' %',
            ])
            ->values()
            ->all();

        if ($quote->discount_amount > 0) {
            $lines[] = [
                'title' => 'Rabatt',
                'description' => '',
                'quantity' => '',
                'unitPrice' => '',
                'discount' => '',
                'total' => '−'.DocumentMergeData::money((int) $quote->discount_amount),
                'vatRate' => '',
            ];
        }

        return $lines;
    }

    /**
     * AURIC-329: the hours at their rate, placed where the quote puts them
     * (time_sort_order, as RenderQuotePdf does), among the quote's own lines.
     * asSeenByClient() leaves a slider quote as it is, so a hidden discount
     * prints as its Rabatt line here as well: the lines add up to `net`.
     *
     * @return list<array<string, string>>
     */
    private function sliderLine(Quote $quote, ?TaxContext $switched): array
    {
        $hours = (int) ($quote->hours ?? $quote->min_hours ?? 0);
        $lines = $this->quoteLines($quote, $switched);
        $position = $quote->items->take((int) $quote->time_sort_order)->filter(fn (QuoteItem $item) => $item->isCharged())->count();

        array_splice($lines, $position, 0, [[
            'title' => $quote->time_title ?? $hours.' Stunden',
            'description' => '',
            'quantity' => (string) $hours,
            'unitPrice' => DocumentMergeData::money((int) $quote->hourly_rate),
            'discount' => '',
            'total' => DocumentMergeData::money($hours * (int) $quote->hourly_rate),
            'vatRate' => TaxRates::percent($switched?->standard ?? (int) $quote->vat_rate).' %',
        ]]);

        return $lines;
    }

    /**
     * Each earlier Teilentgelt as the deduction it is — one line per invoice,
     * however many rates it carried. A credited one is deducted net of its
     * Gutschriften: that much was handed back and was never part of the Leistung.
     *
     * @return list<array<string, string|int>>
     */
    private function deposits(Collection $deposits): array
    {
        return $deposits
            ->map(function (array $deposit) {
                $planRates = $deposit['invoice']->installments->filter(fn (PaymentInstallment $row) => $row->payment_plan_id !== null);
                $rows = $planRates->isNotEmpty() ? $planRates : $deposit['invoice']->installments;

                return [
                    'title' => $rows->map(fn ($row) => PaymentPlanData::labelForInstallment($row))->implode(', '),
                    'number' => $deposit['invoice']->number,
                    'date' => $deposit['invoice']->issued_at->format('d.m.Y'),
                    'net' => DocumentMergeData::money($deposit['figures']->net),
                    'vat' => DocumentMergeData::money($deposit['figures']->vat),
                    'gross' => DocumentMergeData::money($deposit['figures']->gross),
                    'vatAmount' => $deposit['figures']->vat,
                    'untaxed' => $deposit['invoice']->vat_mode === 'small_business',
                ];
            })
            ->all();
    }

    /**
     * Zero unless this is the Schlussrechnung of a clearly assigned quote and
     * more than a rounding cent off it.
     *
     * @param  Collection<int, array{invoice: Invoice, figures: InvoiceFigures}>  $deposits
     */
    private function deviation(Invoice $invoice, PaymentInstallment $final, Collection $deposits, ?int $expectedGross = null): int
    {
        $quote = $invoice->exists && $invoice->was_final === null ? null : $final->assignedQuote();

        if ($quote === null) {
            return 0;
        }

        $difference = $invoice->amount() + $deposits->sum(fn (array $deposit) => $deposit['figures']->gross) - ($expectedGross ?? $quote->gross());

        return abs($difference) > 1 ? $difference : 0;
    }

    /**
     * #409: the Gutschrift's own particulars, or empty strings on every
     * document that is not one.
     *
     * The split runs off the credit note's amount rather than the
     * installment's, so a partial Gutschrift states the VAT actually being
     * given back; the rate itself still comes from the installment, because
     * a refund carries the tax rate of the supply it reverses, not today's.
     *
     * @return array<string, mixed>
     */
    private function creditNote(?CreditNote $creditNote, ?ClientCase $project): array
    {
        $keys = ['number', 'date', 'servicePeriod', 'description', 'reason', 'net', 'vatRate', 'vat', 'gross', 'refundAmount', 'vatNote', 'invoiceNumber', 'invoiceDate'];

        if ($creditNote === null) {
            return array_fill_keys($keys, '') + ['vatLines' => [], 'smallBusiness' => false];
        }

        $invoice = $creditNote->invoice;
        $selectedIds = is_array($creditNote->credited_item_ids) && $creditNote->credited_item_ids !== []
            ? array_values(array_map('intval', $creditNote->credited_item_ids))
            : null;

        $figures = InvoiceFigures::forCreditNote($creditNote);
        $refundCents = $creditNote->effectiveRefundAmount();

        if ($selectedIds !== null) {
            $invoice->loadMissing(['items.installment', 'installments.plan.case']);
            $description = $this->descriptionForItems($invoice, $selectedIds);
        } else {
            $description = $this->description($invoice);
        }

        return [
            'number' => $creditNote->number,
            'date' => $creditNote->issued_at->format('d.m.Y'),
            'servicePeriod' => $invoice->service_on?->format('d.m.Y')
                ?? $project?->shoots()->where('is_primary', true)->first()?->date?->format('d.m.Y')
                ?? $invoice->issued_at->format('d.m.Y'),
            'description' => $description,
            'reason' => $creditNote->reason,
            'net' => DocumentMergeData::money($figures->net),
            'vatRate' => $figures->ratePercentage(),
            'vat' => DocumentMergeData::money($figures->vat),
            'gross' => DocumentMergeData::money($figures->gross),
            'refundAmount' => DocumentMergeData::money($refundCents),
            'refundAmountCents' => $refundCents,
            'grossCents' => (int) $creditNote->amount,
            'vatNote' => $figures->vatNote ?? (in_array(0, array_column($figures->rates, 'rate'), true) ? $creditNote->invoice->zero_rate_note : null) ?? '',
            'vatLines' => array_map(fn (array $line) => [
                'rate' => TaxRates::percent($line['rate']).' %',
                'net' => DocumentMergeData::money($line['net']),
                'vat' => DocumentMergeData::money($line['vat']),
            ], $figures->rates),
            'smallBusiness' => $figures->smallBusiness,
            'invoiceNumber' => $invoice->number,
            'invoiceDate' => $invoice->issued_at->format('d.m.Y'),
        ];
    }

    /** @param  list<int>  $itemIds */
    private function descriptionForItems(Invoice $invoice, array $itemIds): string
    {
        $selected = $invoice->items
            ->filter(fn (InvoiceItem $item) => in_array((int) $item->id, $itemIds, true))
            ->values();

        if ($selected->isEmpty() || $selected->count() === $invoice->items->count()) {
            return $this->description($invoice);
        }

        if ($selected->whereNull('payment_installment_id')->isNotEmpty()) {
            return $selected->pluck('title')->implode(', ');
        }

        if ($selected->contains(fn (InvoiceItem $item) => $item->installment !== null && $item->title !== PaymentPlanData::labelForInstallment($item->installment))) {
            return $selected->pluck('title')->implode('; ');
        }

        $rates = $selected
            ->map(fn (InvoiceItem $item) => $item->installment !== null ? PaymentPlanData::labelForInstallment($item->installment) : $item->title)
            ->implode(', ');

        return collect([$invoice->case?->name, $rates])->filter()->implode(' — ');
    }
}

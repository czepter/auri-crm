<?php

namespace App\Payments\Support;

use App\Documents\Support\DocumentMergeData;
use App\Documents\Support\InlineHtmlSanitizer;
use App\Documents\Support\MergeFieldResolver;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use Illuminate\Support\Number;

/**
 * #419. What the five invoice layouts print, normalised — so a Rechnung and
 * a Gutschrift are one shape and no layout carries the branch between them.
 *
 * Everything here is already a formatted string, taken from the merge data
 * App\Documents\Support\DocumentMergeData built: the euro formatting
 * and the net/VAT split happened there, once, and a layout that recomputed
 * either would be a second opinion about the same figures.
 */
final class InvoiceDocument
{
    /**
     * § 286 Abs. 2 Nr. 1 BGB: the invoice names a Zahlungsziel, so Verzug
     * follows its expiry. Not the 30-day fallback of Abs. 3, which would
     * contradict the "Zahlbar bis" line printed above it. #422 put it in both
     * starters; here it is neither editable nor duplicated, and a Gutschrift —
     * which has no payment lines at all — never carries it.
     */
    public const DEFAULT_NOTICE = 'Nach Ablauf des Zahlungsziels tritt Verzug ein (§ 286 Abs. 2 Nr. 1 BGB).';

    /**
     * @param  list<array{0: string, 1: string}>  $metaRows
     * @param  list<string>  $recipient
     * @param  list<string>  $paymentLines
     */
    private function __construct(
        public readonly string $title,
        public readonly array $metaRows,
        public readonly string $description,
        public readonly string $net,
        public readonly string $vatRate,
        public readonly string $vat,
        public readonly string $gross,
        public readonly string $vatNote,
        public readonly bool $smallBusiness,
        /** '−' on a Gutschrift, empty on an invoice. */
        public readonly string $sign,
        public readonly array $recipient,
        public readonly array $paymentLines,
        public readonly ?string $reference,
        /**
         * #412: one entry per tax rate, already formatted. A single-rate
         * document has one and prints the ordinary Umsatzsteuer row from it.
         *
         * @var list<array{rate: string, net: string, vat: string}>
         */
        public readonly array $vatLines = [],
        /**
         * #411: the whole Leistung, line by line, on an Endrechnung — empty
         * on every Anzahlungsrechnung and on a Gutschrift, which is what
         * makes the block absent rather than blank.
         *
         * @var list<array<string, string>>
         */
        public readonly array $lines = [],
        /**
         * The Teilentgelte to deduct (§ 14 Abs. 5 S. 2 UStG), each with the
         * number and date of the invoice that took it.
         *
         * @var list<array<string, string>>
         */
        public readonly array $deposits = [],
        public readonly string $totalNet = '',
        public readonly string $totalVat = '',
        public readonly string $totalGross = '',
        /** #480: the invoice's own letter text — sanitised HTML, merge fields resolved. */
        public readonly string $intro = '',
        public readonly string $outro = '',
        public readonly string $reason = '',
        public readonly string $deviation = '',
        public readonly string $refundLine = '',
        public readonly string $offset = '',
        public readonly string $offsetTotal = '',
        public readonly bool $pricesIncludeVat = false,
    ) {}

    /** @param array<string, mixed> $mergeData */
    public static function forInvoice(Invoice $record, array $mergeData): self
    {
        $invoice = $mergeData['invoice'] ?? [];
        $studio = $mergeData['studio'] ?? [];

        $payment = $record->isPaid()
            ? []
            : array_values(array_filter([
                $invoice['paymentTerm'] ?? '',
                self::DEFAULT_NOTICE,
                $studio['bankHolder'] ?? '',
                ($studio['bankIban'] ?? '') === '' ? '' : 'IBAN '.$studio['bankIban'],
                ($studio['bankBic'] ?? '') === '' ? '' : 'BIC '.$studio['bankBic'],
                ($invoice['number'] ?? '') === '' ? '' : 'Verwendungszweck '.$invoice['number'],
            ], fn (string $line) => $line !== ''));

        return new self(
            title: 'Rechnung',
            metaRows: array_values(array_filter([
                ['Rechnungsnummer', $invoice['number'] ?? ''],
                ['Rechnungsdatum', $invoice['date'] ?? ''],
                isset($invoice['receivedOn'])
                    ? ['Zahlungseingang', $invoice['receivedOn']]
                    : ['Leistungszeitraum', $invoice['servicePeriod'] ?? ''],
                ['Fällig am', $invoice['dueOn'] ?? ''],
                ...self::taxRows($mergeData),
            ], fn (array $row) => $row[1] !== '')),
            description: $invoice['description'] ?? '',
            net: $invoice['net'] ?? '',
            vatRate: $invoice['vatRate'] ?? '',
            vat: $invoice['vat'] ?? '',
            gross: $invoice['gross'] ?? '',
            vatNote: $invoice['vatNote'] ?? '',
            smallBusiness: self::isSmallBusiness($invoice, $record),
            sign: '',
            recipient: self::recipient($mergeData),
            paymentLines: $payment,
            reference: null,
            vatLines: $invoice['vatLines'] ?? [],
            lines: $invoice['lines'] ?? [],
            deposits: $invoice['deposits'] ?? [],
            totalNet: $invoice['totalNet'] ?? '',
            totalVat: $invoice['totalVat'] ?? '',
            totalGross: $invoice['totalGross'] ?? '',
            deviation: $invoice['deviation'] ?? '',
            offset: $invoice['offset'] ?? '',
            offsetTotal: $invoice['offsetTotal'] ?? '',
            pricesIncludeVat: (bool) $record->prices_include_vat,
            intro: MergeFieldResolver::resolve(InlineHtmlSanitizer::letter($record->intro) ?? '', $mergeData, escape: true),
            outro: MergeFieldResolver::resolve(InlineHtmlSanitizer::letter($record->outro) ?? '', $mergeData, escape: true),
        );
    }

    /** @param array<string, mixed> $mergeData */
    public static function forCreditNote(CreditNote $creditNote, array $mergeData): self
    {
        $note = $mergeData['creditNote'] ?? [];

        $invoiceNumber = $note['invoiceNumber'] ?? '';
        $invoiceDate = $note['invoiceDate'] ?? '';
        $refundCents = isset($note['refundAmountCents']) ? (int) $note['refundAmountCents'] : $creditNote->effectiveRefundAmount();
        $grossCents = isset($note['grossCents']) ? (int) $note['grossCents'] : (int) $creditNote->amount;
        $refundLine = ($refundCents > 0 && $refundCents < $grossCents)
            ? 'Erstattung: '.($note['refundAmount'] ?? DocumentMergeData::money($refundCents))
            : '';

        return new self(
            title: 'Gutschrift',
            metaRows: array_values(array_filter([
                ['Gutschriftnummer', $note['number'] ?? ''],
                ['Gutschriftdatum', $note['date'] ?? ''],
                ['Leistungszeitraum', $note['servicePeriod'] ?? ''],
                ...self::taxRows($mergeData),
            ], fn (array $row) => $row[1] !== '')),
            description: $note['description'] ?? '',
            net: $note['net'] ?? '',
            vatRate: $note['vatRate'] ?? '',
            vat: $note['vat'] ?? '',
            gross: $note['gross'] ?? '',
            vatNote: $note['vatNote'] ?? '',
            smallBusiness: self::isSmallBusiness($note, $creditNote->invoice),
            sign: '−',
            recipient: self::recipient($mergeData),
            // § 31 Abs. 5 UStDV: the document has to point at the invoice it
            // corrects, specifically and unambiguously.
            paymentLines: [],
            reference: $invoiceNumber === ''
                ? null
                : "Zu Rechnung {$invoiceNumber}".($invoiceDate === '' ? '' : " vom {$invoiceDate}"),
            vatLines: $note['vatLines'] ?? [],
            intro: MergeFieldResolver::resolve(InlineHtmlSanitizer::letter($creditNote->intro) ?? '', $mergeData, escape: true),
            outro: MergeFieldResolver::resolve(InlineHtmlSanitizer::letter($creditNote->outro) ?? '', $mergeData, escape: true),
            reason: trim((string) ($note['reason'] ?? '')),
            refundLine: $refundLine,
            pricesIncludeVat: (bool) $creditNote->invoice->prices_include_vat,
        );
    }

    /**
     * #419/#480: what the portal page and the create screen's portal preview
     * render — the same figures the PDF layouts print.
     *
     * @return array<string, mixed>
     */
    public function page(): array
    {
        return [
            'metaRows' => $this->metaRows,
            'description' => $this->description,
            'lines' => $this->lines,
            'deposits' => $this->deposits,
            'depositsVat' => $this->depositsVat(),
            'gross' => $this->gross,
            'totalGross' => $this->totalGross,
            'pricesIncludeVat' => $this->pricesIncludeVat,
            'deviation' => $this->deviation,
            'smallBusiness' => $this->smallBusiness,
            'showVatRates' => count($this->vatLines) > 1,
            'summaryRows' => $this->summaryRows(),
            'vatNote' => $this->vatNote,
            'paymentLines' => $this->paymentLines,
            'intro' => $this->intro,
            'outro' => $this->outro,
        ];
    }

    /** § 14 Abs. 5 S. 2 UStG: total VAT already invoiced on deducted deposits, with fallback for legacy snapshots without vatAmount. */
    public function depositsVat(): ?string
    {
        if ($this->smallBusiness || array_filter($this->deposits, fn (array $deposit) => ! ($deposit['untaxed'] ?? false)) === []) {
            return null;
        }

        $vat = array_sum(array_map(static function (array $deposit): int {
            if (isset($deposit['vatAmount'])) {
                return (int) $deposit['vatAmount'];
            }

            return self::cents((string) ($deposit['vat'] ?? ''));
        }, $this->deposits));

        return $vat < 0
            ? Number::currency(abs($vat) / 100, in: 'EUR', locale: 'de')
            : '−'.Number::currency($vat / 100, in: 'EUR', locale: 'de');
    }

    /**
     * The deducted deposits as one sum, naming none of their invoices.
     *
     * @return list<array<string, string|bool>>
     */
    public function depositsInOne(): array
    {
        if ($this->deposits === []) {
            return [];
        }

        $gross = array_sum(array_map(fn (array $deposit) => self::cents((string) $deposit['gross']), $this->deposits));

        return [[
            'title' => 'Anzahlungen', 'number' => '', 'date' => '', 'net' => '', 'vat' => '',
            'gross' => DocumentMergeData::money($gross),
            'untaxed' => array_filter($this->deposits, fn (array $deposit) => ! ($deposit['untaxed'] ?? false)) === [],
        ]];
    }

    private static function cents(string $money): int
    {
        if (preg_match('/([-−]?\d[\d.]*),(\d{2})/u', $money, $matches) !== 1) {
            return 0;
        }

        $cents = (int) str_replace(['.', '-', '−'], '', $matches[1]) * 100 + (int) $matches[2];

        return str_starts_with($matches[1], '-') || str_starts_with($matches[1], '−') ? -$cents : $cents;
    }

    /**
     * Netto → Umsatzsteuer → Gesamtbetrag, or the single Gesamtbetrag a
     * Kleinunternehmer prints instead — § 19 UStG forbids showing a VAT line
     * at all, and `vatNote` carries the sentence that replaces it.
     *
     * #412: one Umsatzsteuer row per rate, which for a quote at a single rate
     * is the one row this always printed.
     *
     * @return list<array{0: string, 1: string, 2: bool}> label, amount, is-total
     */
    public function summaryRows(): array
    {
        if ($this->smallBusiness) {
            return [['Gesamtbetrag', $this->sign.$this->gross, true]];
        }

        $label = $this->pricesIncludeVat ? 'enthaltene Umsatzsteuer ' : 'Umsatzsteuer ';
        $rate = fn (string $percent) => str_replace(' %', "\u{00A0}%", $percent);
        $vat = $this->vatLines === []
            ? [[$label.$rate($this->vatRate), $this->sign.$this->vat, false]]
            : array_map(
                fn (array $line) => [$label.$rate($line['rate']), $this->sign.$line['vat'], false],
                $this->vatLines,
            );

        $total = $this->offset === ''
            ? [['Gesamtbetrag', $this->sign.$this->gross, true]]
            : [
                ['Gesamtbetrag', $this->offsetTotal, false],
                ['Angerechnet', '−'.$this->offset, false],
                ['Zahlbetrag', $this->gross, true],
            ];

        return [
            ['Netto', $this->sign.$this->net, false],
            ...$vat,
            ...$total,
        ];
    }

    /**
     * § 14 Abs. 4 Nr. 2 UStG: Steuernummer or USt-IdNr. on every invoice. The
     * layout prints them, so no edit to the letter text can drop them.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function taxRows(array $mergeData): array
    {
        return [
            ['Steuernummer', $mergeData['studio']['taxNumber'] ?? ''],
            ['USt-IdNr.', $mergeData['studio']['vatId'] ?? ''],
        ];
    }

    /** @param array<string, mixed> $block */
    private static function isSmallBusiness(array $block, Invoice $record): bool
    {
        if (is_bool($block['smallBusiness'] ?? null)) {
            return $block['smallBusiness'];
        }

        if (trim((string) ($block['vatNote'] ?? '')) !== '') {
            return true;
        }

        $vatLines = is_array($block['vatLines'] ?? null) ? $block['vatLines'] : [];
        if ($vatLines !== []) {
            foreach ($vatLines as $line) {
                if (preg_match('/^\s*0(?:,0+)?\s*%\s*$/u', (string) ($line['rate'] ?? '')) !== 1) {
                    return false;
                }
            }
        } elseif (preg_match('/^\s*0(?:,0+)?\s*%\s*$/u', (string) ($block['vatRate'] ?? '')) !== 1) {
            return false;
        }

        $lines = is_array($block['lines'] ?? null) ? $block['lines'] : [];
        if ($lines !== [] && $record->items->whereNull('payment_installment_id')->isNotEmpty()) {
            $lineRates = array_values(array_filter(
                array_map(fn (mixed $line): string => is_array($line) ? trim((string) ($line['vatRate'] ?? '')) : '', $lines),
                fn (string $rate): bool => $rate !== '',
            ));

            return $lineRates === [];
        }

        return InvoiceFigures::forInvoice($record)->smallBusiness;
    }

    /** @return list<string> */
    private static function recipient(array $mergeData): array
    {
        $contact = $mergeData['contact'] ?? [];
        $cityLine = trim(($contact['postcode'] ?? '').' '.($contact['city'] ?? ''));

        return array_values(array_filter([
            $contact['name'] ?? '',
            $contact['street'] ?? '',
            $cityLine,
        ], fn (string $line) => $line !== ''));
    }
}

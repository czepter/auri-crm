<?php

namespace App\Payments\Support;

use App\Models\StudioSettings;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceItem;
use App\Payments\Models\PaymentInstallment;
use App\Quotes\Enums\DiscountType;
use App\Quotes\Models\Quote;
use App\Quotes\Support\VatLines;
use Illuminate\Support\Collection;

/**
 * The net / VAT / gross split one invoice prints, derived from the gross it
 * bills — the sum of its installments, or of its items.
 *
 * An installment's `amount` is the payable — what the client transfers, what
 * the portal's Bezahlen button charges. So the split runs *backwards* out of
 * the gross rather than forwards from a net that is nowhere stored, and the
 * VAT is whatever is left over. Deriving it the other way round would let
 * net + VAT disagree with the amount the client is being asked for, which on
 * an invoice is not a rounding nicety but a wrong document.
 *
 * The rate and mode come from the project's accepted quote when there is one,
 * because Q-04 froze them there at send and that snapshot — not today's
 * settings — is what the client agreed to. A plan created without a quote
 * behind it falls back to the studio's current setting, which is the only
 * other answer available.
 *
 * Basis points throughout (1900 = 19%), the convention DiscountCalculator
 * and StudioSettings' vat_rate already share.
 */
final class InvoiceFigures
{
    private function __construct(
        public readonly int $gross,
        public readonly int $net,
        public readonly int $vat,
        public readonly int $rate,
        public readonly ?string $vatNote,
        /**
         * #412: the same gross broken out by tax rate — § 14 Abs. 4 Nr. 7
         * UStG. One line for the ordinary quote, one per rate where its
         * lines carry their own, and always summing back to `gross`.
         *
         * @var list<array{rate: int, net: int, vat: int}>
         */
        public readonly array $rates,
        public readonly bool $smallBusiness = false,
    ) {}

    /**
     * #480: a project invoice takes its rate from the accepted quote over the
     * sum of its installments; an invoice without a project splits each
     * item's gross at the item's own rate.
     */
    public static function forInvoice(Invoice $invoice): self
    {
        if ($invoice->isImported()) {
            return self::fromLines($invoice->tax_lines);
        }

        if ($invoice->exists && $invoice->vat_mode !== null && is_array($invoice->tax_lines) && $invoice->tax_lines !== []) {
            return self::fromFrozenTaxLines($invoice);
        }

        // Rates alone keep their plan's own split over the quote's rates (#412).
        return $invoice->items->whereNull('payment_installment_id')->isNotEmpty()
            ? self::forPositions($invoice->items, $invoice->discount_type, $invoice->discount_value, invoice: $invoice)
            : (self::forFinal($invoice) ?? self::forGross($invoice->amount(), self::acceptedQuote($invoice), self::isSincePaymentsPerQuote($invoice), $invoice));
    }

    /**
     * Tax figures of the plan rate(s) on $invoice alone, excluding free #480 positions.
     */
    public static function forRatePortion(Invoice $invoice): self
    {
        $invoice->loadMissing('items');
        $full = self::forInvoice($invoice);
        $freeItems = $invoice->items->whereNull('payment_installment_id')->values();

        if ($freeItems->isEmpty()) {
            return $full;
        }

        $byRate = [];

        foreach ($full->rates as $line) {
            $rate = (int) $line['rate'];
            $byRate[$rate] ??= ['rate' => $rate, 'net' => 0, 'vat' => 0];
            $byRate[$rate]['net'] += (int) $line['net'];
            $byRate[$rate]['vat'] += (int) $line['vat'];
        }

        $free = self::forPositions($freeItems, $invoice->discount_type, $invoice->discount_value, invoice: $invoice);

        foreach ($free->rates as $line) {
            $rate = (int) $line['rate'];
            $byRate[$rate] ??= ['rate' => $rate, 'net' => 0, 'vat' => 0];
            $byRate[$rate]['net'] -= (int) $line['net'];
            $byRate[$rate]['vat'] -= (int) $line['vat'];
        }

        $rates = array_values(array_filter(
            $byRate,
            fn (array $line) => $line['net'] !== 0 || $line['vat'] !== 0,
        ));
        $net = array_sum(array_column($rates, 'net'));
        $vat = array_sum(array_column($rates, 'vat'));

        return new self(
            $net + $vat,
            $net,
            $vat,
            count($rates) === 1 ? $rates[0]['rate'] : $full->rate,
            $full->vatNote,
            $rates,
            $full->smallBusiness,
        );
    }

    /**
     * Credit note amount attributable to the plan rate(s) on $invoice. On a
     * #480 mixed invoice (plan rate + free position), credits allocate
     * proportionally by gross share so Studio, PDF, and QuoteLines agree to the cent.
     */
    public static function rateCreditedAmount(Invoice $invoice, ?int $rateGross = null): int
    {
        $credited = $invoice->creditedAmount();

        if ($credited === 0) {
            return 0;
        }

        $invoiceGross = $invoice->amount();
        $rateGross ??= self::forRatePortion($invoice)->gross;

        return $invoiceGross > 0 && $rateGross < $invoiceGross
            ? (int) round($credited * $rateGross / $invoiceGross)
            : $credited;
    }

    /**
     * Every earlier invoice on the same quote's rates that still stands, with
     * what of it a Schlussrechnung deducts.
     *
     * @return Collection<int, array{invoice: Invoice, figures: self}>
     */
    public static function deposits(Invoice $invoice): Collection
    {
        $rate = $invoice->installments->first();
        $group = $rate?->quoteGroupKey();

        return Invoice::query()
            // An unsaved preview comes after every invoice that exists.
            ->when($invoice->exists, fn ($query) => $query->where('id', '<', $invoice->id))
            ->whereNull('cancelled_at')
            ->whereHas('installments', fn ($query) => $query->where('payment_plan_id', $rate?->payment_plan_id))
            ->with(['installments.plan.case', 'items', 'creditNotes', 'case'])
            ->orderBy('id')
            ->get()
            ->filter(fn (Invoice $earlier) => $earlier->installments->contains(
                fn (PaymentInstallment $row) => $row->payment_plan_id === $rate?->payment_plan_id && $row->quoteGroupKey() === $group
            ))
            ->map(function (Invoice $earlier): array {
                $rateFigures = self::forRatePortion($earlier);
                $standingGross = max(0, $rateFigures->gross - self::rateCreditedAmount($earlier, $rateFigures->gross));

                return [
                    'invoice' => $earlier,
                    'figures' => $rateFigures->share($standingGross),
                ];
            })
            ->filter(fn (array $deposit) => $deposit['figures']->gross > 0)
            ->values();
    }

    /**
     * A Schlussrechnung taxes the whole of what its quote was billed at, then
     * takes off what earlier invoices already stated, so net and VAT per rate
     * add up to the cent over all of them. Null where the plain split stands.
     */
    private static function forFinal(Invoice $invoice): ?self
    {
        $final = $invoice->exists
            ? $invoice->was_final === true
            : $invoice->installments->contains(fn (PaymentInstallment $row) => $row->isFinal());
        $quote = $final ? $invoice->installments->first()?->assignedQuote() : null;

        if ($quote === null) {
            return null;
        }

        $remaining = QuoteLines::remainingForFinal($quote, $invoice);
        $quoteLines = $remaining !== null ? $remaining['vatLines'] : $quote->vatLines();

        if ($quoteLines === []) {
            return null;
        }

        $deposits = self::deposits($invoice);
        $gross = $invoice->amount();
        $rates = [];

        foreach (VatLines::grossShares($quoteLines, $gross + $deposits->sum(fn (array $deposit) => $deposit['figures']->gross)) as $rate => $share) {
            $rates[$rate] = VatLines::fromGross($share, $rate);
        }

        foreach ($deposits->flatMap(fn (array $deposit) => $deposit['figures']->rates) as $line) {
            $rates[$line['rate']] ??= ['rate' => $line['rate'], 'net' => 0, 'vat' => 0];
            $rates[$line['rate']]['net'] -= $line['net'];
            $rates[$line['rate']]['vat'] -= $line['vat'];
        }

        $rates = array_values(array_filter($rates, fn (array $line) => $line['net'] !== 0 || $line['vat'] !== 0)) ?: [VatLines::fromGross(0, (int) $quote->vat_rate)];
        $net = array_sum(array_column($rates, 'net'));

        return new self($gross, $net, $gross - $net, count($rates) === 1 ? $rates[0]['rate'] : (int) $quote->vat_rate, $quote->vat_note, $rates);
    }

    /** Invoices issued before keep the figures they went out with. */
    private static function isSincePaymentsPerQuote(Invoice $invoice): bool
    {
        return ! $invoice->exists || $invoice->was_final !== null;
    }

    /**
     * #480: positions written with the quote's builder. Free lines take the
     * quote's own arithmetic — line and invoice discount, a net per rate,
     * VAT on top. A line picked from a payment plan is that installment's
     * gross split backwards, so the invoice asks for exactly what the plan
     * says is owed. The invoice discount reaches free lines only.
     *
     * $standardVat prices a single line of an imported invoice, whose rate
     * is its own whatever the studio's mode is today.
     *
     * @param  iterable<InvoiceItem>  $items
     */
    public static function forPositions(iterable $items, ?DiscountType $discountType, ?int $discountValue, bool $standardVat = false, ?Invoice $invoice = null): self
    {
        $items = collect($items);
        $frozen = ! $standardVat && $invoice !== null && $invoice->exists && $invoice->vat_mode !== null;
        $settings = $frozen ? null : StudioSettings::current();
        $smallBusiness = ! $standardVat && ($frozen ? $invoice->vat_mode : $settings->vat_mode) === 'small_business';
        $defaultRate = match (true) {
            $smallBusiness => 0,
            $frozen => (int) $invoice->vat_rate,
            $standardVat => (int) $settings->vat_rate,
            default => $settings->effectiveVatRate(),
        };
        $vatNote = $smallBusiness ? ($frozen ? $invoice->vat_note : $settings->vat_note) : null;

        [$picked, $free] = $items->partition(fn (InvoiceItem $item) => $item->payment_installment_id !== null);

        $lines = [];

        if ($free->isNotEmpty()) {
            $quoteItems = $free->map(fn (InvoiceItem $item) => $item->asQuoteItem());
            $net = Quote::computeTotals($quoteItems, $discountType, $discountValue)['net'];
            if ($net !== 0 || $picked->isEmpty()) {
                $lines = $smallBusiness
                    ? [['rate' => 0, 'net' => $net, 'vat' => 0]]
                    : VatLines::fromItems($quoteItems, $defaultRate, $net);
            }
        }

        foreach ($picked as $item) {
            foreach (self::forInstallment($item->installment, $item->vat_rate, $smallBusiness, $defaultRate, $free->isEmpty() ? $invoice : null)->rates as $line) {
                $lines[] = $line;
            }
        }

        $rates = collect($lines)
            ->groupBy('rate')
            ->map(fn ($group, $rate) => ['rate' => (int) $rate, 'net' => $group->sum('net'), 'vat' => $group->sum('vat')])
            ->sortByDesc('net')
            ->values()
            ->all();

        $net = array_sum(array_column($rates, 'net'));
        $vat = array_sum(array_column($rates, 'vat'));
        $isSmallBusiness = $smallBusiness && ! collect($rates)->contains(fn (array $line) => $line['rate'] > 0);

        return new self($net + $vat, $net, $vat, $rates[0]['rate'] ?? $defaultRate, $isSmallBusiness ? $vatNote : null, $rates, $isSmallBusiness);
    }

    public static function forInstallment(?PaymentInstallment $installment, ?int $itemVatRate, bool $smallBusiness, int $defaultRate, ?Invoice $invoice = null): self
    {
        $gross = (int) $installment?->amount;

        if ($itemVatRate !== null) {
            return self::fromGross($gross, $smallBusiness ? 0 : $itemVatRate, smallBusiness: $smallBusiness);
        }

        if ($installment?->hasUnclearQuote()) {
            if ($invoice !== null && $invoice->exists && $invoice->vat_mode !== null) {
                $frozenSmallBusiness = $invoice->vat_mode === 'small_business';

                return self::fromGross(
                    $gross,
                    $frozenSmallBusiness ? 0 : (int) $invoice->vat_rate,
                    $frozenSmallBusiness ? $invoice->vat_note : null,
                    $frozenSmallBusiness,
                );
            }

            return self::fromGross($gross, $smallBusiness ? 0 : $defaultRate, smallBusiness: $smallBusiness);
        }

        $quote = $installment?->assignedQuote();

        if ($quote !== null && $quote->vat_mode !== null) {
            $invoiceForQuote = $invoice !== null && $invoice->items->whereNull('payment_installment_id')->isEmpty()
                ? $invoice
                : null;

            return self::forGross($gross, $quote, $invoice === null || self::isSincePaymentsPerQuote($invoice), $invoiceForQuote);
        }

        if ($invoice !== null && $invoice->exists && $invoice->vat_mode !== null) {
            $frozenSmallBusiness = $invoice->vat_mode === 'small_business';

            return self::fromGross(
                $gross,
                $frozenSmallBusiness ? 0 : (int) $invoice->vat_rate,
                $frozenSmallBusiness ? $invoice->vat_note : null,
                $frozenSmallBusiness,
            );
        }

        return self::fromGross($gross, $smallBusiness ? 0 : $defaultRate, smallBusiness: $smallBusiness);
    }

    /**
     * The lines an imported invoice froze, nothing recomputed.
     *
     * @param  list<array{rate: int, net: int, vat: int}>  $lines
     */
    private static function fromLines(array $lines): self
    {
        $net = array_sum(array_column($lines, 'net'));
        $vat = array_sum(array_column($lines, 'vat'));

        return new self($net + $vat, $net, $vat, $lines[0]['rate'], null, $lines);
    }

    private static function fromFrozenTaxLines(Invoice $invoice): self
    {
        $lines = array_map(fn (array $line) => [
            'rate' => (int) $line['rate'],
            'net' => (int) $line['net'],
            'vat' => (int) $line['vat'],
        ], $invoice->tax_lines);
        $net = array_sum(array_column($lines, 'net'));
        $vat = array_sum(array_column($lines, 'vat'));
        $smallBusiness = $invoice->vat_mode === 'small_business'
            && ! collect($lines)->contains(fn (array $line) => $line['rate'] > 0);
        $vatNote = $smallBusiness ? $invoice->vat_note : null;
        $rate = count($lines) === 1
            ? (int) $lines[0]['rate']
            : ($smallBusiness ? 0 : (int) ($invoice->vat_rate ?? $lines[0]['rate']));

        return new self($net + $vat, $net, $vat, $rate, $vatNote, $lines, $smallBusiness);
    }

    /** A part of an invoice — a Gutschrift, a deducted Anzahlung — at that invoice's rate. */
    public function share(int $gross): self
    {
        if (count($this->rates) < 2) {
            return self::fromGross($gross, $this->rate, $this->vatNote, $this->smallBusiness);
        }

        $rates = [];
        foreach (VatLines::grossShares($this->rates, $gross) as $rate => $part) {
            $line = self::fromGross($part, (int) $rate);
            $rates[] = ['rate' => (int) $rate, 'net' => $line->net, 'vat' => $line->vat];
        }
        $net = array_sum(array_column($rates, 'net'));

        return new self($gross, $net, $gross - $net, $this->rate, $this->vatNote, $rates, $this->smallBusiness);
    }

    /**
     * Exact net, VAT-by-rate and gross per invoice item reconciled per VAT rate
     * bucket to the invoice's own figures (including invoice discounts and cent
     * rounding), so disjoint position credit notes sum back to the invoice.
     *
     * @return array<int, array{gross: int, net: int, vat: int, rates: list<array{rate: int, net: int, vat: int}>}>
     */
    public static function itemBreakdown(Invoice $invoice, ?self $full = null): array
    {
        $invoice->loadMissing(['items.installment', 'installments.plan.case']);
        $full ??= self::forInvoice($invoice);
        $items = $invoice->items->values();

        if ($items->isEmpty()) {
            return [];
        }

        if ($items->count() === 1) {
            $only = $items->first();

            return [
                $only->id => [
                    'gross' => $full->gross,
                    'net' => $full->net,
                    'vat' => $full->vat,
                    'rates' => $full->rates,
                ],
            ];
        }

        $standardVat = $invoice->isImported();
        $frozen = ! $standardVat && $invoice->exists && $invoice->vat_mode !== null;
        $settings = $frozen ? null : StudioSettings::current();
        $smallBusiness = ! $standardVat && ($frozen ? $invoice->vat_mode : $settings->vat_mode) === 'small_business';
        $defaultRate = match (true) {
            $smallBusiness => 0,
            $frozen => (int) $invoice->vat_rate,
            $standardVat => (int) ($full->rates[0]['rate'] ?? $settings->vat_rate),
            default => $settings->effectiveVatRate(),
        };

        [$picked, $free] = $items->partition(fn (InvoiceItem $item) => $item->payment_installment_id !== null);

        $breakdown = [];
        $remainingByRate = [];

        foreach ($full->rates as $line) {
            $r = (int) $line['rate'];
            $remainingByRate[$r] ??= ['net' => 0, 'vat' => 0];
            $remainingByRate[$r]['net'] += (int) $line['net'];
            $remainingByRate[$r]['vat'] += (int) $line['vat'];
        }

        $pickedGross = 0;

        foreach ($picked as $item) {
            $fig = self::forInstallment($item->installment, $item->vat_rate, $smallBusiness, $defaultRate, $free->isEmpty() ? $invoice : null);
            $breakdown[$item->id] = [
                'gross' => $fig->gross,
                'net' => $fig->net,
                'vat' => $fig->vat,
                'rates' => $fig->rates,
            ];
            $pickedGross += $fig->gross;

            foreach ($fig->rates as $line) {
                $r = (int) $line['rate'];
                $remainingByRate[$r] ??= ['net' => 0, 'vat' => 0];
                $remainingByRate[$r]['net'] -= (int) $line['net'];
                $remainingByRate[$r]['vat'] -= (int) $line['vat'];
            }
        }

        if ($free->isNotEmpty()) {
            $freeByRate = [];

            foreach ($free as $item) {
                $rate = $smallBusiness ? 0 : (int) ($item->vat_rate ?? $defaultRate);
                $freeByRate[$rate][] = $item;
            }

            $canAllocateByRate = true;

            foreach ($remainingByRate as $r => $bucket) {
                if ($bucket['net'] < 0 || $bucket['vat'] < 0) {
                    $canAllocateByRate = false;
                    break;
                }

                if (($bucket['net'] > 0 || $bucket['vat'] > 0) && ! isset($freeByRate[$r])) {
                    $canAllocateByRate = false;
                    break;
                }
            }

            if ($canAllocateByRate) {
                foreach ($freeByRate as $rate => $group) {
                    $weights = [];

                    foreach ($group as $item) {
                        $weights[$item->id] = max(0, $item->asQuoteItem()->discountedLineTotal());
                    }

                    $targetNet = max(0, $remainingByRate[$rate]['net'] ?? 0);
                    $targetVat = max(0, $remainingByRate[$rate]['vat'] ?? 0);
                    $nets = self::allocateInteger($targetNet, $weights);
                    $vatWeights = array_sum($nets) > 0 ? $nets : $weights;
                    $vats = self::allocateInteger($targetVat, $vatWeights);

                    foreach ($group as $item) {
                        $n = $nets[$item->id] ?? 0;
                        $v = $vats[$item->id] ?? 0;
                        $breakdown[$item->id] = [
                            'gross' => $n + $v,
                            'net' => $n,
                            'vat' => $v,
                            'rates' => [['rate' => $rate, 'net' => $n, 'vat' => $v]],
                        ];
                    }
                }
            } else {
                $rawWeights = [];

                foreach ($free as $item) {
                    $rawWeights[$item->id] = max(0, self::forPositions(collect([$item]), null, null, $standardVat, $invoice)->gross);
                }

                $grosses = self::allocateInteger(max(0, $full->gross - $pickedGross), $rawWeights);

                foreach ($free as $item) {
                    $g = $grosses[$item->id] ?? 0;
                    $rate = $smallBusiness ? 0 : (int) ($item->vat_rate ?? $defaultRate);
                    $fig = $standardVat && $item->vat_rate === null
                        ? $full->share($g)
                        : self::fromGross($g, $rate, $smallBusiness ? $full->vatNote : null, $smallBusiness);
                    $breakdown[$item->id] = [
                        'gross' => $fig->gross,
                        'net' => $fig->net,
                        'vat' => $fig->vat,
                        'rates' => $fig->rates,
                    ];
                }
            }
        }

        return $breakdown;
    }

    /**
     * Exact credit-note figures for a specific set of invoice item IDs.
     *
     * @param  list<int>  $itemIds
     */
    public static function forItems(Invoice $invoice, array $itemIds): self
    {
        $full = self::forInvoice($invoice);
        $breakdown = self::itemBreakdown($invoice, $full);
        $byRate = [];

        foreach ($itemIds as $itemId) {
            $entry = $breakdown[$itemId] ?? null;

            if ($entry === null) {
                continue;
            }

            foreach ($entry['rates'] as $line) {
                $rate = (int) $line['rate'];
                $byRate[$rate] ??= ['rate' => $rate, 'net' => 0, 'vat' => 0];
                $byRate[$rate]['net'] += (int) $line['net'];
                $byRate[$rate]['vat'] += (int) $line['vat'];
            }
        }

        $rates = collect($byRate)
            ->filter(fn (array $line) => $line['net'] !== 0 || $line['vat'] !== 0)
            ->sortByDesc('net')
            ->values()
            ->all();

        if ($rates === []) {
            $rates = [['rate' => $full->smallBusiness ? 0 : $full->rate, 'net' => 0, 'vat' => 0]];
        }

        $net = array_sum(array_column($rates, 'net'));
        $vat = array_sum(array_column($rates, 'vat'));
        $isSmallBusiness = $full->smallBusiness && ! collect($rates)->contains(fn (array $line) => $line['rate'] > 0);
        $rate = count($rates) === 1 ? $rates[0]['rate'] : ($isSmallBusiness ? 0 : $rates[0]['rate']);

        return new self($net + $vat, $net, $vat, $rate, $isSmallBusiness ? $full->vatNote : null, $rates, $isSmallBusiness);
    }

    /**
     * Largest-remainder integer allocation summing exactly to $total.
     *
     * @param  array<int, int>  $weights
     * @return array<int, int>
     */
    private static function allocateInteger(int $total, array $weights): array
    {
        if ($weights === []) {
            return [];
        }

        $sum = array_sum($weights);

        if ($total <= 0 || $sum <= 0) {
            return array_fill_keys(array_keys($weights), 0);
        }

        if ($sum === $total) {
            return $weights;
        }

        $result = [];
        $remainders = [];
        $allocated = 0;

        foreach ($weights as $key => $weight) {
            $exact = ($total * $weight) / $sum;
            $floor = (int) floor($exact);
            $result[$key] = $floor;
            $allocated += $floor;
            $remainders[$key] = $exact - $floor;
        }

        $order = array_keys($remainders);
        $positions = array_flip($order);
        usort($order, fn (int $a, int $b) => ($remainders[$b] <=> $remainders[$a]) ?: ($positions[$a] <=> $positions[$b]));

        $leftover = $total - $allocated;

        foreach ($order as $key) {
            if ($leftover <= 0) {
                break;
            }

            $result[$key]++;
            $leftover--;
        }

        return $result;
    }

    private static function forGross(int $gross, ?Quote $quote, bool $byLine, ?Invoice $invoice = null): self
    {
        $frozen = $invoice !== null && $invoice->exists && $invoice->vat_mode !== null;
        $settings = ! $frozen && $quote === null ? StudioSettings::current() : null;

        $smallBusiness = match (true) {
            $frozen => $invoice->vat_mode === 'small_business',
            $quote !== null => $quote->vat_mode === 'small_business',
            default => $settings->vat_mode === 'small_business',
        };

        $rate = match (true) {
            $smallBusiness => 0,
            $frozen => (int) $invoice->vat_rate,
            $quote !== null => (int) $quote->vat_rate,
            default => $settings->effectiveVatRate(),
        };

        $note = match (true) {
            $frozen => $smallBusiness ? $invoice->vat_note : null,
            $quote !== null => $quote->vat_note,
            default => $smallBusiness ? $settings->vat_note : null,
        };

        $figures = self::fromGross($gross, $rate, $note, $smallBusiness);

        // The Kleinunternehmer case short-circuits: there is one rate, it is
        // zero, and § 19 forbids showing it at all.
        $remaining = ! $smallBusiness && $quote !== null ? QuoteLines::remainingForFinal($quote, $invoice) : null;
        $quoteLines = match (true) {
            $smallBusiness || $quote === null => [],
            $remaining !== null && $remaining['vatLines'] !== [] => $remaining['vatLines'],
            default => $quote->vatLines(),
        };

        // A quote whose only line rate is not its own is taxed at the line's.
        if (count($quoteLines) === 1 && $byLine) {
            return self::fromGross($gross, $quoteLines[0]['rate'], $note, $smallBusiness);
        }

        return count($quoteLines) < 2 ? $figures : $figures->splitOver($quoteLines);
    }

    private static function acceptedQuote(Invoice $invoice): ?Quote
    {
        $first = $invoice->installments->first();

        if ($first?->hasUnclearQuote()) {
            return null;
        }

        return $first?->assignedQuote() ?? $invoice->case?->quotes()
            ->own()
            ->where('status', 'accepted')
            ->latest('accepted_at')
            ->first();
    }

    public static function fromGross(int $gross, int $rate, ?string $vatNote = null, bool $smallBusiness = false): self
    {
        $line = VatLines::fromGross($gross, $rate);

        return new self($gross, $line['net'], $line['vat'], $rate, $vatNote, [$line], $smallBusiness);
    }

    /**
     * This gross shared out pro rata over the quote's rate lines. `rate`,
     * `net` and `vat` stay the single-figure view a one-rate template still
     * prints; `rates` is the breakdown, and both describe the same gross.
     *
     * @param  list<array{rate: int, net: int, vat: int}>  $quoteLines
     */
    private function splitOver(array $quoteLines): self
    {
        $rates = [];

        foreach (VatLines::grossShares($quoteLines, $this->gross) as $rate => $share) {
            $line = self::fromGross($share, (int) $rate);
            $rates[] = ['rate' => (int) $rate, 'net' => $line->net, 'vat' => $line->vat];
        }

        $net = array_sum(array_column($rates, 'net'));

        return new self($this->gross, $net, $this->gross - $net, $this->rate, $this->vatNote, $rates, $this->smallBusiness);
    }

    /** The rate as a printable percentage — 1900 basis points reads as "19 %". */
    public function ratePercentage(): string
    {
        $percent = $this->rate / 100;

        return rtrim(rtrim(number_format($percent, 2, ',', '.'), '0'), ',').' %';
    }

    public function rateLabel(): string
    {
        if (count($this->rates) > 1) {
            return implode(' / ', array_map(fn (array $line) => VatLines::percent($line['rate']).' %', $this->rates));
        }

        return $this->ratePercentage();
    }
}

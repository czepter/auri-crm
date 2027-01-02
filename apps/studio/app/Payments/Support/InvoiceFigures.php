<?php

namespace App\Payments\Support;

use App\Models\StudioSettings;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\CreditNote;
use App\Payments\Models\CreditNoteRefundAttempt;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceItem;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Enums\DiscountType;
use App\Quotes\Models\Quote;
use App\Quotes\Support\DiscountCalculator;
use App\Tax\Data\TaxContext;
use App\Tax\Data\TaxLine;
use App\Tax\Enums\TaxCategory;
use App\Tax\Support\TaxCalculator;
use App\Tax\Support\TaxRates;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Arr;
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
        /** § 19 payments a Schlussrechnung takes off: net + vat - offset = gross. */
        public readonly int $offset = 0,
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
            : (self::forFinal($invoice) ?? self::forGross($invoice->amount(), self::acceptedQuote($invoice), self::isSincePaymentsPerQuote($invoice), $invoice, $invoice->installments->first(), $invoice));
    }

    /**
     * The rate lines with a deducted § 19 payment taken out of their net, so
     * they add up to what this document books on top of that payment's own.
     *
     * @return list<array{rate: int, net: int, vat: int}>
     */
    public function ratesAfterOffset(): array
    {
        if ($this->offset === 0) {
            return $this->rates;
        }

        $shares = self::allocateInteger($this->offset, array_map(fn (array $line) => $line['net'] + $line['vat'], $this->rates));

        return array_map(fn (array $line, int $share) => [...$line, 'net' => $line['net'] - $share], $this->rates, $shares);
    }

    /**
     * What a Gutschrift corrects. Across an offset the VAT stands on the
     * Schlussrechnung alone, so each invoice answers for the part of it that
     * was paid on that invoice.
     */
    public static function forCredit(Invoice $invoice): self
    {
        $invoice->loadMissing('installments');
        $final = self::offsetDocument($invoice);

        if ($final === null) {
            return self::forInvoice($invoice);
        }

        $full = self::forInvoice($final);
        $weights = [];

        foreach ($full->rates as $line) {
            $weights[$line['rate']] = ($weights[$line['rate']] ?? 0) + $line['net'] + $line['vat'];
        }

        $part = static function (int $gross) use ($weights): array {
            $lines = [];

            foreach (self::allocateInteger($gross, $weights) as $rate => $slice) {
                $split = (new TaxCalculator)->splitGross($slice, $rate);
                $lines[$rate] = ['rate' => $rate, 'net' => $split['net'], 'vat' => $split['vat']];
            }

            return $lines;
        };

        $deposits = self::offsetDeposits($final);
        $covered = $deposits->mapWithKeys(fn (Invoice $deposit) => [$deposit->id => (int) $deposit->installments->whereNotNull('payment_plan_id')->sum('amount')
            // A Gutschrift from before the Schlussrechnung carries no VAT and was never offset.
            - (int) $deposit->creditNotes->reject(fn (CreditNote $note) => collect($note->tax_lines)->contains(fn (array $line) => $line['rate'] > 0))->sum('amount')]);

        if ($invoice->is($final)) {
            $rates = $part($final->amount());
        } elseif ($deposits->first()?->is($invoice)) {
            // The oldest takes the remainder, so all parts add up to the Schlussrechnung to the cent.
            $rates = collect($full->rates)->keyBy('rate')->all();

            foreach ([$final->amount(), ...$covered->except($invoice->id)->values()] as $gross) {
                foreach ($part($gross) as $rate => $line) {
                    $rates[$rate]['net'] -= $line['net'];
                    $rates[$rate]['vat'] -= $line['vat'];
                }
            }
        } else {
            $rates = $part($covered[$invoice->id] ?? 0);
        }

        $untaxed = $invoice->is($final) ? 0 : $invoice->amount() - ($covered[$invoice->id] ?? 0);

        if ($untaxed > 0) {
            $rates[0] = ['rate' => 0, 'net' => $untaxed, 'vat' => 0];
        }

        $rates = array_values(array_filter($rates, fn (array $line) => $line['net'] !== 0 || $line['vat'] !== 0));
        $net = array_sum(array_column($rates, 'net'));
        $vat = array_sum(array_column($rates, 'vat'));

        return new self($net + $vat, $net, $vat, $rates[0]['rate'] ?? $full->rate, null, $rates);
    }

    /**
     * The § 19 invoices $final took off as payment, oldest first.
     *
     * @return Collection<int, Invoice>
     */
    public static function offsetDeposits(Invoice $final): Collection
    {
        $final->loadMissing('installments');

        return Invoice::query()
            ->whereNull('cancelled_at')
            ->where('vat_mode', 'small_business')
            ->where('id', '<', $final->id)
            ->whereHas('installments', fn ($query) => $query->whereIn('payment_plan_id', $final->installments->pluck('payment_plan_id')->filter()))
            ->with(['installments', 'creditNotes'])
            ->orderBy('id')
            ->get()
            ->filter(fn (Invoice $deposit) => self::offsetDocument($deposit)?->is($final) === true)
            ->values()
            ->toBase();
    }

    /** @return list<int> what a Gutschrift can name per position, in position order */
    public static function creditGrosses(Invoice $invoice): array
    {
        $invoice->loadMissing('items');
        $breakdown = self::creditBreakdown($invoice, self::forCredit($invoice));

        return $invoice->items->values()->map(fn (InvoiceItem $item) => (int) ($breakdown[$item->id]['gross'] ?? 0))->all();
    }

    /**
     * itemBreakdown() of forCredit(): across an offset the printed lines of a
     * position say nothing about the VAT to correct.
     *
     * @return array<int, array{gross: int, net: int, vat: int, rates: list<array{rate: int, net: int, vat: int}>}>
     */
    private static function creditBreakdown(Invoice $invoice, self $full): array
    {
        $printed = self::itemBreakdown($invoice);

        if (self::offsetDocument($invoice) === null) {
            return $printed;
        }

        [$free, $picked] = $invoice->items->partition(fn (InvoiceItem $item) => $item->payment_installment_id === null);
        $left = collect($full->rates)->keyBy('rate')->all();

        foreach ($free as $item) {
            foreach ($printed[$item->id]['rates'] as $line) {
                $left[$line['rate']] ??= ['rate' => $line['rate'], 'net' => 0, 'vat' => 0];
                $left[$line['rate']]['net'] -= $line['net'];
                $left[$line['rate']]['vat'] -= $line['vat'];
            }
        }

        $weights = $picked->mapWithKeys(fn (InvoiceItem $item) => [$item->id => (int) $item->installment?->amount])->all();
        $breakdown = array_intersect_key($printed, $free->keyBy('id')->all());

        foreach ($picked as $item) {
            $breakdown[$item->id] = ['gross' => 0, 'net' => 0, 'vat' => 0, 'rates' => []];
        }

        foreach ($left as $rate => $line) {
            $net = self::allocateInteger($line['net'], $weights);
            $vat = self::allocateInteger($line['vat'], $weights);

            foreach (array_keys($weights) as $id) {
                $breakdown[$id]['rates'][] = ['rate' => $rate, 'net' => $net[$id], 'vat' => $vat[$id]];
                $breakdown[$id]['net'] += $net[$id];
                $breakdown[$id]['vat'] += $vat[$id];
                $breakdown[$id]['gross'] += $net[$id] + $vat[$id];
            }
        }

        return $breakdown;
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
     * Credit note amount attributable to the plan rate(s) on $invoice, derived
     * from allocateCreditLedger() so position-bound and unallocated credits
     * follow one single sequential rule (no phantom deposits on final invoices).
     */
    public static function rateCreditedAmount(Invoice $invoice, ?int $rateGross = null): int
    {
        $invoice->loadMissing(['creditNotes', 'items.installment', 'installments.plan']);
        $credited = $invoice->creditedAmount();

        if ($credited === 0) {
            return 0;
        }

        $invoiceGross = $invoice->amount();
        $rateGross ??= self::forRatePortion($invoice)->gross;

        if ($invoiceGross <= 0 || $rateGross >= $invoiceGross) {
            return $credited;
        }

        $ledger = self::allocateCreditLedger($invoice);
        $rateItemIds = $invoice->items
            ->whereNotNull('payment_installment_id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $allocated = 0;

        if ($rateItemIds !== []) {
            foreach ($ledger['noteItemCredits'] as $byItem) {
                foreach ($rateItemIds as $itemId) {
                    $allocated += $byItem[$itemId] ?? 0;
                }
            }
        } else {
            $rateInstIds = $invoice->installments
                ->whereNotNull('payment_plan_id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            foreach ($ledger['noteInstallmentCredits'] as $byInst) {
                foreach ($rateInstIds as $instId) {
                    $allocated += $byInst[$instId] ?? 0;
                }
            }
        }

        return min($rateGross, max(0, $allocated));
    }

    /**
     * Credit note amount unambiguously attributable to one installment.
     * Unallocated partial credit notes on multi-installment invoices return 0
     * instead of guessing a split.
     */
    public static function attributedCreditForInstallment(PaymentInstallment $installment): int
    {
        $invoice = $installment->invoice;

        if ($invoice === null || $invoice->isCancelled()) {
            return 0;
        }

        $invoice->loadMissing(['creditNotes', 'items', 'installments']);

        if ($invoice->creditNotes->isEmpty()) {
            return 0;
        }

        $invoiceAmount = $invoice->amount();

        if ($invoiceAmount <= 0) {
            return 0;
        }

        $totalCredited = $invoice->creditedAmount();

        if ($totalCredited >= $invoiceAmount) {
            return (int) $installment->amount;
        }

        if ($invoice->installments->count() === 1) {
            return min((int) $installment->amount, $totalCredited);
        }

        if ($invoice->isImported()) {
            return self::importedAttributedCreditForInstallment($invoice, $installment, $totalCredited);
        }

        $breakdown = null;
        $attributed = 0;

        foreach ($invoice->creditNotes as $note) {
            $attributed += self::attributedCreditForNote($invoice, $installment, $note, $breakdown);
        }

        return min((int) $installment->amount, max(0, $attributed));
    }

    /**
     * Credit notes belonging to one installment for portal/plan presentation.
     * Always reports the full document amount. Notes exclusive to one
     * installment appear only there; multi-installment and unallocated notes
     * appear on every installment they cover.
     *
     * @return list<array{id: string, number: string, amount: int, refundAmount: int, issuedOn: string, hasDocument: bool}>
     */
    public static function creditNotesForInstallment(PaymentInstallment $installment): array
    {
        $invoice = $installment->invoice;

        if ($invoice === null || $installment->isCancelled()) {
            return [];
        }

        $invoice->loadMissing(['creditNotes', 'items', 'installments']);

        if ($invoice->creditNotes->isEmpty()) {
            return [];
        }

        $format = fn (CreditNote $note): array => [
            'id' => $note->public_id,
            'number' => $note->number,
            'amount' => (int) $note->amount,
            'refundAmount' => $note->effectiveRefundAmount(),
            'issuedOn' => $note->issued_at->format('Y-m-d'),
            'hasDocument' => ! $note->isImported() || $note->pdf_path !== null,
        ];

        if ($invoice->installments->count() === 1 || $invoice->isImported()) {
            return $invoice->creditNotes
                ->map($format)
                ->values()
                ->all();
        }

        $ledger = self::allocateCreditLedger($invoice);
        $instId = (int) $installment->id;
        $entries = [];

        foreach ($invoice->creditNotes as $note) {
            $key = self::creditNoteLedgerKey($note);

            if (($ledger['noteInstallmentCredits'][$key][$instId] ?? 0) > 0) {
                $entries[] = $format($note);
            }
        }

        return $entries;
    }

    /**
     * Imported invoices split payments across multiple synthetic installments
     * while credit notes sit on the invoice as a whole. Paid rows with an
     * unpaid gap consume their credit share first (they were settled with
     * credit), then open rows receive the rest in sort_order so remaining()
     * sums to exact openAmount() under any payment/undo/credit sequence.
     */
    private static function importedAttributedCreditForInstallment(
        Invoice $invoice,
        PaymentInstallment $target,
        int $totalCredited,
    ): int {
        if ($target->isCancelled() || $totalCredited <= 0) {
            return 0;
        }

        $live = $invoice->installments
            ->reject(fn (PaymentInstallment $row) => $row->isCancelled())
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
            ->values();

        $ordered = $live->filter(fn (PaymentInstallment $row) => $row->status === PaymentInstallmentStatus::Paid)
            ->concat($live->reject(fn (PaymentInstallment $row) => $row->status === PaymentInstallmentStatus::Paid));

        $creditLeft = $totalCredited;

        foreach ($ordered as $row) {
            $unpaid = max(0, (int) $row->amount - $row->effectivePaidAmount());
            $slice = min($unpaid, $creditLeft);

            if ($row->is($target)) {
                return $slice;
            }

            $creditLeft -= $slice;

            if ($creditLeft <= 0) {
                return 0;
            }
        }

        return 0;
    }

    /**
     * Exact gross amount of a single credit note unambiguously attributable to
     * $installment on a multi-installment $invoice, or 0 when unrelated/ambiguous.
     *
     * @param  array<int, array{gross: int, net: int, vat: int, rates: list<array{rate: int, net: int, vat: int}>}>|null  $breakdown
     */
    private static function attributedCreditForNote(
        Invoice $invoice,
        PaymentInstallment $installment,
        CreditNote $note,
        ?array &$breakdown,
    ): int {
        $noteAmount = (int) $note->amount;
        $allItemIds = $invoice->items->pluck('id')->map(fn ($id) => (int) $id)->all();
        $ownItemIds = ($installment->payment_plan_id === null
            ? $invoice->items->whereNull('payment_installment_id')
            : $invoice->items->where('payment_installment_id', $installment->id))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $itemIds = is_array($note->credited_item_ids) && $note->credited_item_ids !== []
            ? array_values(array_map('intval', $note->credited_item_ids))
            : null;

        if ($itemIds !== null) {
            if (count(array_intersect($itemIds, $allItemIds)) !== count($itemIds)) {
                return 0;
            }

            $matchedOwn = array_values(array_intersect($itemIds, $ownItemIds));

            if ($matchedOwn === []) {
                return 0;
            }

            if (count($matchedOwn) === count($itemIds)) {
                return $noteAmount;
            }

            $breakdown ??= self::itemBreakdown($invoice);
            $allMatchedGross = 0;
            $ownMatchedGross = 0;

            foreach ($itemIds as $itemId) {
                $itemGross = (int) ($breakdown[$itemId]['gross'] ?? 0);
                $allMatchedGross += $itemGross;

                if (in_array($itemId, $ownItemIds, true)) {
                    $ownMatchedGross += $itemGross;
                }
            }

            return $allMatchedGross > 0 && $noteAmount === $allMatchedGross ? $ownMatchedGross : 0;
        }

        if ($installment->payment_plan_id !== null && $note->settlement_key !== null) {
            $planPublicId = $installment->relationLoaded('plan')
                ? $installment->plan?->public_id
                : PaymentPlan::query()->whereKey($installment->payment_plan_id)->value('public_id');

            if ($planPublicId !== null) {
                $prefix = "settle:{$planPublicId}:{$installment->public_id}";

                if ($note->settlement_key === $prefix || str_starts_with($note->settlement_key, $prefix.':part:')) {
                    return $noteAmount;
                }
            }
        }

        return 0;
    }

    /**
     * Total credited amount on $invoice attributable to $matchingItems,
     * derived directly from allocateCreditLedger() so QuoteLines::billedGross()
     * matches remaining item balances across every sequence of credit notes.
     *
     * @param  Collection<int, InvoiceItem>  $matchingItems
     */
    public static function attributedCreditForItems(Invoice $invoice, Collection $matchingItems, int $matchingShare): int
    {
        $invoice->loadMissing(['items.installment', 'installments.plan', 'creditNotes']);

        if ($invoice->creditNotes->isEmpty() || $matchingItems->isEmpty()) {
            return 0;
        }

        $invoiceGross = $invoice->amount();

        if ($invoiceGross <= 0) {
            return 0;
        }

        if ($invoice->creditedAmount() >= $invoiceGross) {
            return $matchingShare;
        }

        $ledger = self::allocateCreditLedger($invoice);
        $matchingIds = $matchingItems->pluck('id')->map(fn ($id) => (int) $id)->all();
        $allocated = 0;

        foreach ($ledger['noteItemCredits'] as $byItem) {
            foreach ($matchingIds as $itemId) {
                $allocated += $byItem[$itemId] ?? 0;
            }
        }

        return min($matchingShare, max(0, $allocated));
    }

    /**
     * Stable ledger key for a credit note (persisted or unsaved).
     */
    private static function creditNoteLedgerKey(CreditNote $note): string
    {
        return $note->exists ? 'id:'.$note->id : 'obj:'.spl_object_id($note);
    }

    /**
     * Single chronological server source of truth allocating every credit note
     * on $invoice (plus optional pending attempts and simulated planned items)
     * in strict chronological order (`issued_at asc, id asc`), respecting each
     * note's proven `tax_lines` and running remaining balances.
     *
     * Used by PaymentPlanData/PortalPaymentPlanData (refundedForInstallmentGroup,
     * creditNotesForInstallment), RevenueReport & BookingFunnel
     * (creditAmountForLiveInstallments), QuoteLines (attributedCreditForItems),
     * deposits (rateCreditedAmount), forCreditNote (remainingItemTax), and
     * IssueCreditNote (remainingItemBalances).
     *
     * @param  Collection<int, CreditNote>|null  $creditNotes
     * @param  Collection<int, CreditNoteRefundAttempt>|null  $pendingAttempts
     * @param  list<int>  $additionalPlannedItemIds
     * @param  list<int>  $reclaimForItemIds
     * @return array{
     *     remainingItems: array<int, int>,
     *     remainingItemTax: array<int, array<int, array{net: int, vat: int}>>|null,
     *     noteItemCredits: array<string, array<int, int>>,
     *     noteInstallmentCredits: array<string, array<int, int>>,
     *     noteInstallmentRefunds: array<string, array<int, int>>,
     *     remainingInstallmentPaid: array<int, int>,
     *     remainingInstallmentGross: array<int, int>,
     *     looseItemCredits: array<int, int>,
     * }
     */
    public static function allocateCreditLedger(
        Invoice $invoice,
        ?Collection $creditNotes = null,
        ?Collection $pendingAttempts = null,
        array $additionalPlannedItemIds = [],
        array $reclaimForItemIds = [],
    ): array {
        $invoice->loadMissing(['items.installment', 'installments.plan.case', 'creditNotes']);

        $notes = ($creditNotes ?? $invoice->creditNotes)
            ->sortBy([['issued_at', 'asc'], ['id', 'asc']])
            ->values();

        (new EloquentCollection($notes->filter(fn (CreditNote $note) => $note->exists)->all()))->loadMissing('lines');

        $freeInstallment = $invoice->installments->firstWhere('payment_plan_id', null);
        $hasItems = $invoice->items->isNotEmpty();
        $full = self::forCredit($invoice);

        /** @var array<int, int> $remainingItems */
        $remainingItems = [];
        /** @var array<int, array<int, array{net: int, vat: int}>> $remainingTax */
        $remainingTax = [];
        /** @var array<int, int> $itemInstallment */
        $itemInstallment = [];
        /** @var array<int, list<int>> $installmentItems */
        $installmentItems = [];
        /** @var array<int, int> $remainingInstGross */
        $remainingInstGross = [];
        /** @var array<int, int> $remainingInstPaid */
        $remainingInstPaid = [];
        /** @var list<int> $allInstallmentIds */
        $allInstallmentIds = [];
        /** @var list<int> $liveInstallmentIds */
        $liveInstallmentIds = [];

        foreach ($invoice->installments as $row) {
            $instId = (int) $row->id;
            $allInstallmentIds[] = $instId;
            $installmentItems[$instId] = [];
            $remainingInstGross[$instId] = (int) $row->amount;
            $remainingInstPaid[$instId] = $row->isCancelled() ? 0 : $row->effectivePaidAmount();

            if (! $row->isCancelled()) {
                $liveInstallmentIds[] = $instId;
            }
        }

        $breakdown = $hasItems ? self::creditBreakdown($invoice, $full) : [];
        $taxValid = $hasItems;

        if ($hasItems) {
            foreach ($invoice->items as $item) {
                $itemId = (int) $item->id;
                $gross = max(0, (int) ($breakdown[$itemId]['gross'] ?? 0));
                $remainingItems[$itemId] = $gross;
                $remainingTax[$itemId] = [];

                foreach ($breakdown[$itemId]['rates'] ?? [] as $rateLine) {
                    $r = (int) $rateLine['rate'];
                    $remainingTax[$itemId][$r] ??= ['net' => 0, 'vat' => 0];
                    $remainingTax[$itemId][$r]['net'] += (int) $rateLine['net'];
                    $remainingTax[$itemId][$r]['vat'] += (int) $rateLine['vat'];
                }

                $instId = $item->payment_installment_id !== null
                    ? (int) $item->payment_installment_id
                    : ($freeInstallment !== null ? (int) $freeInstallment->id : 0);

                $itemInstallment[$itemId] = $instId;

                if ($instId > 0) {
                    $installmentItems[$instId] ??= [];
                    $installmentItems[$instId][] = $itemId;
                }
            }

            foreach ($installmentItems as $instId => $itemIds) {
                if ($itemIds !== []) {
                    $remainingInstGross[$instId] = array_sum(
                        array_map(fn (int $id) => $remainingItems[$id] ?? 0, $itemIds),
                    );
                }
            }
        }

        /** @var array<string, array<int, int>> $noteItemCredits */
        $noteItemCredits = [];
        /** @var array<string, array<int, int>> $noteInstallmentCredits */
        $noteInstallmentCredits = [];
        /** @var array<string, array<int, int>> $noteInstallmentRefunds */
        $noteInstallmentRefunds = [];
        /** @var list<string> $unallocatedKeys */
        $unallocatedKeys = [];
        /** @var array<int, int> $looseItemCredits stored unpositioned credit per position */
        $looseItemCredits = [];

        $allocateRefundAcross = static function (
            int $noteRefund,
            array $preferredWeights,
            array $fallbackInstIds,
        ) use (&$remainingInstPaid, $liveInstallmentIds): array {
            $refunded = [];
            $left = max(0, $noteRefund);

            $applyStage = static function (array $weights) use (&$left, &$remainingInstPaid, &$refunded): void {
                if ($left <= 0) {
                    return;
                }

                $filtered = [];

                foreach ($weights as $instId => $weight) {
                    $capped = min((int) $weight, $remainingInstPaid[(int) $instId] ?? 0);

                    if ($capped > 0) {
                        $filtered[(int) $instId] = $capped;
                    }
                }

                $pool = array_sum($filtered);

                if ($pool <= 0) {
                    return;
                }

                $take = min($left, $pool);

                foreach (self::allocateInteger($take, $filtered) as $instId => $slice) {
                    if ($slice <= 0) {
                        continue;
                    }

                    $remainingInstPaid[$instId] = max(0, $remainingInstPaid[$instId] - $slice);
                    $refunded[$instId] = ($refunded[$instId] ?? 0) + $slice;
                    $left -= $slice;
                }
            };

            $applyStage($preferredWeights);

            if ($left > 0 && $fallbackInstIds !== []) {
                $fallbackWeights = [];

                foreach ($fallbackInstIds as $instId) {
                    $fallbackWeights[(int) $instId] = $remainingInstPaid[(int) $instId] ?? 0;
                }

                $applyStage($fallbackWeights);
            }

            if ($left > 0) {
                $allLiveWeights = [];

                foreach ($liveInstallmentIds as $instId) {
                    $allLiveWeights[$instId] = $remainingInstPaid[$instId] ?? 0;
                }

                $applyStage($allLiveWeights);
            }

            return $refunded;
        };

        $deductInstallmentSlice = static function (
            string $key,
            int $instId,
            int $slice,
        ) use (
            $hasItems,
            $installmentItems,
            &$remainingItems,
            &$remainingInstGross,
            &$noteItemCredits,
            &$noteInstallmentCredits,
        ): void {
            if ($slice <= 0) {
                return;
            }

            $remainingInstGross[$instId] = max(0, ($remainingInstGross[$instId] ?? 0) - $slice);
            $noteInstallmentCredits[$key][$instId] = ($noteInstallmentCredits[$key][$instId] ?? 0) + $slice;

            if (! $hasItems) {
                return;
            }

            $itemWeights = [];

            foreach ($installmentItems[$instId] ?? [] as $itemId) {
                if (($remainingItems[$itemId] ?? 0) > 0) {
                    $itemWeights[$itemId] = $remainingItems[$itemId];
                }
            }

            $itemPool = array_sum($itemWeights);

            if ($itemPool <= 0) {
                return;
            }

            $toDeduct = min($slice, $itemPool);

            foreach (self::allocateInteger($toDeduct, $itemWeights) as $itemId => $itemSlice) {
                if ($itemSlice <= 0) {
                    continue;
                }

                $remainingItems[$itemId] = max(0, $remainingItems[$itemId] - $itemSlice);
                $noteItemCredits[$key][$itemId] = ($noteItemCredits[$key][$itemId] ?? 0) + $itemSlice;
            }
        };

        $reclaimFromEarlierUnallocated = static function (
            array $targetItems,
            array $targetInsts,
            int $shortfall,
        ) use (
            &$unallocatedKeys,
            &$noteItemCredits,
            &$noteInstallmentCredits,
            &$noteInstallmentRefunds,
            &$remainingItems,
            &$remainingInstGross,
            &$remainingInstPaid,
            &$taxValid,
            $itemInstallment,
            $liveInstallmentIds,
            $installmentItems,
        ): void {
            $nonTargetItems = [];

            foreach ($liveInstallmentIds as $instId) {
                foreach ($installmentItems[$instId] ?? [] as $itemId) {
                    if (! in_array($itemId, $targetItems, true)) {
                        $nonTargetItems[] = $itemId;
                    }
                }
            }

            foreach ($unallocatedKeys as $uKey) {
                if ($shortfall <= 0) {
                    break;
                }

                foreach ($targetItems as $targetId) {
                    if ($shortfall <= 0) {
                        break;
                    }

                    $taken = $noteItemCredits[$uKey][$targetId] ?? 0;

                    if ($taken <= 0) {
                        continue;
                    }

                    $tInst = $itemInstallment[$targetId] ?? 0;

                    $applyPass = static function (bool $cashBackedOnly) use (
                        $uKey,
                        $targetId,
                        $tInst,
                        &$shortfall,
                        &$taken,
                        &$taxValid,
                        &$noteItemCredits,
                        &$noteInstallmentCredits,
                        &$noteInstallmentRefunds,
                        &$remainingItems,
                        &$remainingInstGross,
                        &$remainingInstPaid,
                        $nonTargetItems,
                        $itemInstallment,
                    ): void {
                        if ($shortfall <= 0 || $taken <= 0) {
                            return;
                        }

                        $tInstUnpaidSlack = $tInst > 0
                            ? max(0, ($noteInstallmentCredits[$uKey][$tInst] ?? 0) - ($noteInstallmentRefunds[$uKey][$tInst] ?? 0))
                            : PHP_INT_MAX;

                        if (! $cashBackedOnly && $tInstUnpaidSlack <= 0) {
                            return;
                        }

                        $itemsByInst = [];

                        foreach ($nonTargetItems as $otherId) {
                            $rem = $remainingItems[$otherId] ?? 0;

                            if ($rem > 0) {
                                $oInst = $itemInstallment[$otherId] ?? 0;
                                $itemsByInst[$oInst][$otherId] = $rem;
                            }
                        }

                        $instCaps = [];

                        foreach ($itemsByInst as $oInst => $itemMap) {
                            $sum = array_sum($itemMap);

                            if ($oInst === $tInst || $oInst === 0) {
                                if ($cashBackedOnly) {
                                    $instCaps[$oInst] = $sum;
                                }
                            } elseif ($cashBackedOnly) {
                                $cap = min($sum, $remainingInstPaid[$oInst] ?? 0);

                                if ($cap > 0) {
                                    $instCaps[$oInst] = $cap;
                                }
                            } else {
                                $instCaps[$oInst] = $sum;
                            }
                        }

                        $pool = array_sum($instCaps);

                        if ($pool <= 0) {
                            return;
                        }

                        $maxMove = $cashBackedOnly ? $pool : min($pool, $tInstUnpaidSlack);
                        $reclaim = min($shortfall, $taken, $maxMove);

                        if ($reclaim <= 0) {
                            return;
                        }

                        $taxValid = false;
                        $noteItemCredits[$uKey][$targetId] -= $reclaim;

                        if ($noteItemCredits[$uKey][$targetId] === 0) {
                            unset($noteItemCredits[$uKey][$targetId]);
                        }

                        $remainingItems[$targetId] += $reclaim;

                        if ($tInst > 0) {
                            $noteInstallmentCredits[$uKey][$tInst] = max(0, ($noteInstallmentCredits[$uKey][$tInst] ?? 0) - $reclaim);

                            if ($noteInstallmentCredits[$uKey][$tInst] === 0) {
                                unset($noteInstallmentCredits[$uKey][$tInst]);
                            }

                            $remainingInstGross[$tInst] = ($remainingInstGross[$tInst] ?? 0) + $reclaim;
                        }

                        $movedOutByInst = [];

                        foreach (self::allocateInteger($reclaim, $instCaps) as $oInst => $instSlice) {
                            if ($instSlice <= 0) {
                                continue;
                            }

                            foreach (self::allocateInteger($instSlice, $itemsByInst[$oInst]) as $otherId => $slice) {
                                if ($slice <= 0) {
                                    continue;
                                }

                                $remainingItems[$otherId] = max(0, $remainingItems[$otherId] - $slice);
                                $noteItemCredits[$uKey][$otherId] = ($noteItemCredits[$uKey][$otherId] ?? 0) + $slice;

                                if ($oInst > 0) {
                                    $remainingInstGross[$oInst] = max(0, ($remainingInstGross[$oInst] ?? 0) - $slice);
                                    $noteInstallmentCredits[$uKey][$oInst] = ($noteInstallmentCredits[$uKey][$oInst] ?? 0) + $slice;

                                    if ($oInst !== $tInst) {
                                        $movedOutByInst[$oInst] = ($movedOutByInst[$oInst] ?? 0) + $slice;
                                    }
                                }
                            }
                        }

                        if ($cashBackedOnly && $tInst > 0 && ($noteInstallmentRefunds[$uKey][$tInst] ?? 0) > 0) {
                            foreach ($movedOutByInst as $otherInst => $movedOut) {
                                $rMove = min(
                                    $movedOut,
                                    $noteInstallmentRefunds[$uKey][$tInst] ?? 0,
                                    $remainingInstPaid[$otherInst] ?? 0,
                                );

                                if ($rMove <= 0) {
                                    continue;
                                }

                                $noteInstallmentRefunds[$uKey][$tInst] -= $rMove;

                                if ($noteInstallmentRefunds[$uKey][$tInst] === 0) {
                                    unset($noteInstallmentRefunds[$uKey][$tInst]);
                                }

                                $remainingInstPaid[$tInst] = ($remainingInstPaid[$tInst] ?? 0) + $rMove;
                                $remainingInstPaid[$otherInst] = max(0, ($remainingInstPaid[$otherInst] ?? 0) - $rMove);
                                $noteInstallmentRefunds[$uKey][$otherInst] = ($noteInstallmentRefunds[$uKey][$otherInst] ?? 0) + $rMove;
                            }
                        }

                        $taken -= $reclaim;
                        $shortfall -= $reclaim;
                    };

                    $applyPass(true);
                    $applyPass(false);
                }
            }
        };

        // Single chronological pass over every credit note on the invoice
        foreach ($notes as $note) {
            $key = self::creditNoteLedgerKey($note);
            $noteItemCredits[$key] = [];
            $noteInstallmentCredits[$key] = [];
            $noteInstallmentRefunds[$key] = [];

            $noteAmount = max(0, (int) $note->amount);
            $noteRefund = max(0, $note->effectiveRefundAmount());

            // Allocated once at issue; nothing below moves it again.
            if ($note->exists && $note->lines->isNotEmpty()) {
                foreach ($note->lines as $line) {
                    $itemId = (int) $line->invoice_item_id;
                    $instId = $itemInstallment[$itemId] ?? 0;
                    $remainingItems[$itemId] = max(0, ($remainingItems[$itemId] ?? 0) - $line->amount);
                    $noteItemCredits[$key][$itemId] = ($noteItemCredits[$key][$itemId] ?? 0) + $line->amount;

                    if ($note->credited_item_ids === null && $note->settlement_key === null) {
                        $looseItemCredits[$itemId] = ($looseItemCredits[$itemId] ?? 0) + $line->amount;
                    }

                    if ($instId > 0) {
                        $remainingInstGross[$instId] = max(0, ($remainingInstGross[$instId] ?? 0) - $line->amount);
                        $noteInstallmentCredits[$key][$instId] = ($noteInstallmentCredits[$key][$instId] ?? 0) + $line->amount;
                    }

                    $payer = (int) $line->payment_installment_id;

                    if ($line->refund_amount > 0 && isset($remainingInstPaid[$payer])) {
                        $remainingInstPaid[$payer] = max(0, $remainingInstPaid[$payer] - $line->refund_amount);
                        $noteInstallmentRefunds[$key][$payer] = ($noteInstallmentRefunds[$key][$payer] ?? 0) + $line->refund_amount;
                    }

                    if ($line->tax_lines === null) {
                        $taxValid = false;
                    }

                    foreach ($line->tax_lines ?? [] as $tax) {
                        $rate = (int) $tax['rate'];
                        $remainingTax[$itemId][$rate]['net'] = ($remainingTax[$itemId][$rate]['net'] ?? 0) - (int) $tax['net'];
                        $remainingTax[$itemId][$rate]['vat'] = ($remainingTax[$itemId][$rate]['vat'] ?? 0) - (int) $tax['vat'];
                    }
                }

                continue;
            }

            $itemIds = is_array($note->credited_item_ids) && $note->credited_item_ids !== []
                ? array_values(array_unique(array_map('intval', $note->credited_item_ids)))
                : null;

            $isExplicit = false;
            /** @var list<int> $targetItems */
            $targetItems = [];
            /** @var list<int> $targetInsts */
            $targetInsts = [];

            if ($hasItems && $itemIds !== null && count(array_intersect($itemIds, array_keys($remainingItems))) === count($itemIds)) {
                $isExplicit = true;
                $targetItems = $itemIds;
                $targetInsts = array_values(array_unique(array_filter(
                    array_map(fn (int $id) => $itemInstallment[$id] ?? 0, $itemIds),
                    fn (int $id) => $id > 0,
                )));
            } else {
                $settledTarget = self::settlementTargetInstallment($invoice, $note);

                if ($settledTarget !== null) {
                    $isExplicit = true;
                    $instId = (int) $settledTarget->id;
                    $targetItems = $installmentItems[$instId] ?? [];
                    $targetInsts = [$instId];
                }
            }

            $priorFigures = null;

            if ($hasItems && $noteAmount > 0) {
                $note->setRelation('invoice', $invoice);
                $priorFigures = self::provenCreditNoteFigures($invoice, $full, $note);

                if ($priorFigures === null) {
                    $taxValid = false;
                }
            }

            if ($isExplicit) {
                if ($hasItems && $targetItems !== [] && $noteAmount > 0) {
                    $targetPool = array_sum(array_map(fn (int $id) => $remainingItems[$id] ?? 0, $targetItems));

                    if ($targetPool < $noteAmount && $unallocatedKeys !== []) {
                        $reclaimFromEarlierUnallocated($targetItems, $targetInsts, $noteAmount - $targetPool);
                    }

                    $placeItems = $targetItems;
                    $placeAmount = $noteAmount;
                    $targetPool = array_sum(array_map(fn (int $id) => $remainingItems[$id] ?? 0, $targetItems));
                    $borrow = count($full->rates) <= 1
                        ? min($noteAmount - $targetPool, self::borrowable($remainingItems, $looseItemCredits, $targetItems))
                        : 0;

                    // A stored Gutschrift cannot move off a position, so this one takes
                    // what it left elsewhere: the refundable sum stays the same.
                    if ($borrow > 0) {
                        $others = array_values(array_diff(array_keys($remainingItems), $targetItems));
                        $near = array_values(array_filter($others, fn (int $id) => in_array($itemInstallment[$id] ?? 0, $targetInsts, true)));
                        $sum = fn (array $ids) => array_sum(array_map(fn (int $id) => $remainingItems[$id] ?? 0, $ids));
                        $exhaust = $targetItems;
                        $rest = $borrow;

                        // The same rate's positions first, in full where they do not cover it.
                        if ($sum($near) < $rest) {
                            $exhaust = [...$exhaust, ...$near];
                            $others = array_values(array_diff($others, $near));
                            $rest -= $sum($near);
                        } else {
                            $others = $near;
                        }

                        foreach ($exhaust as $itemId) {
                            $slice = $remainingItems[$itemId] ?? 0;

                            if ($slice <= 0) {
                                continue;
                            }

                            $remainingItems[$itemId] = 0;
                            $noteItemCredits[$key][$itemId] = ($noteItemCredits[$key][$itemId] ?? 0) + $slice;
                            $instId = $itemInstallment[$itemId] ?? 0;

                            if ($instId > 0) {
                                $remainingInstGross[$instId] = max(0, ($remainingInstGross[$instId] ?? 0) - $slice);
                                $noteInstallmentCredits[$key][$instId] = ($noteInstallmentCredits[$key][$instId] ?? 0) + $slice;
                            }

                            foreach ($remainingTax[$itemId] ?? [] as $rate => $tax) {
                                $remainingTax[$itemId][$rate] = ['net' => 0, 'vat' => 0];

                                if ($priorFigures !== null) {
                                    $priorFigures = $priorFigures->less($rate, $tax['net'], $tax['vat']);
                                }
                            }
                        }

                        $left = $borrow;

                        foreach ($targetItems as $itemId) {
                            $slice = min($left, $looseItemCredits[$itemId] ?? 0);
                            $looseItemCredits[$itemId] = ($looseItemCredits[$itemId] ?? 0) - $slice;
                            $left -= $slice;
                        }

                        $backed = array_values(array_filter($others, fn (int $id) => ($remainingInstPaid[$itemInstallment[$id] ?? 0] ?? 0) > 0));
                        $placeItems = $sum($backed) >= $rest ? $backed : $others;
                        $placeAmount = $rest;
                    }

                    $allocatedByItem = null;

                    if ($taxValid && $priorFigures !== null) {
                        $allocatedByItem = self::allocateNoteByTaxLines(
                            null,
                            $placeItems,
                            $priorFigures,
                            $installmentItems,
                            $remainingTax,
                        );

                        if ($allocatedByItem === null) {
                            $taxValid = false;
                        }
                    }

                    if ($allocatedByItem === null) {
                        $weights = [];

                        foreach ($placeItems as $itemId) {
                            if (($remainingItems[$itemId] ?? 0) > 0) {
                                $weights[$itemId] = $remainingItems[$itemId];
                            }
                        }

                        $pool = array_sum($weights);
                        $allocatedByItem = $pool > 0
                            ? self::allocateInteger(min($placeAmount, $pool), $weights)
                            : [];
                    }

                    foreach ($allocatedByItem as $itemId => $slice) {
                        if ($slice <= 0) {
                            continue;
                        }

                        $remainingItems[$itemId] = max(0, $remainingItems[$itemId] - $slice);
                        $noteItemCredits[$key][$itemId] = ($noteItemCredits[$key][$itemId] ?? 0) + $slice;

                        $instId = $itemInstallment[$itemId] ?? 0;

                        if ($instId > 0) {
                            $remainingInstGross[$instId] = max(0, ($remainingInstGross[$instId] ?? 0) - $slice);
                            $noteInstallmentCredits[$key][$instId] = ($noteInstallmentCredits[$key][$instId] ?? 0) + $slice;
                        }
                    }
                } elseif ($targetInsts !== [] && $noteAmount > 0) {
                    $weights = [];

                    foreach ($targetInsts as $instId) {
                        if (($remainingInstGross[$instId] ?? 0) > 0) {
                            $weights[$instId] = $remainingInstGross[$instId];
                        }
                    }

                    $pool = array_sum($weights);

                    if ($pool > 0) {
                        $take = min($noteAmount, $pool);

                        foreach (self::allocateInteger($take, $weights) as $instId => $slice) {
                            $deductInstallmentSlice($key, $instId, $slice);
                        }
                    }
                }

                if ($noteRefund > 0) {
                    $noteInstallmentRefunds[$key] = $allocateRefundAcross(
                        $noteRefund,
                        $noteInstallmentCredits[$key],
                        $targetInsts,
                    );
                }

                continue;
            }

            // Unallocated note: determine per-installment gross caps from paid cash + unpaid tiers
            $unallocatedKeys[] = $key;
            $creditLeft = $noteAmount;
            /** @var array<int, int> $instCreditCaps */
            $instCreditCaps = [];

            if ($noteRefund > 0) {
                $paidGrossWeights = [];

                foreach ($liveInstallmentIds as $instId) {
                    $w = min($remainingInstGross[$instId] ?? 0, $remainingInstPaid[$instId] ?? 0);

                    if ($w > 0) {
                        $paidGrossWeights[$instId] = $w;
                    }
                }

                $refundAlloc = $allocateRefundAcross($noteRefund, $paidGrossWeights, $liveInstallmentIds);
                $noteInstallmentRefunds[$key] = $refundAlloc;

                foreach ($refundAlloc as $instId => $refSlice) {
                    $creditSlice = min($creditLeft, $refSlice, $remainingInstGross[$instId] ?? 0);

                    if ($creditSlice > 0) {
                        $instCreditCaps[$instId] = ($instCreditCaps[$instId] ?? 0) + $creditSlice;
                        $creditLeft -= $creditSlice;
                    }
                }
            }

            if ($creditLeft > 0) {
                $trialGross = $remainingInstGross;

                foreach ($instCreditCaps as $instId => $cap) {
                    $trialGross[$instId] = max(0, ($trialGross[$instId] ?? 0) - $cap);
                }

                $tiers = [
                    // Unpaid portion of live installments first
                    function () use ($liveInstallmentIds, &$trialGross, &$remainingInstPaid): array {
                        $weights = [];

                        foreach ($liveInstallmentIds as $instId) {
                            $unpaid = max(0, ($trialGross[$instId] ?? 0) - ($remainingInstPaid[$instId] ?? 0));

                            if ($unpaid > 0) {
                                $weights[$instId] = $unpaid;
                            }
                        }

                        return $weights;
                    },
                    // Any remaining live installment gross
                    function () use ($liveInstallmentIds, &$trialGross): array {
                        $weights = [];

                        foreach ($liveInstallmentIds as $instId) {
                            if (($trialGross[$instId] ?? 0) > 0) {
                                $weights[$instId] = $trialGross[$instId];
                            }
                        }

                        return $weights;
                    },
                    // Fallback: any remaining installment gross (including cancelled)
                    function () use ($allInstallmentIds, &$trialGross): array {
                        $weights = [];

                        foreach ($allInstallmentIds as $instId) {
                            if (($trialGross[$instId] ?? 0) > 0) {
                                $weights[$instId] = $trialGross[$instId];
                            }
                        }

                        return $weights;
                    },
                ];

                foreach ($tiers as $buildWeights) {
                    if ($creditLeft <= 0) {
                        break;
                    }

                    $weights = $buildWeights();
                    $pool = array_sum($weights);

                    if ($pool <= 0) {
                        continue;
                    }

                    $take = min($creditLeft, $pool);

                    foreach (self::allocateInteger($take, $weights) as $instId => $slice) {
                        $instCreditCaps[$instId] = ($instCreditCaps[$instId] ?? 0) + $slice;
                        $trialGross[$instId] = max(0, ($trialGross[$instId] ?? 0) - $slice);
                        $creditLeft -= $slice;
                    }
                }
            }

            if ($hasItems && $instCreditCaps !== []) {
                $eligibleItems = [];

                foreach (array_keys($instCreditCaps) as $instId) {
                    foreach ($installmentItems[$instId] ?? [] as $itemId) {
                        $eligibleItems[] = $itemId;
                    }
                }

                $allocatedByItem = null;

                if ($taxValid && $priorFigures !== null && array_sum($instCreditCaps) === $noteAmount) {
                    $allocatedByItem = self::allocateNoteByTaxLines(
                        $instCreditCaps,
                        $eligibleItems,
                        $priorFigures,
                        $installmentItems,
                        $remainingTax,
                    );

                    if ($allocatedByItem === null) {
                        $taxValid = false;
                    }
                }

                if ($allocatedByItem !== null) {
                    foreach ($allocatedByItem as $itemId => $slice) {
                        if ($slice <= 0) {
                            continue;
                        }

                        $remainingItems[$itemId] = max(0, $remainingItems[$itemId] - $slice);
                        $noteItemCredits[$key][$itemId] = ($noteItemCredits[$key][$itemId] ?? 0) + $slice;

                        $instId = $itemInstallment[$itemId] ?? 0;

                        if ($instId > 0) {
                            $remainingInstGross[$instId] = max(0, ($remainingInstGross[$instId] ?? 0) - $slice);
                            $noteInstallmentCredits[$key][$instId] = ($noteInstallmentCredits[$key][$instId] ?? 0) + $slice;
                        }
                    }
                } else {
                    foreach ($instCreditCaps as $instId => $slice) {
                        $deductInstallmentSlice($key, $instId, $slice);
                    }
                }
            } else {
                foreach ($instCreditCaps as $instId => $slice) {
                    $deductInstallmentSlice($key, $instId, $slice);
                }
            }
        }

        // Apply optional pending refund attempts and simulated earlier plan items onto remainingItems
        foreach (($pendingAttempts ?? collect())->sortBy('id') as $pending) {
            if (! is_array($pending->credited_item_ids) || $pending->credited_item_ids === []) {
                continue;
            }

            $weights = [];

            foreach (array_unique(array_map('intval', $pending->credited_item_ids)) as $itemId) {
                if (($remainingItems[$itemId] ?? 0) > 0) {
                    $weights[$itemId] = $remainingItems[$itemId];
                }
            }

            $pool = array_sum($weights);

            if ($pool > 0 && (int) $pending->amount > 0) {
                $take = min((int) $pending->amount, $pool);

                foreach (self::allocateInteger($take, $weights) as $itemId => $slice) {
                    $remainingItems[$itemId] = max(0, $remainingItems[$itemId] - $slice);
                }
            }
        }

        foreach ($additionalPlannedItemIds as $plannedId) {
            $id = (int) $plannedId;

            if (isset($remainingItems[$id])) {
                $remainingItems[$id] = 0;
            }
        }

        if ($hasItems && $reclaimForItemIds !== [] && $unallocatedKeys !== []) {
            $reclaimTargetItems = array_values(array_intersect(
                array_unique(array_map('intval', $reclaimForItemIds)),
                array_keys($remainingItems),
            ));
            $reclaimTargetInsts = array_values(array_unique(array_filter(
                array_map(fn (int $id) => $itemInstallment[$id] ?? 0, $reclaimTargetItems),
                fn (int $id) => $id > 0,
            )));
            $maxReclaim = 0;

            foreach ($unallocatedKeys as $uKey) {
                foreach ($reclaimTargetItems as $targetId) {
                    $maxReclaim += $noteItemCredits[$uKey][$targetId] ?? 0;
                }
            }

            if ($reclaimTargetItems !== [] && $maxReclaim > 0) {
                $reclaimFromEarlierUnallocated($reclaimTargetItems, $reclaimTargetInsts, $maxReclaim);
            }
        }

        return [
            'remainingItems' => $remainingItems,
            'remainingItemTax' => $taxValid ? $remainingTax : null,
            'noteItemCredits' => $noteItemCredits,
            'noteInstallmentCredits' => $noteInstallmentCredits,
            'noteInstallmentRefunds' => $noteInstallmentRefunds,
            'remainingInstallmentPaid' => $remainingInstPaid,
            'remainingInstallmentGross' => $remainingInstGross,
            'looseItemCredits' => $looseItemCredits,
        ];
    }

    /**
     * What a Gutschrift naming these positions can still take.
     *
     * @param  list<int>  $itemIds
     */
    public static function creditableForItems(Invoice $invoice, array $itemIds): int
    {
        $ledger = self::allocateCreditLedger($invoice);
        $own = array_sum(array_intersect_key($ledger['remainingItems'], array_flip($itemIds)));

        return count(self::forCredit($invoice)->rates) <= 1
            ? $own + self::borrowable($ledger['remainingItems'], $ledger['looseItemCredits'], $itemIds)
            : $own;
    }

    /**
     * @param  array<int, int>  $remainingItems
     * @param  array<int, int>  $looseItemCredits
     * @param  list<int>  $targetItems
     */
    public static function borrowable(array $remainingItems, array $looseItemCredits, array $targetItems): int
    {
        $targets = array_flip($targetItems);

        return min(
            array_sum(array_intersect_key($looseItemCredits, $targets)),
            array_sum(array_diff_key($remainingItems, $targets)),
        );
    }

    private function less(int $rate, int $net, int $vat): self
    {
        $rates = array_map(
            fn (array $line) => (int) $line['rate'] === $rate
                ? ['rate' => $rate, 'net' => $line['net'] - $net, 'vat' => $line['vat'] - $vat]
                : $line,
            $this->rates,
        );

        return new self($this->gross - $net - $vat, $this->net - $net, $this->vat - $vat, $this->rate, $this->vatNote, $rates, $this->smallBusiness, $this->offset);
    }

    /**
     * The per-position rows a new Gutschrift is stored as: what the ledger
     * gives it now. None where the ledger cannot place the whole amount.
     *
     * @return list<array{invoice_item_id: int, payment_installment_id: ?int, amount: int, refund_amount: int, tax_lines: ?list<array{rate: int, net: int, vat: int}>}>
     */
    public static function creditRows(Invoice $invoice, CreditNote $note): array
    {
        $notes = $invoice->creditNotes->reject(fn (CreditNote $other) => $other->is($note))->values();
        $before = self::allocateCreditLedger($invoice, $notes);
        $after = self::allocateCreditLedger($invoice, $notes->concat([$note]));
        $key = self::creditNoteLedgerKey($note);
        $credits = array_filter($after['noteItemCredits'][$key] ?? []);

        if (array_sum($credits) !== (int) $note->amount) {
            return [];
        }

        $refunds = array_filter($after['noteInstallmentRefunds'][$key] ?? []);
        $own = $invoice->items->mapWithKeys(fn (InvoiceItem $item) => [$item->id => $item->payment_installment_id]);
        $free = $invoice->installments->firstWhere('payment_plan_id', null)?->id;
        $rows = [];

        foreach ($credits as $itemId => $amount) {
            $home = $own[$itemId] ?? $free;
            $tax = null;

            if ($before['remainingItemTax'] !== null && $after['remainingItemTax'] !== null) {
                $tax = [];

                foreach ($before['remainingItemTax'][$itemId] ?? [] as $rate => $was) {
                    $now = $after['remainingItemTax'][$itemId][$rate] ?? ['net' => 0, 'vat' => 0];
                    $line = ['rate' => $rate, 'net' => $was['net'] - $now['net'], 'vat' => $was['vat'] - $now['vat']];

                    if ($line['net'] !== 0 || $line['vat'] !== 0) {
                        $tax[] = $line;
                    }
                }
            }

            $left = $amount;
            // The position's own rate pays back first.
            $payers = isset($refunds[$home]) ? [$home => $refunds[$home]] + $refunds : $refunds;

            foreach ($payers as $payer => $open) {
                $slice = min($left, $refunds[$payer] ?? 0);

                if ($slice > 0) {
                    $rows[] = ['invoice_item_id' => $itemId, 'payment_installment_id' => $payer, 'amount' => $slice, 'refund_amount' => $slice, 'tax_lines' => $tax];
                    $tax = $tax === null ? null : [];
                    $refunds[$payer] -= $slice;
                    $left -= $slice;
                }
            }

            if ($left > 0) {
                $index = array_key_last(array_filter($rows, fn (array $row) => $row['invoice_item_id'] === $itemId && $row['payment_installment_id'] === $home));

                if ($index === null) {
                    $rows[] = ['invoice_item_id' => $itemId, 'payment_installment_id' => $home, 'amount' => $left, 'refund_amount' => 0, 'tax_lines' => $tax];
                } else {
                    $rows[$index]['amount'] += $left;
                }
            }
        }

        return $rows;
    }

    /**
     * Allocates a note's proven tax lines across eligible items (and optional
     * per-installment gross caps for unallocated notes), deducting exact
     * {net, vat} per item so remainingItemTax stays cent-exact across every
     * issuance order and VAT rate combination.
     *
     * @param  array<int, int>|null  $instCreditCaps
     * @param  list<int>  $allowedItemIds
     * @param  array<int, list<int>>  $installmentItems
     * @param  array<int, array<int, array{net: int, vat: int}>>  $remainingTax
     * @return array<int, int>|null
     */
    private static function allocateNoteByTaxLines(
        ?array $instCreditCaps,
        array $allowedItemIds,
        self $priorFigures,
        array $installmentItems,
        array &$remainingTax,
    ): ?array {
        $rateEntries = [];

        foreach ($priorFigures->rates as $line) {
            $r = (int) $line['rate'];
            $net = (int) $line['net'];
            $vat = (int) $line['vat'];

            if ($net === 0 && $vat === 0) {
                continue;
            }

            $rateEntries[$r] ??= ['net' => 0, 'vat' => 0];
            $rateEntries[$r]['net'] += $net;
            $rateEntries[$r]['vat'] += $vat;
        }

        if ($rateEntries === []) {
            return [];
        }

        $trialTax = $remainingTax;
        $instCapLeft = $instCreditCaps;
        $allowedSet = array_fill_keys($allowedItemIds, true);
        $allocatedByItem = [];

        uksort($rateEntries, function (int $a, int $b) use ($allowedItemIds, $allowedSet, $trialTax, $instCapLeft, $installmentItems): int {
            if ($instCapLeft !== null) {
                $instCount = static function (int $r) use ($instCapLeft, $installmentItems, $allowedSet, $trialTax): int {
                    $n = 0;

                    foreach ($instCapLeft as $instId => $cap) {
                        if ($cap <= 0) {
                            continue;
                        }

                        foreach ($installmentItems[$instId] ?? [] as $itemId) {
                            if (isset($allowedSet[$itemId]) && (($trialTax[$itemId][$r]['net'] ?? 0) + ($trialTax[$itemId][$r]['vat'] ?? 0)) > 0) {
                                $n++;
                                break;
                            }
                        }
                    }

                    return $n;
                };

                $cmp = $instCount($a) <=> $instCount($b);

                if ($cmp !== 0) {
                    return $cmp;
                }
            }

            $countA = count(array_filter($allowedItemIds, fn (int $id) => (($trialTax[$id][$a]['net'] ?? 0) + ($trialTax[$id][$a]['vat'] ?? 0)) > 0));
            $countB = count(array_filter($allowedItemIds, fn (int $id) => (($trialTax[$id][$b]['net'] ?? 0) + ($trialTax[$id][$b]['vat'] ?? 0)) > 0));

            return $countA <=> $countB;
        });

        $remainingRates = $rateEntries;

        foreach ($rateEntries as $rate => $target) {
            unset($remainingRates[$rate]);
            $rateGross = $target['net'] + $target['vat'];
            /** @var array<int, int> $itemGrossAtRate */
            $itemGrossAtRate = [];

            if ($instCapLeft !== null) {
                $instLower = [];
                $instUpper = [];
                $instSlack = [];

                foreach ($instCapLeft as $instId => $cap) {
                    if ($cap <= 0) {
                        continue;
                    }

                    $instRateGross = 0;

                    foreach ($installmentItems[$instId] ?? [] as $itemId) {
                        if (! isset($allowedSet[$itemId])) {
                            continue;
                        }

                        $instRateGross += ($trialTax[$itemId][$rate]['net'] ?? 0) + ($trialTax[$itemId][$rate]['vat'] ?? 0);
                    }

                    $otherCapacity = 0;

                    foreach ($remainingRates as $otherRate => $otherTarget) {
                        $otherRateGross = $otherTarget['net'] + $otherTarget['vat'];
                        $instOtherGross = 0;

                        foreach ($installmentItems[$instId] ?? [] as $itemId) {
                            if (! isset($allowedSet[$itemId])) {
                                continue;
                            }

                            $instOtherGross += ($trialTax[$itemId][$otherRate]['net'] ?? 0) + ($trialTax[$itemId][$otherRate]['vat'] ?? 0);
                        }

                        $otherCapacity += min($otherRateGross, $instOtherGross);
                    }

                    $upper = min($cap, $instRateGross);
                    $lower = max(0, $cap - $otherCapacity);

                    if ($upper < $lower) {
                        return null;
                    }

                    $instLower[$instId] = $lower;
                    $instUpper[$instId] = $upper;
                    $instSlack[$instId] = $upper - $lower;
                }

                $sumLower = array_sum($instLower);

                if ($rateGross < $sumLower || $rateGross > array_sum($instUpper)) {
                    return null;
                }

                $extraSlice = $rateGross - $sumLower;
                $slackAlloc = $extraSlice > 0 ? self::allocateInteger($extraSlice, $instSlack) : [];

                foreach ($instLower as $instId => $lower) {
                    $instSlice = $lower + ($slackAlloc[$instId] ?? 0);

                    if ($instSlice <= 0) {
                        continue;
                    }

                    $itemWeights = [];

                    foreach ($installmentItems[$instId] ?? [] as $itemId) {
                        if (! isset($allowedSet[$itemId])) {
                            continue;
                        }

                        $g = ($trialTax[$itemId][$rate]['net'] ?? 0) + ($trialTax[$itemId][$rate]['vat'] ?? 0);

                        if ($g > 0) {
                            $itemWeights[$itemId] = $g;
                        }
                    }

                    if (array_sum($itemWeights) < $instSlice) {
                        return null;
                    }

                    foreach (self::allocateInteger($instSlice, $itemWeights) as $itemId => $g) {
                        if ($g > 0) {
                            $itemGrossAtRate[$itemId] = ($itemGrossAtRate[$itemId] ?? 0) + $g;
                        }
                    }

                    $instCapLeft[$instId] = max(0, $instCapLeft[$instId] - $instSlice);
                }
            } else {
                $itemWeights = [];

                foreach ($allowedItemIds as $itemId) {
                    $g = ($trialTax[$itemId][$rate]['net'] ?? 0) + ($trialTax[$itemId][$rate]['vat'] ?? 0);

                    if ($g > 0) {
                        $itemWeights[$itemId] = $g;
                    }
                }

                if (array_sum($itemWeights) < $rateGross) {
                    return null;
                }

                $itemGrossAtRate = self::allocateInteger($rateGross, $itemWeights);
            }

            $lo = [];
            $hi = [];
            $takeNet = [];
            $exactNet = [];

            foreach ($itemGrossAtRate as $itemId => $g) {
                if ($g <= 0) {
                    continue;
                }

                $remNet = $trialTax[$itemId][$rate]['net'];
                $remVat = $trialTax[$itemId][$rate]['vat'];
                $lo[$itemId] = max(0, $g - $remVat);
                $hi[$itemId] = min($g, $remNet);

                if ($hi[$itemId] < $lo[$itemId]) {
                    return null;
                }

                $ideal = (new TaxCalculator)->splitGross($g, $rate)['net'];
                $takeNet[$itemId] = max($lo[$itemId], min($hi[$itemId], $ideal));
                $exactNet[$itemId] = ($g * 10000) / (10000 + $rate);
            }

            if ($target['net'] < array_sum($lo) || $target['net'] > array_sum($hi)) {
                return null;
            }

            $diff = $target['net'] - array_sum($takeNet);

            if ($diff !== 0) {
                $stepLimit = count($takeNet) * 2;

                if (abs($diff) <= $stepLimit) {
                    while ($diff > 0) {
                        $bestId = null;
                        $bestErr = INF;

                        foreach ($takeNet as $itemId => $netVal) {
                            if ($netVal >= $hi[$itemId]) {
                                continue;
                            }

                            $err = $netVal - $exactNet[$itemId];

                            if ($bestId === null || $err < $bestErr) {
                                $bestId = $itemId;
                                $bestErr = $err;
                            }
                        }

                        if ($bestId === null) {
                            return null;
                        }

                        $takeNet[$bestId]++;
                        $diff--;
                    }

                    while ($diff < 0) {
                        $bestId = null;
                        $bestErr = -INF;

                        foreach ($takeNet as $itemId => $netVal) {
                            if ($netVal <= $lo[$itemId]) {
                                continue;
                            }

                            $err = $netVal - $exactNet[$itemId];

                            if ($bestId === null || $err > $bestErr) {
                                $bestId = $itemId;
                                $bestErr = $err;
                            }
                        }

                        if ($bestId === null) {
                            return null;
                        }

                        $takeNet[$bestId]--;
                        $diff++;
                    }
                } elseif ($diff > 0) {
                    $room = [];

                    foreach ($takeNet as $itemId => $netVal) {
                        if ($hi[$itemId] > $netVal) {
                            $room[$itemId] = $hi[$itemId] - $netVal;
                        }
                    }

                    foreach (self::allocateInteger($diff, $room) as $itemId => $add) {
                        $takeNet[$itemId] += $add;
                    }
                } else {
                    $room = [];

                    foreach ($takeNet as $itemId => $netVal) {
                        if ($netVal > $lo[$itemId]) {
                            $room[$itemId] = $netVal - $lo[$itemId];
                        }
                    }

                    foreach (self::allocateInteger(-$diff, $room) as $itemId => $sub) {
                        $takeNet[$itemId] -= $sub;
                    }
                }
            }

            foreach ($itemGrossAtRate as $itemId => $g) {
                if ($g <= 0) {
                    continue;
                }

                $netVal = $takeNet[$itemId];
                $vatVal = $g - $netVal;
                $trialTax[$itemId][$rate]['net'] -= $netVal;
                $trialTax[$itemId][$rate]['vat'] -= $vatVal;
                $allocatedByItem[$itemId] = ($allocatedByItem[$itemId] ?? 0) + $g;
            }
        }

        $remainingTax = $trialTax;

        return $allocatedByItem;
    }

    /**
     * Remaining uncredited gross (cents) per invoice item ID after sequentially
     * deducting all existing credit notes (chronologically), pending refund
     * attempts, and simulated earlier plan items by their running balances.
     *
     * @param  Collection<int, CreditNote>  $existingCreditNotes
     * @param  Collection<int, CreditNoteRefundAttempt>|null  $pendingAttempts
     * @param  list<int>  $additionalPlannedItemIds
     * @param  list<int>  $reclaimForItemIds
     * @return array<int, int>
     */
    public static function remainingItemBalances(
        Invoice $invoice,
        Collection $existingCreditNotes,
        ?Collection $pendingAttempts = null,
        array $additionalPlannedItemIds = [],
        array $reclaimForItemIds = [],
    ): array {
        return self::allocateCreditLedger(
            $invoice,
            $existingCreditNotes,
            $pendingAttempts,
            $additionalPlannedItemIds,
            $reclaimForItemIds,
        )['remainingItems'];
    }

    /**
     * Remaining exact {net, vat} figures for $itemIds from allocateCreditLedger().
     *
     * @param  Collection<int, CreditNote>  $earlier
     * @param  list<int>  $itemIds
     */
    public static function remainingFiguresForItems(
        Invoice $invoice,
        Collection $earlier,
        array $itemIds,
    ): ?self {
        $ids = array_values(array_unique(array_map('intval', $itemIds)));

        if ($ids === []) {
            return null;
        }

        $invoice->loadMissing(['items.installment', 'installments.plan.case', 'creditNotes']);
        $full = self::forCredit($invoice);
        $itemBuckets = self::allocateCreditLedger($invoice, $earlier)['remainingItemTax'];

        if ($itemBuckets === null) {
            return null;
        }

        return self::figuresFromItemTaxBuckets($itemBuckets, $ids, $full);
    }

    /**
     * Single server source of truth for the maximum credit and cash refund delta
     * (cents) that SettlePaymentPlan / IssueCreditNote allow for $installment,
     * derived directly from allocateCreditLedger().
     *
     * On single-VAT invoices, earlier unallocated credit notes may be reclaimed
     * onto other live items of the same rate; on mixed-VAT invoices, reclaiming
     * across rates would invalidate remainingItemTax so each rate stays bounded
     * by its own remaining paid cash and gross from the ledger.
     *
     * @param  Collection<int, CreditNote>|null  $existingCreditNotes
     * @param  Collection<int, CreditNoteRefundAttempt>|null  $pendingAttempts
     * @param  list<int>  $additionalPlannedItemIds
     * @return array{maxRefundDelta: int, maxCreditDelta: int, unpaid: int}
     */
    public static function installmentSettlementCap(
        Invoice $invoice,
        PaymentInstallment $installment,
        ?Collection $existingCreditNotes = null,
        ?Collection $pendingAttempts = null,
        array $additionalPlannedItemIds = [],
    ): array {
        $invoice->loadMissing(['creditNotes', 'items.installment', 'installments.plan.case']);
        $notes = $existingCreditNotes ?? $invoice->creditNotes;
        $pending = $pendingAttempts ?? collect();

        $full = self::forCredit($invoice);
        $rateItem = $invoice->items->firstWhere('payment_installment_id', $installment->id);
        $rateItemIds = $rateItem !== null ? [(int) $rateItem->id] : null;
        $allowReclaim = count($full->rates) <= 1 && $rateItemIds !== null;

        $ledger = self::allocateCreditLedger(
            $invoice,
            $notes,
            $pending,
            $additionalPlannedItemIds,
            $allowReclaim ? $rateItemIds : [],
        );

        $alreadyCredited = (int) $notes->sum('amount');
        $alreadyRefunded = (int) $notes->sum(fn (CreditNote $note) => $note->effectiveRefundAmount());
        $reservedCredit = (int) $pending->sum('amount');
        $reservedRefund = (int) $pending->sum(fn (CreditNoteRefundAttempt $attempt) => $attempt->effectiveRefundAmount());

        $grossRemaining = max(0, $invoice->amount() - $alreadyCredited - $reservedCredit);
        $cashRemaining = max(0, $invoice->paidAmount() - $alreadyRefunded - $reservedRefund);

        $borrowable = $rateItemIds !== null && count($full->rates) <= 1
            ? self::borrowable($ledger['remainingItems'], $ledger['looseItemCredits'], $rateItemIds)
            : 0;
        $remainingGrossOnRate = $rateItemIds !== null
            ? array_sum(array_map(fn (int $id) => $ledger['remainingItems'][$id] ?? 0, $rateItemIds))
            : ($ledger['remainingInstallmentGross'][(int) $installment->id] ?? 0);
        $remainingGrossOnRate += $borrowable;
        $remainingPaidOnRate = ($ledger['remainingInstallmentPaid'][(int) $installment->id] ?? 0) + $borrowable;

        $unpaid = $installment->remaining();
        $maxCreditDelta = min($grossRemaining, max(0, $remainingGrossOnRate));
        $maxRefundDelta = min($remainingPaidOnRate, $cashRemaining, max(0, $maxCreditDelta - $unpaid));

        return [
            'maxRefundDelta' => max(0, $maxRefundDelta),
            'maxCreditDelta' => max(0, $maxCreditDelta),
            'unpaid' => $unpaid,
        ];
    }

    /**
     * Cash refunded (cents) on $invoice attributable to $groupRows, derived
     * directly from allocateCreditLedger() so full refunds always reduce every
     * installment to 0 and multi-item / [r1, r2] allocations stay cent-exact.
     *
     * @param  Collection<int, PaymentInstallment>  $groupRows
     */
    public static function refundedForInstallmentGroup(Invoice $invoice, Collection $groupRows): int
    {
        $invoice->loadMissing(['creditNotes', 'items', 'installments.plan']);

        if ($invoice->creditNotes->isEmpty()) {
            return 0;
        }

        $groupPaid = (int) $groupRows->sum(fn (PaymentInstallment $row) => $row->effectivePaidAmount());

        if ($groupPaid <= 0) {
            return 0;
        }

        $remainingPaid = self::allocateCreditLedger($invoice)['remainingInstallmentPaid'];
        $groupRemaining = (int) $groupRows->sum(fn (PaymentInstallment $row) => $remainingPaid[(int) $row->id] ?? 0);

        return min($groupPaid, $invoice->refundedAmount(), max(0, $groupPaid - $groupRemaining));
    }

    /**
     * Portion of $note->amount attributable to live (non-cancelled) payment-plan
     * installments on $invoice, derived from allocateCreditLedger().
     */
    public static function creditAmountForLivePlanInstallments(Invoice $invoice, CreditNote $note): int
    {
        $invoice->loadMissing(['installments.plan', 'items', 'creditNotes']);
        $livePlanIds = $invoice->installments
            ->filter(fn (PaymentInstallment $row) => $row->payment_plan_id !== null && ! $row->isCancelled())
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($livePlanIds === []) {
            return 0;
        }

        $notes = $invoice->creditNotes;

        if (! $notes->contains(fn (CreditNote $existing) => $existing->is($note))) {
            $notes = $notes->concat([$note]);
        }

        $allocations = self::allocateCreditLedger($invoice, $notes)['noteInstallmentCredits'][self::creditNoteLedgerKey($note)] ?? [];
        $sum = 0;

        foreach ($livePlanIds as $id) {
            $sum += $allocations[$id] ?? 0;
        }

        return $sum;
    }

    /**
     * Portion of $note->amount attributable to live revenue installments on
     * $invoice (live plan rates when $includePlan is true, plus live free
     * positions), derived from allocateCreditLedger().
     */
    public static function creditAmountForLiveInstallments(Invoice $invoice, CreditNote $note, bool $includePlan = true): int
    {
        $invoice->loadMissing(['installments.plan', 'items', 'creditNotes']);
        $liveIds = $invoice->installments
            ->filter(fn (PaymentInstallment $row) => ! $row->isCancelled() && ($includePlan || $row->payment_plan_id === null))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($liveIds === []) {
            return 0;
        }

        $notes = $invoice->creditNotes;

        if (! $notes->contains(fn (CreditNote $existing) => $existing->is($note))) {
            $notes = $notes->concat([$note]);
        }

        $allocations = self::allocateCreditLedger($invoice, $notes)['noteInstallmentCredits'][self::creditNoteLedgerKey($note)] ?? [];
        $sum = 0;

        foreach ($liveIds as $id) {
            $sum += $allocations[$id] ?? 0;
        }

        return $sum;
    }

    private static function settlementTargetInstallment(Invoice $invoice, CreditNote $note): ?PaymentInstallment
    {
        if ($note->settlement_key === null) {
            return null;
        }

        foreach ($invoice->installments as $row) {
            if ($row->payment_plan_id === null) {
                continue;
            }

            $planPublicId = $row->relationLoaded('plan')
                ? $row->plan?->public_id
                : PaymentPlan::query()->whereKey($row->payment_plan_id)->value('public_id');

            if ($planPublicId === null) {
                continue;
            }

            $prefix = "settle:{$planPublicId}:{$row->public_id}";

            if ($note->settlement_key === $prefix || str_starts_with($note->settlement_key, $prefix.':part:')) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Every earlier invoice on the same quote's rates that still stands, with
     * what of it a Schlussrechnung deducts.
     *
     * @return Collection<int, array{invoice: Invoice, figures: self}>
     */
    public static function deposits(Invoice $invoice): Collection
    {
        // An unsaved preview comes after every invoice that exists.
        return self::standing($invoice->installments->first(), $invoice->exists ? $invoice->id : null);
    }

    /** @return Collection<int, array{invoice: Invoice, figures: self}> */
    private static function standing(?PaymentInstallment $rate, ?int $beforeId): Collection
    {
        $group = $rate?->quoteGroupKey();

        return Invoice::query()
            ->when($beforeId !== null, fn ($query) => $query->where('id', '<', $beforeId))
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
     * The Schlussrechnung that took this § 19 invoice off as payment, or the
     * invoice itself where it is such a Schlussrechnung.
     */
    public static function offsetDocument(Invoice $invoice): ?Invoice
    {
        if ($invoice->offset_amount > 0) {
            return $invoice;
        }

        $rate = $invoice->installments->first(fn (PaymentInstallment $row) => $row->payment_plan_id !== null);

        if ($rate === null || $invoice->vat_mode !== 'small_business') {
            return null;
        }

        return Invoice::query()
            ->whereNull('cancelled_at')
            ->where('offset_amount', '>', 0)
            ->where('id', '>', $invoice->id)
            ->whereHas('installments', fn ($query) => $query->where('payment_plan_id', $rate->payment_plan_id))
            ->with('installments')
            ->get()
            ->first(fn (Invoice $final) => $final->installments->contains(
                fn (PaymentInstallment $row) => $row->quoteGroupKey() === $rate->quoteGroupKey()
            ));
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
        $quoteLines = match (true) {
            $remaining !== null => $remaining['vatLines'],
            self::taxedAfterSwitch($quote, $invoice) !== null => QuoteLines::repriced($quote, $invoice),
            default => $quote->categoryLines(),
        };

        if (array_sum(self::target($quoteLines)) <= 0) {
            return null;
        }

        $gross = $invoice->amount();
        $booked = self::booked(self::deposits($invoice));
        $target = self::target($quoteLines);

        foreach ($booked as $line) {
            $target[$line->category->value] ??= 0;
        }

        $context = self::context($quote, $quoteLines, $invoice);

        $final = (new TaxCalculator)->final($gross, $target, $booked, $context);
        $rates = self::byRate($final->lines) ?: [(new TaxCalculator)->splitGross(0, (int) $quote->vat_rate)];
        $rate = count($rates) === 1 ? $rates[0]['rate'] : (int) ($invoice->vat_rate ?? $quote->vat_rate);

        return new self(
            $gross,
            array_sum(array_column($rates, 'net')),
            array_sum(array_column($rates, 'vat')),
            $rate,
            $final->offset > 0 || $invoice->vat_mode === 'standard' ? null : $quote->vat_note,
            $rates,
            offset: $final->offset,
        );
    }

    /**
     * @param  list<array{category: string, rate: int, net: int, vat: int}>  $quoteLines
     * @return array<string, int> category => gross
     */
    private static function target(array $quoteLines): array
    {
        $target = [];

        foreach ($quoteLines as $line) {
            $target[$line['category']] = ($target[$line['category']] ?? 0) + $line['net'] + $line['vat'];
        }

        return $target;
    }

    /**
     * R6.
     *
     * @param  Collection<int, array{invoice: Invoice, figures: self}>  $deposits
     * @return list<TaxLine>
     */
    private static function booked(Collection $deposits): array
    {
        return $deposits->flatMap(function (array $deposit) {
            $stored = $deposit['invoice']->items->flatMap(fn (InvoiceItem $item) => $item->tax_lines ?? [])->pluck('category', 'rate');

            return array_map(
                fn (array $line) => new TaxLine(
                    // An invoice from before its positions kept a category has its rate alone.
                    $deposit['figures']->smallBusiness ? TaxCategory::Standard : TaxCategory::tryFrom($stored[$line['rate']] ?? '') ?? TaxCategory::ofRate($line['rate']),
                    $line['rate'],
                    $line['net'],
                    $line['vat'],
                ),
                $deposit['figures']->rates,
            );
        })->all();
    }

    /**
     * What the rates on a position stand for, as its quote and line name them.
     *
     * @return array<int, TaxCategory> rate => category
     */
    public static function positionCategories(Invoice $invoice, InvoiceItem $item): array
    {
        if ($item->payment_installment_id === null) {
            $line = $item->quoteItem;

            return $line !== null && $line->vat_rate === $item->vat_rate && $item->vat_rate !== null
                ? [$item->vat_rate => $line->taxCategory()]
                : [];
        }

        $quote = $item->installment?->assignedQuote();

        if ($quote?->vat_mode === null) {
            return [];
        }

        $lines = $quote->vat_mode === 'small_business' ? QuoteLines::repriced($quote, $invoice) : $quote->categoryLines();
        $context = self::context($quote, $lines, $invoice);
        $categories = [];

        foreach ($lines as $line) {
            $categories[$line['rate']] = TaxCategory::from($line['category']);
        }

        return array_replace($categories, [$context->standard => TaxCategory::Standard, $context->reduced => TaxCategory::Reduced]);
    }

    /**
     * A rate recorded for the date of the service wins over the quote's.
     *
     * @param  list<array{category: string, rate: int, net: int, vat: int}>  $quoteLines
     */
    private static function context(Quote $quote, array $quoteLines, ?Invoice $invoice): TaxContext
    {
        $date = $invoice?->service_on ?? $invoice?->issued_at ?? now();
        $rates = [];

        foreach ($quoteLines as $line) {
            $rates[$line['category']] = $line['rate'];
        }

        return new TaxContext(
            true,
            TaxRates::scheduled(TaxCategory::Standard, $date) ?? $rates[TaxCategory::Standard->value] ?? (int) $quote->vat_rate,
            TaxRates::scheduled(TaxCategory::Reduced, $date) ?? $rates[TaxCategory::Reduced->value] ?? TaxRates::at(TaxCategory::Reduced, $date),
        );
    }

    /**
     * @param  list<TaxLine>  $lines
     * @return list<array{rate: int, net: int, vat: int}>
     */
    private static function byRate(array $lines): array
    {
        return collect($lines)
            ->groupBy('rate')
            ->map(fn (Collection $group, int $rate) => ['rate' => $rate, 'net' => $group->sum('net'), 'vat' => $group->sum('vat')])
            ->sortByDesc(fn (array $line) => $line['net'] + $line['vat'])
            ->values()
            ->all();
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
            default => TaxContext::for(now())->rate(TaxCategory::Standard),
        };
        $vatNote = $smallBusiness ? ($frozen ? $invoice->vat_note : $settings->vat_note) : null;
        // An imported line is net, whatever the studio types today.
        $included = ! $standardVat && (bool) ($invoice?->prices_include_vat ?? StudioSettings::current()->prices_include_vat);

        [$picked, $free] = $items->partition(fn (InvoiceItem $item) => $item->payment_installment_id !== null);

        $lines = [];

        if ($free->isNotEmpty()) {
            $quoteItems = $free->map(fn (InvoiceItem $item) => $item->asQuoteItem());
            $net = Quote::computeTotals($quoteItems, $discountType, $discountValue)['net'];
            if ($net !== 0 || $picked->isEmpty()) {
                $lines = $smallBusiness
                    ? [['rate' => 0, 'net' => $net, 'vat' => 0]]
                    : Quote::rateLines($quoteItems, $defaultRate, $net, 0, $included);
            }
        }

        foreach ($picked as $item) {
            foreach (self::forInstallment($item->installment, $item->vat_rate, $smallBusiness, $defaultRate, $free->isEmpty() ? $invoice : null, $invoice)->rates as $line) {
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

    public static function forInstallment(?PaymentInstallment $installment, ?int $itemVatRate, bool $smallBusiness, int $defaultRate, ?Invoice $invoice = null, ?Invoice $before = null): self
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

            return self::forGross($gross, $quote, $invoice === null || self::isSincePaymentsPerQuote($invoice), $invoiceForQuote, $installment, $before ?? $invoice);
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
        $offset = (int) $invoice->offset_amount;
        $smallBusiness = $invoice->vat_mode === 'small_business'
            && ! collect($lines)->contains(fn (array $line) => $line['rate'] > 0);
        $vatNote = $smallBusiness ? $invoice->vat_note : null;
        $rate = count($lines) === 1
            ? (int) $lines[0]['rate']
            : ($smallBusiness ? 0 : (int) ($invoice->vat_rate ?? $lines[0]['rate']));

        return new self($net + $vat - $offset, $net, $vat, $rate, $vatNote, $lines, $smallBusiness, $offset);
    }

    /**
     * A part of an invoice — a Gutschrift, a deducted Anzahlung — at that invoice's rate.
     *
     * For every 0 <= $gross <= $this->gross, per-rate net and VAT never exceed
     * the parent bucket's remaining net and VAT, and $gross === $this->gross
     * returns $this exact.
     */
    public function share(int $gross): self
    {
        if ($gross === $this->gross) {
            return $this;
        }

        if ($gross <= 0) {
            $zeroRate = $this->smallBusiness ? 0 : $this->rate;

            return new self(0, 0, 0, $zeroRate, $this->vatNote, [['rate' => $zeroRate, 'net' => 0, 'vat' => 0]], $this->smallBusiness);
        }

        if ($gross > $this->gross) {
            if (count($this->rates) < 2) {
                return self::fromGross($gross, $this->rate, $this->vatNote, $this->smallBusiness);
            }

            $rates = [];
            foreach ((new TaxCalculator)->grossShares($this->rates, $gross) as $rate => $part) {
                $line = self::fromGross($part, (int) $rate);
                $rates[] = ['rate' => (int) $rate, 'net' => $line->net, 'vat' => $line->vat];
            }
            $net = array_sum(array_column($rates, 'net'));

            return new self($gross, $net, $gross - $net, $this->rate, $this->vatNote, $rates, $this->smallBusiness);
        }

        $capByRate = [];
        $weights = [];

        foreach ($this->rates as $line) {
            $r = (int) $line['rate'];
            $capByRate[$r] ??= ['net' => 0, 'vat' => 0];
            $capByRate[$r]['net'] += (int) $line['net'];
            $capByRate[$r]['vat'] += (int) $line['vat'];
            $weights[$r] = $capByRate[$r]['net'] + $capByRate[$r]['vat'];
        }

        arsort($weights);
        $parts = self::allocateInteger($gross, $weights);
        $rates = [];

        foreach ($parts as $rate => $part) {
            if ($part === 0) {
                continue;
            }

            $capNet = $capByRate[$rate]['net'];
            $capVat = $capByRate[$rate]['vat'];
            $idealNet = (new TaxCalculator)->splitGross($part, (int) $rate)['net'];
            $net = max(max(0, $part - $capVat), min(min($part, $capNet), $idealNet));
            $vat = $part - $net;
            $rates[] = ['rate' => (int) $rate, 'net' => $net, 'vat' => $vat];
        }

        $net = array_sum(array_column($rates, 'net'));
        $primaryRate = count($rates) === 1 ? $rates[0]['rate'] : ($this->smallBusiness ? 0 : $rates[0]['rate']);

        return new self($gross, $net, $gross - $net, $primaryRate, $this->vatNote, $rates, $this->smallBusiness);
    }

    private static function addFigures(self $a, self $b): self
    {
        $byRate = [];

        foreach ([$a->rates, $b->rates] as $list) {
            foreach ($list as $line) {
                $r = (int) $line['rate'];
                $byRate[$r] ??= ['rate' => $r, 'net' => 0, 'vat' => 0];
                $byRate[$r]['net'] += (int) $line['net'];
                $byRate[$r]['vat'] += (int) $line['vat'];
            }
        }

        $rates = array_values(array_filter($byRate, fn (array $line) => $line['net'] !== 0 || $line['vat'] !== 0));

        if ($rates === []) {
            $zeroRate = $a->smallBusiness ? 0 : $a->rate;

            return new self(0, 0, 0, $zeroRate, $a->vatNote, [['rate' => $zeroRate, 'net' => 0, 'vat' => 0]], $a->smallBusiness);
        }

        $net = array_sum(array_column($rates, 'net'));
        $vat = array_sum(array_column($rates, 'vat'));
        $primaryRate = count($rates) === 1 ? $rates[0]['rate'] : ($a->smallBusiness ? 0 : $rates[0]['rate']);

        return new self($net + $vat, $net, $vat, $primaryRate, $a->vatNote, $rates, $a->smallBusiness && $b->smallBusiness);
    }

    private static function subtractFigures(self $from, self $used): self
    {
        $usedByRate = [];

        foreach ($used->rates as $line) {
            $r = (int) $line['rate'];
            $usedByRate[$r] ??= ['net' => 0, 'vat' => 0];
            $usedByRate[$r]['net'] += (int) $line['net'];
            $usedByRate[$r]['vat'] += (int) $line['vat'];
        }

        $rates = [];

        foreach ($from->rates as $line) {
            $r = (int) $line['rate'];
            $net = (int) $line['net'] - ($usedByRate[$r]['net'] ?? 0);
            $vat = (int) $line['vat'] - ($usedByRate[$r]['vat'] ?? 0);

            if ($net !== 0 || $vat !== 0) {
                $rates[] = ['rate' => $r, 'net' => $net, 'vat' => $vat];
            }
        }

        if ($rates === []) {
            $zeroRate = $from->smallBusiness ? 0 : $from->rate;

            return new self(0, 0, 0, $zeroRate, $from->vatNote, [['rate' => $zeroRate, 'net' => 0, 'vat' => 0]], $from->smallBusiness);
        }

        $net = array_sum(array_column($rates, 'net'));
        $vat = array_sum(array_column($rates, 'vat'));
        $primaryRate = count($rates) === 1 ? $rates[0]['rate'] : ($from->smallBusiness ? 0 : $rates[0]['rate']);

        return new self($net + $vat, $net, $vat, $primaryRate, $from->vatNote, $rates, $from->smallBusiness);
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

        if ($items->every(fn (InvoiceItem $item) => $item->tax_lines !== null)) {
            return $items->mapWithKeys(function (InvoiceItem $item) {
                $rates = array_map(fn (array $line) => Arr::only($line, ['rate', 'net', 'vat']), $item->tax_lines);
                $net = array_sum(array_column($rates, 'net'));
                $vat = array_sum(array_column($rates, 'vat'));

                return [$item->id => ['gross' => $net + $vat, 'net' => $net, 'vat' => $vat, 'rates' => $rates]];
            })->all();
        }

        if ($items->count() === 1) {
            $only = $items->first();

            if ($only->payment_installment_id !== null && $full->gross <= 0 && (int) $only->installment?->amount > 0) {
                $standardVat = $invoice->isImported();
                $frozen = ! $standardVat && $invoice->exists && $invoice->vat_mode !== null;
                $settings = $frozen ? null : StudioSettings::current();
                $smallBusiness = ! $standardVat && ($frozen ? $invoice->vat_mode : $settings->vat_mode) === 'small_business';
                $defaultRate = $smallBusiness ? 0 : ($frozen ? (int) $invoice->vat_rate : TaxContext::for(now())->rate(TaxCategory::Standard));
                $fig = self::forInstallment($only->installment, $only->vat_rate, $smallBusiness, $defaultRate, $invoice);

                return [
                    $only->id => [
                        'gross' => $fig->gross,
                        'net' => $fig->net,
                        'vat' => $fig->vat,
                        'rates' => $fig->rates,
                    ],
                ];
            }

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
            default => TaxContext::for(now())->rate(TaxCategory::Standard),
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

        [$explicitPicked, $sharedPicked] = $free->isNotEmpty()
            ? $picked->partition(fn (InvoiceItem $item) => $item->vat_rate !== null)
            : [collect(), $picked];

        $explicitFigures = null;

        foreach ($explicitPicked as $item) {
            $fig = self::forInstallment($item->installment, $item->vat_rate, $smallBusiness, $defaultRate, null);
            $breakdown[$item->id] = [
                'gross' => $fig->gross,
                'net' => $fig->net,
                'vat' => $fig->vat,
                'rates' => $fig->rates,
            ];

            foreach ($fig->rates as $line) {
                $r = (int) $line['rate'];
                $remainingByRate[$r] ??= ['net' => 0, 'vat' => 0];
                $remainingByRate[$r]['net'] -= (int) $line['net'];
                $remainingByRate[$r]['vat'] -= (int) $line['vat'];
            }

            $explicitFigures = $explicitFigures === null
                ? $fig
                : self::addFigures($explicitFigures, $fig);
        }

        $sharedGross = (int) $sharedPicked->sum(fn (InvoiceItem $item) => (int) ($item->installment?->amount ?? 0));
        $ratePortion = $sharedPicked->isNotEmpty()
            ? ($free->isEmpty() ? $full : self::forRatePortion($invoice))
            : null;

        if ($ratePortion !== null && $explicitFigures !== null) {
            $ratePortion = self::subtractFigures($ratePortion, $explicitFigures);
        }

        $canPartitionShared = $ratePortion !== null
            && $ratePortion->gross === $sharedGross
            && ! collect($ratePortion->rates)->contains(fn (array $line) => (int) $line['net'] < 0 || (int) $line['vat'] < 0);

        if ($canPartitionShared) {
            $remaining = $ratePortion;

            foreach ($sharedPicked as $item) {
                $itemGross = (int) ($item->installment?->amount ?? 0);
                $fig = $remaining->share($itemGross);
                $remaining = self::subtractFigures($remaining, $fig);
                $breakdown[$item->id] = [
                    'gross' => $fig->gross,
                    'net' => $fig->net,
                    'vat' => $fig->vat,
                    'rates' => $fig->rates,
                ];

                foreach ($fig->rates as $line) {
                    $r = (int) $line['rate'];
                    $remainingByRate[$r] ??= ['net' => 0, 'vat' => 0];
                    $remainingByRate[$r]['net'] -= (int) $line['net'];
                    $remainingByRate[$r]['vat'] -= (int) $line['vat'];
                }
            }
        } else {
            foreach ($sharedPicked as $item) {
                $fig = self::forInstallment($item->installment, $item->vat_rate, $smallBusiness, $defaultRate, $free->isEmpty() ? $invoice : null);
                $breakdown[$item->id] = [
                    'gross' => $fig->gross,
                    'net' => $fig->net,
                    'vat' => $fig->vat,
                    'rates' => $fig->rates,
                ];

                foreach ($fig->rates as $line) {
                    $r = (int) $line['rate'];
                    $remainingByRate[$r] ??= ['net' => 0, 'vat' => 0];
                    $remainingByRate[$r]['net'] -= (int) $line['net'];
                    $remainingByRate[$r]['vat'] -= (int) $line['vat'];
                }
            }
        }

        $pickedGross = (int) $picked->sum(fn (InvoiceItem $item) => (int) ($breakdown[$item->id]['gross'] ?? 0));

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
        $full = self::forCredit($invoice);
        $breakdown = self::creditBreakdown($invoice, $full);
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
     * Exact net and VAT breakdown for one CreditNote:
     * 1. Stored snapshot tax lines when frozen beside the rendered PDF.
     * 2. Selected positions (`credited_item_ids`) — exact figures, or pro-rata
     *    over those positions alone when a settlement refunded part of a rate.
     * 3. Complete open remainder of the invoice — exact invoice tax lines minus
     *    all earlier credit notes' stored/derived tax lines (never guessed).
     * 4. Fallback pro-rata share for single-rate or legacy partial credit notes.
     */
    public static function forCreditNote(CreditNote $creditNote): self
    {
        $invoice = $creditNote->invoice;
        $invoice->loadMissing(['items.installment', 'installments.plan.case', 'creditNotes']);
        $full = self::forCredit($invoice);
        $amount = (int) $creditNote->amount;

        if ($creditNote->tax_lines !== null) {
            $stored = self::fromStoredCreditNoteTaxLines($creditNote, $full);

            if ($stored !== null) {
                return $stored;
            }
        }

        if ($creditNote->exists && $creditNote->pdf_path !== null) {
            $snapshot = self::fromStoredCreditNoteSnapshot($creditNote, $full);

            if ($snapshot !== null) {
                return $snapshot;
            }
        }

        $earlier = $invoice->creditNotes
            ->filter(fn (CreditNote $other) => $creditNote->exists ? $other->id < $creditNote->id : true)
            ->values();
        $earlierTotal = (int) $earlier->sum('amount');

        $selectedIds = is_array($creditNote->credited_item_ids) && $creditNote->credited_item_ids !== []
            ? array_values(array_map('intval', $creditNote->credited_item_ids))
            : null;

        if ($selectedIds !== null) {
            $positionFigures = self::forItems($invoice, $selectedIds);

            if ($earlier->isNotEmpty()) {
                $itemBuckets = self::allocateCreditLedger($invoice, $earlier)['remainingItemTax'];

                if ($itemBuckets !== null) {
                    $selectedRemaining = self::figuresFromItemTaxBuckets($itemBuckets, $selectedIds, $full);

                    if ($selectedRemaining !== null && $amount <= $selectedRemaining->gross) {
                        return $selectedRemaining->share($amount);
                    }
                }
            }

            if ($amount === $positionFigures->gross) {
                return $positionFigures;
            }

            if ($earlier->isNotEmpty() && ($earlierTotal + $amount) === $full->gross) {
                $remainder = self::remainderFromEarlierCreditNotes($invoice, $full, $earlier, $amount);

                if ($remainder !== null) {
                    $allowedRates = array_column($positionFigures->rates, 'rate');
                    $remainderRates = array_column($remainder->rates, 'rate');

                    if (array_diff($remainderRates, $allowedRates) === []) {
                        return $remainder;
                    }
                }
            }

            return $positionFigures->share($amount);
        }

        if ($earlier->isNotEmpty()) {
            $invoiceRemaining = self::remainderFromEarlierCreditNotes(
                $invoice,
                $full,
                $earlier,
                $full->gross - $earlierTotal,
                strict: count($full->rates) > 1,
            );

            if ($invoiceRemaining !== null && $amount <= $invoiceRemaining->gross) {
                return $invoiceRemaining->share($amount);
            }
        }

        return $full->share($amount);
    }

    /**
     * Sums per-item remaining {net, vat} buckets from allocateCreditLedger()
     * over $itemIds into an InvoiceFigures value.
     *
     * @param  array<int, array<int, array{net: int, vat: int}>>  $itemBuckets
     * @param  list<int>  $itemIds
     */
    private static function figuresFromItemTaxBuckets(array $itemBuckets, array $itemIds, self $full): ?self
    {
        $byRate = [];

        foreach ($itemIds as $itemId) {
            foreach ($itemBuckets[$itemId] ?? [] as $rate => $bucket) {
                if ($bucket['net'] === 0 && $bucket['vat'] === 0) {
                    continue;
                }

                $byRate[$rate] ??= ['rate' => $rate, 'net' => 0, 'vat' => 0];
                $byRate[$rate]['net'] += $bucket['net'];
                $byRate[$rate]['vat'] += $bucket['vat'];
            }
        }

        $rates = collect($byRate)
            ->filter(fn (array $line) => $line['net'] !== 0 || $line['vat'] !== 0)
            ->sortByDesc('net')
            ->values()
            ->all();

        if ($rates === []) {
            return null;
        }

        $net = array_sum(array_column($rates, 'net'));
        $vat = array_sum(array_column($rates, 'vat'));

        return new self(
            $net + $vat,
            $net,
            $vat,
            count($rates) === 1 ? $rates[0]['rate'] : $full->rate,
            $full->smallBusiness ? $full->vatNote : null,
            $rates,
            $full->smallBusiness,
        );
    }

    /**
     * Exact remaining tax base of paid amounts across all live installments on
     * $invoice, derived directly from allocateCreditLedger() so unpaid plan
     * rates (status = Open) and unpaid portions of partially-paid free
     * installments are never included in a scalar cash refund's VAT split.
     *
     * @param  Collection<int, CreditNote>  $earlier
     */
    public static function paidBaseFromLedger(Invoice $invoice, Collection $earlier): ?self
    {
        if ($earlier->contains(fn (CreditNote $note) => $note->isImported())) {
            return null;
        }

        $invoice->loadMissing(['items.installment', 'installments.plan.case', 'creditNotes']);

        if ($invoice->items->isEmpty()) {
            return null;
        }

        $full = self::forCredit($invoice);
        $ledger = self::allocateCreditLedger($invoice, $earlier);
        $itemBuckets = $ledger['remainingItemTax'];

        if ($itemBuckets === null) {
            return null;
        }

        $installments = $invoice->installments->sortBy('id')->values();
        $liveInstallmentIds = $installments
            ->filter(fn (PaymentInstallment $row) => $row->status !== PaymentInstallmentStatus::Cancelled)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if ($liveInstallmentIds === []) {
            $liveInstallmentIds = $installments->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        }

        $freeInstallmentId = (int) ($installments->firstWhere('payment_plan_id', null)?->id
            ?? $installments->first()?->id
            ?? 0);
        $itemsByInst = [];

        foreach ($invoice->items->sortBy('id') as $item) {
            $instId = (int) ($item->payment_installment_id ?? $freeInstallmentId);
            $itemsByInst[$instId][] = (int) $item->id;
        }

        $paidBase = null;

        foreach ($liveInstallmentIds as $instId) {
            $remPaid = $ledger['remainingInstallmentPaid'][$instId] ?? 0;

            if ($remPaid <= 0) {
                continue;
            }

            $instItems = $itemsByInst[$instId] ?? [];

            if ($instItems === []) {
                continue;
            }

            $instFigures = self::figuresFromItemTaxBuckets($itemBuckets, $instItems, $full);

            if ($instFigures === null || $instFigures->gross <= 0) {
                continue;
            }

            $takePaid = min($remPaid, $instFigures->gross);
            $instPaidFigures = $takePaid === $instFigures->gross
                ? $instFigures
                : $instFigures->share($takePaid);

            $paidBase = $paidBase === null
                ? $instPaidFigures
                : self::addFigures($paidBase, $instPaidFigures);
        }

        return $paidBase;
    }

    /**
     * Strict tax-line remainder (original invoice minus all earlier credit
     * notes) with NO pro-rata fallback: returns null if any earlier note is an
     * imported paper note without tax lines or if any rate bucket turns negative.
     *
     * @param  Collection<int, CreditNote>  $earlier
     */
    public static function exactRemainderForCreditNote(Invoice $invoice, Collection $earlier, int $expectedGross): ?self
    {
        if ($earlier->contains(fn (CreditNote $note) => $note->isImported())) {
            return null;
        }

        $invoice->loadMissing(['items.installment', 'installments.plan.case', 'creditNotes']);
        $full = self::forCredit($invoice);

        return self::remainderFromEarlierCreditNotes($invoice, $full, $earlier, $expectedGross, strict: true);
    }

    /**
     * Strict tax-line remainder for a subset of invoice positions (e.g. a
     * settlement delta on a multi-rate installment) with NO pro-rata fallback.
     *
     * @param  list<int>  $itemIds
     * @param  Collection<int, CreditNote>  $earlier
     */
    public static function exactRemainderForItems(Invoice $invoice, array $itemIds, Collection $earlier, int $expectedGross): ?self
    {
        if ($earlier->contains(fn (CreditNote $note) => $note->isImported())) {
            return null;
        }

        $invoice->loadMissing(['items.installment', 'installments.plan.case', 'creditNotes']);
        $positionFigures = self::forItems($invoice, $itemIds);

        return self::remainderFromEarlierCreditNotes($invoice, $positionFigures, $earlier, $expectedGross, strict: true);
    }

    /**
     * Checks whether a mixed-VAT invoice's existing credit notes have provable,
     * consistent tax lines (invoice-wide and per position group) and whether an
     * optional proposed credit note fits within the remaining per-rate tax buckets.
     *
     * @param  Collection<int, CreditNote>  $existingCreditNotes
     */
    public static function taxBucketsAllowCredit(
        Invoice $invoice,
        Collection $existingCreditNotes,
        ?self $proposedFigures = null,
    ): bool {
        $invoice->loadMissing(['items.installment', 'installments.plan.case', 'creditNotes']);
        $full = self::forCredit($invoice);

        if (count($full->rates) <= 1) {
            return true;
        }

        if ($existingCreditNotes->isEmpty() && $proposedFigures === null) {
            return true;
        }

        if ($existingCreditNotes->isEmpty()) {
            $remaining = $full;
        } else {
            $openGross = $full->gross - (int) $existingCreditNotes->sum('amount');
            $remaining = self::exactRemainderForCreditNote($invoice, $existingCreditNotes, $openGross);

            if ($remaining === null) {
                return false;
            }
        }

        $bySelection = [];

        foreach ($existingCreditNotes as $note) {
            if (! is_array($note->credited_item_ids) || $note->credited_item_ids === []) {
                continue;
            }

            $ids = array_values(array_map('intval', $note->credited_item_ids));
            $key = implode(',', $ids);
            $bySelection[$key] ??= ['ids' => $ids, 'notes' => collect()];
            $bySelection[$key]['notes']->push($note);
        }

        foreach ($bySelection as $group) {
            $posFigures = self::forItems($invoice, $group['ids']);
            $posOpenGross = $posFigures->gross - (int) $group['notes']->sum('amount');

            if ($posOpenGross < 0
                || self::exactRemainderForItems($invoice, $group['ids'], $group['notes'], $posOpenGross) === null) {
                return false;
            }
        }

        if ($proposedFigures !== null) {
            $byRate = [];

            foreach ($remaining->rates as $line) {
                $r = (int) $line['rate'];
                $byRate[$r] ??= ['net' => 0, 'vat' => 0];
                $byRate[$r]['net'] += (int) $line['net'];
                $byRate[$r]['vat'] += (int) $line['vat'];
            }

            foreach ($proposedFigures->rates as $line) {
                $r = (int) $line['rate'];
                $byRate[$r] ??= ['net' => 0, 'vat' => 0];
                $byRate[$r]['net'] -= (int) $line['net'];
                $byRate[$r]['vat'] -= (int) $line['vat'];

                if ($byRate[$r]['net'] < 0 || $byRate[$r]['vat'] < 0) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  Collection<int, CreditNote>  $earlier
     */
    private static function remainderFromEarlierCreditNotes(Invoice $invoice, self $full, Collection $earlier, int $expectedGross, bool $strict = false): ?self
    {
        $byRate = [];

        foreach ($full->rates as $line) {
            $r = (int) $line['rate'];
            $byRate[$r] ??= ['rate' => $r, 'net' => 0, 'vat' => 0];
            $byRate[$r]['net'] += (int) $line['net'];
            $byRate[$r]['vat'] += (int) $line['vat'];
        }

        foreach ($earlier as $prior) {
            $prior->setRelation('invoice', $invoice);
            $priorFigures = $strict
                ? self::provenCreditNoteFigures($invoice, $full, $prior)
                : self::forCreditNote($prior);

            if ($priorFigures === null) {
                return null;
            }

            foreach ($priorFigures->rates as $line) {
                $r = (int) $line['rate'];
                $byRate[$r] ??= ['rate' => $r, 'net' => 0, 'vat' => 0];
                $byRate[$r]['net'] -= (int) $line['net'];
                $byRate[$r]['vat'] -= (int) $line['vat'];
            }
        }

        $rates = [];

        foreach ($byRate as $line) {
            if ($line['net'] === 0 && $line['vat'] === 0) {
                continue;
            }

            if ($line['net'] < 0 || $line['vat'] < 0) {
                return null;
            }

            $rates[] = $line;
        }

        if ($rates === []) {
            $rates = [['rate' => $full->smallBusiness ? 0 : $full->rate, 'net' => 0, 'vat' => 0]];
        }

        usort($rates, fn (array $a, array $b) => $b['net'] <=> $a['net']);
        $net = array_sum(array_column($rates, 'net'));
        $vat = array_sum(array_column($rates, 'vat'));

        if (($net + $vat) !== $expectedGross) {
            return null;
        }

        $isSmallBusiness = $full->smallBusiness && ! collect($rates)->contains(fn (array $line) => $line['rate'] > 0);
        $rate = count($rates) === 1 ? $rates[0]['rate'] : ($isSmallBusiness ? 0 : $rates[0]['rate']);

        return new self($net + $vat, $net, $vat, $rate, $isSmallBusiness ? $full->vatNote : null, $rates, $isSmallBusiness);
    }

    private static function fromStoredCreditNoteSnapshot(CreditNote $creditNote, self $full): ?self
    {
        $stored = MergeDataSnapshot::stored((string) $creditNote->pdf_path);
        $block = is_array($stored['creditNote'] ?? null) ? $stored['creditNote'] : null;

        if ($block === null) {
            return null;
        }

        $amount = (int) $creditNote->amount;
        $vatNoteText = trim((string) ($block['vatNote'] ?? ''));
        $smallBusiness = is_bool($block['smallBusiness'] ?? null)
            ? (bool) $block['smallBusiness']
            : $vatNoteText !== '';
        $vatLines = is_array($block['vatLines'] ?? null) ? $block['vatLines'] : [];
        $rates = [];

        foreach ($vatLines as $line) {
            if (! is_array($line)) {
                return null;
            }

            $rate = self::parseRateBasisPoints((string) ($line['rate'] ?? ''));
            $net = self::parseEuroCents((string) ($line['net'] ?? ''));
            $vat = self::parseEuroCents((string) ($line['vat'] ?? ''));

            if ($rate === null || $net === null || $vat === null) {
                return null;
            }

            $rates[] = ['rate' => $rate, 'net' => $net, 'vat' => $vat];
        }

        // Pre-v0.27.2 snapshots froze single-rate net/vatRate/vat/vatNote without vatLines or smallBusiness.
        // On mixed-VAT invoices a legacy snapshot without vatLines never proves the per-rate split (even when
        // combined VAT happens to sit within 1 cent of a single-rate calculation), so only single-rate invoices
        // may read this legacy shape.
        if ($rates === [] && count($full->rates) <= 1) {
            $legacyNet = self::parseEuroCents((string) ($block['net'] ?? ''));
            $legacyVat = self::parseEuroCents((string) ($block['vat'] ?? ''));
            $legacyRate = self::parseRateBasisPoints((string) ($block['vatRate'] ?? ''));

            if ($smallBusiness) {
                $netVal = $legacyNet ?? $amount;

                if ($netVal === $amount && ($legacyVat ?? 0) === 0) {
                    $rates = [['rate' => 0, 'net' => $amount, 'vat' => 0]];
                }
            } elseif ($legacyRate !== null && $legacyNet !== null && $legacyVat !== null && ($legacyNet + $legacyVat) === $amount) {
                $rateMatches = $legacyRate === 0
                    ? $legacyVat === 0
                    : (abs($legacyVat - (new TaxCalculator)->splitGross($amount, $legacyRate)['vat']) <= 1
                        || abs($legacyVat - DiscountCalculator::resolve($legacyNet, DiscountType::Percentage, $legacyRate)) <= 1);

                if ($rateMatches) {
                    $rates = [['rate' => $legacyRate, 'net' => $legacyNet, 'vat' => $legacyVat]];
                }
            }
        }

        if ($rates === []) {
            return null;
        }

        $net = array_sum(array_column($rates, 'net'));
        $vat = array_sum(array_column($rates, 'vat'));

        if (($net + $vat) !== $amount) {
            return null;
        }

        $rate = count($rates) === 1 ? $rates[0]['rate'] : ($smallBusiness ? 0 : $rates[0]['rate']);
        $vatNote = $smallBusiness ? ($vatNoteText !== '' ? $vatNoteText : $full->vatNote) : null;

        return new self($amount, $net, $vat, $rate, $vatNote, $rates, $smallBusiness);
    }

    private static function fromStoredCreditNoteTaxLines(CreditNote $creditNote, self $full): ?self
    {
        if (! is_array($creditNote->tax_lines) || $creditNote->tax_lines === []) {
            return null;
        }

        $amount = (int) $creditNote->amount;
        $rates = [];

        foreach ($creditNote->tax_lines as $line) {
            if (! is_array($line) || ! isset($line['rate'], $line['net'], $line['vat'])) {
                return null;
            }

            $rate = (int) $line['rate'];
            $net = (int) $line['net'];
            $vat = (int) $line['vat'];

            if ($rate < 0 || $net < 0 || $vat < 0) {
                return null;
            }

            $rates[] = ['rate' => $rate, 'net' => $net, 'vat' => $vat];
        }

        $net = array_sum(array_column($rates, 'net'));
        $vat = array_sum(array_column($rates, 'vat'));

        if (($net + $vat) !== $amount) {
            return null;
        }

        $smallBusiness = $full->smallBusiness && ! collect($rates)->contains(fn (array $line) => $line['rate'] > 0);
        $rate = count($rates) === 1 ? $rates[0]['rate'] : ($smallBusiness ? 0 : $rates[0]['rate']);

        return new self($amount, $net, $vat, $rate, $smallBusiness ? $full->vatNote : null, $rates, $smallBusiness);
    }

    /**
     * Returns tax figures for a prior credit note ONLY when they are provably
     * documented (persisted tax_lines, legacy stored snapshot, or exact
     * position/single-rate derivation). Never guesses via share() on mixed VAT.
     */
    private static function provenCreditNoteFigures(Invoice $invoice, self $full, CreditNote $prior): ?self
    {
        if ($prior->isImported()) {
            return null;
        }

        if ($prior->tax_lines !== null) {
            return self::fromStoredCreditNoteTaxLines($prior, $full);
        }

        if ($prior->pdf_path !== null) {
            return self::fromStoredCreditNoteSnapshot($prior, $full);
        }

        $selectedIds = is_array($prior->credited_item_ids) && $prior->credited_item_ids !== []
            ? array_values(array_map('intval', $prior->credited_item_ids))
            : null;

        if ($selectedIds !== null) {
            $positionFigures = self::forItems($invoice, $selectedIds);

            if ((int) $prior->amount === $positionFigures->gross) {
                return $positionFigures;
            }

            if (count($positionFigures->rates) === 1) {
                return $positionFigures->share((int) $prior->amount);
            }

            return null;
        }

        if (count($full->rates) <= 1) {
            return $full->share((int) $prior->amount);
        }

        return null;
    }

    private static function parseRateBasisPoints(string $label): ?int
    {
        if (preg_match('/(\d+(?:,\d+)?)\s*%/u', trim($label), $m) !== 1) {
            return null;
        }

        return (int) round((float) str_replace(',', '.', $m[1]) * 100);
    }

    private static function parseEuroCents(string $money): ?int
    {
        if (preg_match('/(\d[\d.]*),(\d{2})/u', trim($money), $m) !== 1) {
            return null;
        }

        return ((int) str_replace('.', '', $m[1])) * 100 + (int) $m[2];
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

    private static function forGross(int $gross, ?Quote $quote, bool $byLine, ?Invoice $invoice = null, ?PaymentInstallment $installment = null, ?Invoice $before = null): self
    {
        // A rate beside free positions has no invoice of its own here, yet a § 19 quote still follows the invoice after the switch.
        if ($quote?->vat_mode === 'small_business' && $before?->vat_mode === 'standard') {
            $invoice ??= $before;
        }

        $frozen = $invoice?->vat_mode !== null;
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
            default => TaxContext::for(now())->rate(TaxCategory::Standard),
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
            $quote->vat_mode === 'small_business' => QuoteLines::repriced($quote, $invoice),
            default => $quote->categoryLines(),
        };

        if ($byLine && $gross > 0 && array_sum(self::target($quoteLines)) > 0 && $installment?->payment_plan_id !== null) {
            $rates = self::byRate((new TaxCalculator)->installment(
                $gross,
                self::target($quoteLines),
                self::booked(self::standing($installment, $before?->exists ? $before->id : $installment->invoice_id)),
                self::context($quote, $quoteLines, $before),
            ));
            $net = array_sum(array_column($rates, 'net'));

            return new self($gross, $net, $gross - $net, count($rates) === 1 ? $rates[0]['rate'] : $rate, $note, $rates);
        }

        // A quote whose only line rate is not its own is taxed at the line's.
        if (count($quoteLines) === 1 && $byLine) {
            return self::fromGross($gross, $quoteLines[0]['rate'], $note, $smallBusiness);
        }

        return count($quoteLines) < 2 ? $figures : $figures->splitOver($quoteLines);
    }

    /** A § 19 quote carries no rates; billed after the switch, each position takes its category's. */
    public static function taxedAfterSwitch(Quote $quote, ?Invoice $invoice): ?TaxContext
    {
        return $quote->vat_mode === 'small_business' && $invoice?->vat_mode === 'standard'
            ? TaxContext::for($invoice->issued_at, $invoice->service_on)
            : null;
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
        $line = (new TaxCalculator)->splitGross($gross, $rate);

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

        foreach ((new TaxCalculator)->grossShares($quoteLines, $this->gross) as $rate => $share) {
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
            return implode(' / ', array_map(fn (array $line) => TaxRates::percent($line['rate']).' %', $this->rates));
        }

        return $this->ratePercentage();
    }
}

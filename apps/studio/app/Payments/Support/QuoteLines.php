<?php

namespace App\Payments\Support;

use App\Documents\Support\DocumentMergeData;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceItem;
use App\Payments\Models\PaymentInstallment;
use App\Quotes\Enums\DiscountType;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Quotes\Support\DiscountCalculator;
use App\Tax\Data\TaxContext;
use App\Tax\Data\TaxLine;
use App\Tax\Enums\TaxCategory;
use App\Tax\Support\TaxCalculator;
use App\Tax\Support\TaxRates;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What an invoice takes from an accepted quote: the lines still open, their
 * share of the quote's discounts, and what may not be billed again.
 */
final class QuoteLines
{
    /**
     * @param  list<?string>  $ids
     * @return Builder<QuoteItem>
     */
    public static function items(array $ids, ?string $caseId): Builder
    {
        return QuoteItem::query()
            ->whereIn('public_id', array_filter($ids))
            ->whereHas('quote', fn (Builder $quote) => self::accepted($quote, $caseId));
    }

    /**
     * @param  list<?string>  $ids
     * @return Builder<Quote>
     */
    public static function hourlyQuotes(array $ids, ?string $caseId): Builder
    {
        return self::accepted(Quote::query(), $caseId)->whereIn('public_id', array_filter($ids))->whereNotNull('hourly_rate');
    }

    private static function accepted(Builder $query, ?string $caseId): Builder
    {
        return $query
            ->whereNull('imported_at')
            ->where('status', QuoteStatus::Accepted)
            ->whereHas('case', fn (Builder $project) => $project->where('public_id', $caseId));
    }

    /**
     * The lines no standing invoice carries yet. ponytail: a few queries per
     * hourly quote, batch them when the create form gets slow.
     *
     * @param  EloquentCollection<int, Quote>  $quotes
     * @return Collection<int, Collection<int, array<string, mixed>>> keyed like $quotes
     */
    public static function unbilled(EloquentCollection $quotes): Collection
    {
        $billed = self::billedItems($quotes->pluck('items')->flatten()->pluck('id')->all(), 'public_id');

        return $quotes->toBase()->map(function (Quote $quote) use ($billed) {
            $timeBilled = $quote->hasSlider() && self::timeBilled($quote);

            return self::offered($quote)
                ->reject(fn (array $line) => $line['id'] === null ? $timeBilled : $billed->contains($line['id']))
                ->values();
        });
    }

    /**
     * Every charged line with the quote's discounts shared out as
     * Quote::asSeenByClient() does, so that parts billed separately still add
     * up to the quote's net.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private static function offered(Quote $quote): Collection
    {
        return self::offeredEntries($quote)
            ->map(fn (array $entry) => self::line($quote, $entry['item'], $entry['hours'], $entry['share']));
    }

    /**
     * @return Collection<int, array{item: ?QuoteItem, rate: int, share: int, hours: int}>
     */
    private static function offeredEntries(Quote $quote): Collection
    {
        $rate = (int) $quote->vat_rate;
        $charged = $quote->items->filter(fn (QuoteItem $item) => $item->isCharged())->values();
        $entries = $charged->map(fn (QuoteItem $item) => [
            'item' => $item,
            'rate' => $quote->rateOf($item),
            'base' => $item->discountedLineTotal(),
        ])->all();

        $hours = self::hours($quote);

        if ($hours > 0) {
            $position = $quote->items->take((int) $quote->time_sort_order)->filter(fn (QuoteItem $item) => $item->isCharged())->count();
            array_splice($entries, $position, 0, [['item' => null, 'rate' => $rate, 'base' => $quote->timeAmount()]]);
        }

        $nets = $quote->chargedByRate($quote->timeAmount());
        $shares = array_column($entries, 'base');

        foreach (collect($entries)->groupBy('rate', preserveKeys: true) as $key => $group) {
            $deductions = $group->where('base', '<', 0)->sum('base');
            $positive = $group->where('base', '>', 0)->map(fn (array $entry) => $entry['base'])->all();
            $shares = array_replace($shares, DiscountCalculator::spread($positive, ($nets[$key] ?? 0) - $deductions));
        }

        return collect($entries)->map(fn (array $entry, int $index) => [
            'item' => $entry['item'],
            'rate' => (int) $entry['rate'],
            'share' => (int) $shares[$index],
            'hours' => $hours,
        ]);
    }

    /** @return array<string, mixed> */
    private static function line(Quote $quote, ?QuoteItem $item, int $hours, int $share): array
    {
        $line = $item === null
            ? [
                'id' => null,
                'timeQuoteId' => $quote->public_id,
                'title' => $quote->time_title ?? "{$hours} Stunden",
                'description' => null,
                'quantity' => $hours,
                'unitPrice' => (int) $quote->hourly_rate,
                'discountType' => null,
                'discountValue' => null,
                'vatRate' => (int) $quote->vat_rate,
                'taxCategory' => 'standard',
            ]
            : [
                'id' => $item->public_id,
                'timeQuoteId' => null,
                'title' => $item->title,
                'description' => $item->description,
                'quantity' => (int) $item->quantity,
                'unitPrice' => (int) $item->unit_price,
                'discountType' => null,
                'discountValue' => null,
                'vatRate' => $item->vat_rate,
                'taxCategory' => $item->taxCategory()->value,
            ];

        $line['pricesIncludeVat'] = (bool) $quote->prices_include_vat;
        $discount = $line['quantity'] * $line['unitPrice'] - $share;

        if ($discount <= 0) {
            return $line;
        }

        if (! $quote->discount_hidden) {
            return [...$line, 'discountType' => 'amount', 'discountValue' => $discount];
        }

        // A hidden discount leaves no list price behind: the line carries its share as one price.
        $counted = $line['quantity'] > 1 && ($item !== null || $quote->time_title !== null);

        return [
            ...$line,
            'title' => $counted ? Str::limit("{$line['quantity']} × {$line['title']}", 255, '') : $line['title'],
            'quantity' => 1,
            'unitPrice' => $share,
        ];
    }

    private static function hours(Quote $quote): int
    {
        return $quote->hasSlider() ? (int) ($quote->hours ?? $quote->min_hours) : 0;
    }

    public static function timeBilled(Quote $quote): bool
    {
        return self::notice($quote) !== null || self::timeInvoiced($quote);
    }

    private static function timeInvoiced(Quote $quote): bool
    {
        return InvoiceItem::query()
            ->where('time_quote_id', $quote->id)
            ->whereHas('invoice', fn (Builder $invoice) => $invoice->whereNull('cancelled_at'))
            ->exists();
    }

    /** Live rates of the quote; one without a quote_id is the only accepted quote's. */
    public static function hasRates(Quote $quote): bool
    {
        $sole = Quote::query()->own()->where('case_id', $quote->case_id)->where('status', QuoteStatus::Accepted)->count() === 1;

        return PaymentInstallment::query()
            ->whereNull('cancelled_at')
            ->whereHas('plan', fn (Builder $plan) => $plan->where('case_id', $quote->case_id))
            ->where(fn (Builder $rate) => $rate->where('quote_id', $quote->id)
                ->when($sole, fn (Builder $rate) => $rate->orWhereNull('quote_id')))
            ->exists();
    }

    /** Nothing of the quote needs rates any more: it has its own, or free invoices carry all of it. */
    public static function settledQuote(Quote $quote): bool
    {
        return self::hasRates($quote)
            || ($quote->gross() > 0 ? self::openGross($quote) === 0 : self::fullyBilled($quote));
    }

    private static function fullyBilled(Quote $quote): bool
    {
        $charged = $quote->items->filter(fn (QuoteItem $item) => $item->isCharged())->pluck('id')->all();

        return self::billedItems($charged)->count() === count($charged)
            && (self::hours($quote) === 0 || self::timeInvoiced($quote));
    }

    public static function partlyBilled(Quote $quote): bool
    {
        return self::billedGross($quote) > 0;
    }

    /**
     * Standing free invoices that currently bill any positive gross of this quote
     * (net of credit notes). Cancelled, imported and fully credited invoices do not count.
     *
     * @return Collection<int, array{invoice: Invoice, billed: int}>
     */
    public static function freeInvoiceBilling(Quote $quote, ?int $beforeInvoiceId = null): Collection
    {
        $quote->loadMissing('items');
        $itemIds = $quote->items->pluck('id')->all();

        $invoices = Invoice::query()
            ->own()
            ->whereNull('cancelled_at')
            ->when($beforeInvoiceId !== null, fn (Builder $query) => $query->where('id', '<', $beforeInvoiceId))
            ->whereHas('items', fn (Builder $item) => $item
                ->when($itemIds !== [], fn (Builder $query) => $query->whereIn('quote_item_id', $itemIds))
                ->when($itemIds !== [], fn (Builder $query) => $query->orWhere('time_quote_id', $quote->id), fn (Builder $query) => $query->where('time_quote_id', $quote->id)))
            ->with(['items', 'installments', 'creditNotes'])
            ->orderBy('id')
            ->get();

        $smallBusiness = $quote->vat_mode === 'small_business';
        $result = collect();

        foreach ($invoices as $invoice) {
            $matching = $invoice->items->filter(fn (InvoiceItem $item) => ($item->quote_item_id !== null && in_array($item->quote_item_id, $itemIds, true))
                || $item->time_quote_id === $quote->id);

            if ($matching->isEmpty()) {
                continue;
            }

            $allMatch = $matching->count() === $invoice->items->count();
            $invoiceGross = $invoice->amount();

            if ($allMatch) {
                $share = $invoiceGross;
                $credit = $invoice->creditedAmount();
            } else {
                $freeItems = $invoice->items->whereNull('payment_installment_id');
                $discountType = $invoice->discount_type;
                $discountValue = $invoice->discount_value;

                if ($discountType === DiscountType::Amount && $discountValue !== null) {
                    $freeNet = (int) $freeItems->sum(fn (InvoiceItem $item) => $item->asQuoteItem()->discountedLineTotal());
                    $matchingNet = (int) $matching->sum(fn (InvoiceItem $item) => $item->asQuoteItem()->discountedLineTotal());
                    $discountValue = $freeNet > 0 ? (int) round($discountValue * $matchingNet / $freeNet) : 0;

                    if ($discountValue < 1) {
                        $discountType = null;
                        $discountValue = null;
                    }
                }

                if ($invoice->vat_mode !== null) {
                    $share = InvoiceFigures::forPositions($matching, $discountType, $discountValue, invoice: $invoice)->gross;
                } else {
                    $freeGross = (int) $invoice->installments->whereNull('payment_plan_id')->sum('amount');
                    $allStandard = InvoiceFigures::forPositions($freeItems, $invoice->discount_type, $invoice->discount_value, standardVat: true);
                    $invoiceSmallBusiness = $freeGross === $allStandard->net && $allStandard->vat > 0
                        ? true
                        : ($smallBusiness && $allStandard->vat === 0);

                    $figures = InvoiceFigures::forPositions(
                        $matching,
                        $discountType,
                        $discountValue,
                        standardVat: ! $invoiceSmallBusiness,
                    );
                    $share = $invoiceSmallBusiness ? $figures->net : $figures->gross;
                }
                $credit = InvoiceFigures::attributedCreditForItems($invoice, $matching, $share);
            }

            $netBilled = max(0, $share - $credit);

            if ($netBilled > 0) {
                $result->push(['invoice' => $invoice, 'billed' => $netBilled]);
            }
        }

        return $result;
    }

    /**
     * Gross already billed for this quote on standing free invoices, net of credit notes.
     * Cancelled invoices and credited amounts do not count as billed.
     */
    public static function billedGross(Quote $quote): int
    {
        return min($quote->gross(), (int) self::freeInvoiceBilling($quote)->sum('billed'));
    }

    public static function openGross(Quote $quote): int
    {
        return max(0, $quote->gross() - self::billedGross($quote));
    }

    /**
     * Remaining unbilled quote lines and VAT split when standing free invoices
     * already bill parts of this quote. Null when no standing free invoice
     * touches the quote (caller renders the whole quote as usual).
     *
     * @return array{
     *     lines: list<array<string, string>>,
     *     vatLines: list<array{category: string, rate: int, net: int, vat: int}>,
     *     net: int,
     *     vat: int,
     *     gross: int,
     * }|null
     */
    public static function remainingForFinal(Quote $quote, ?Invoice $invoice = null): ?array
    {
        $freeBilling = self::freeInvoiceBilling($quote, $invoice?->exists ? $invoice->id : null);

        if ($freeBilling->isEmpty()) {
            return null;
        }

        $quote->loadMissing('items');
        $quoteItemIds = $quote->items->pluck('id')->all();
        $billedItemIds = [];
        $timeBilled = false;

        foreach ($freeBilling as ['invoice' => $freeInvoice]) {
            foreach ($freeInvoice->items as $item) {
                if ($item->quote_item_id !== null && in_array($item->quote_item_id, $quoteItemIds, true)) {
                    $billedItemIds[$item->quote_item_id] = true;
                }

                if ($item->time_quote_id === $quote->id) {
                    $timeBilled = true;
                }
            }
        }

        $remaining = self::offeredEntries($quote)
            ->reject(fn (array $entry) => $entry['item'] === null
                ? $timeBilled
                : isset($billedItemIds[$entry['item']->id]))
            ->values();

        if ($remaining->isEmpty()) {
            return ['lines' => [], 'vatLines' => [], 'net' => 0, 'vat' => 0, 'gross' => 0];
        }

        $switched = InvoiceFigures::taxedAfterSwitch($quote, $invoice);
        $standard = $quote->vat_mode === 'standard';
        $included = (bool) $quote->prices_include_vat;
        $vatLines = match (true) {
            $switched !== null => self::repriced($quote, $invoice, $remaining),
            $standard => $remaining
                ->groupBy('rate')
                ->map(fn (Collection $group, int|string $rate) => [
                    'category' => ($group->first()['item']?->taxCategory() ?? TaxCategory::Standard)->value,
                    ...($included
                        ? (new TaxCalculator)->splitGross((int) $group->sum('share'), (int) $rate)
                        : [
                            'rate' => (int) $rate,
                            'net' => (int) $group->sum('share'),
                            'vat' => (new TaxCalculator)->vatFromNet((int) $group->sum('share'), (int) $rate),
                        ]),
                ])
                ->sortByDesc('net')
                ->values()
                ->all(),
            default => [],
        };

        $lines = $remaining->map(function (array $entry) use ($quote, $switched): array {
            $line = self::line($quote, $entry['item'], $entry['hours'], $entry['share']);
            $discount = ($line['discountValue'] ?? 0) > 0 ? '−'.DocumentMergeData::money((int) $line['discountValue']) : '';
            $rate = $switched?->rate(TaxCategory::from($line['taxCategory'])) ?? (int) ($line['vatRate'] ?? $quote->vat_rate);

            return [
                'title' => $entry['item'] !== null && ! $quote->discount_hidden ? $entry['item']->label() : (string) $line['title'],
                'description' => (string) ($line['description'] ?? ''),
                'quantity' => (string) $line['quantity'],
                'unitPrice' => DocumentMergeData::money((int) $line['unitPrice']),
                'discount' => $discount,
                'total' => DocumentMergeData::money($entry['share']),
                'vatRate' => TaxRates::percent($rate).' %',
            ];
        })->all();

        $vat = array_sum(array_column($vatLines, 'vat'));
        // A § 19 price is the end price, so the VAT after the switch sits inside it.
        $net = (int) $remaining->sum('share') - ($included || $switched !== null ? $vat : 0);

        return [
            'lines' => $lines,
            'vatLines' => $vatLines,
            'net' => $net,
            'vat' => $vat,
            'gross' => $net + $vat,
        ];
    }

    /**
     * R3: a § 19 quote billed after the switch keeps its price, discounts and
     * hours included; the VAT is in it.
     *
     * @param  ?Collection<int, array{item: ?QuoteItem, rate: int, share: int, hours: int}>  $entries  what is still unbilled, else the whole quote
     * @return list<array{category: string, rate: int, net: int, vat: int}>
     */
    public static function repriced(Quote $quote, ?Invoice $invoice, ?Collection $entries = null): array
    {
        $gross = ($entries ?? self::offeredEntries($quote))
            ->groupBy(fn (array $entry) => ($entry['item']?->taxCategory() ?? TaxCategory::Standard)->value)
            ->map(fn (Collection $group) => (int) $group->sum('share'))
            ->sortDesc()
            ->all() ?: [TaxCategory::Standard->value => $quote->gross()];

        return array_map(
            fn (TaxLine $line) => $line->toArray(),
            (new TaxCalculator)->reprice($gross, TaxContext::for($invoice?->issued_at ?? now(), $invoice?->service_on)),
        );
    }

    /**
     * Uncapped per-quote billing summary across standing free invoices and
     * standing plan rates/invoices (net of credit notes, excluding cancelled
     * invoices). Triggers overbilled when endTotal exceeds quote gross by more
     * than 1 cent and at least one free invoice participates.
     *
     * @return array{
     *     quote: string,
     *     gross: int,
     *     freeBilled: int,
     *     planInvoiced: int,
     *     planScheduled: int,
     *     planTotal: int,
     *     alreadyBilled: int,
     *     endTotal: int,
     *     excess: int,
     *     overbilled: bool,
     * }
     */
    public static function billingSummary(Quote $quote, int $additionalFree = 0): array
    {
        $quote->loadMissing('items');
        $gross = $quote->gross();
        $freeBilled = (int) self::freeInvoiceBilling($quote)->sum('billed');

        $sole = Quote::query()
            ->own()
            ->where('case_id', $quote->case_id)
            ->where('status', QuoteStatus::Accepted)
            ->count() === 1;

        $planRows = PaymentInstallment::query()
            ->whereNull('cancelled_at')
            ->whereHas('plan', fn (Builder $plan) => $plan->where('case_id', $quote->case_id))
            ->where(fn (Builder $rate) => $rate->where('quote_id', $quote->id)
                ->when($sole, fn (Builder $rate) => $rate->orWhereNull('quote_id')))
            ->with(['invoice.creditNotes', 'invoice.installments', 'plan'])
            ->get()
            ->reject(fn (PaymentInstallment $row) => ! $row->isInvoiced() && $row->plan?->isSettled());

        $invoicedRows = $planRows->filter(fn (PaymentInstallment $row) => $row->isInvoiced() && ! $row->invoice?->isCancelled());
        $scheduledRows = $planRows->reject->isInvoiced();

        $planCredited = (int) $invoicedRows
            ->groupBy('invoice_id')
            ->sum(fn (Collection $rows): int => $rows->first()->invoice === null
                ? 0
                : InvoiceFigures::rateCreditedAmount($rows->first()->invoice, (int) $rows->sum('amount')));

        $planInvoiced = max(0, (int) $invoicedRows->sum('amount') - $planCredited);
        $planScheduled = (int) $scheduledRows->sum('amount');
        $planTotal = $planInvoiced + $planScheduled;
        $alreadyBilled = $freeBilled + $planInvoiced;
        $endTotal = $freeBilled + $additionalFree + $planTotal;
        $excess = $endTotal - $gross;
        $overbilled = $gross > 0 && $excess > 1 && ($freeBilled + $additionalFree) > 0;

        return [
            'quote' => (string) $quote->number,
            'gross' => $gross,
            'freeBilled' => $freeBilled,
            'planInvoiced' => $planInvoiced,
            'planScheduled' => $planScheduled,
            'planTotal' => $planTotal,
            'alreadyBilled' => $alreadyBilled,
            'endTotal' => $endTotal,
            'excess' => $excess,
            'overbilled' => $overbilled,
        ];
    }

    /**
     * Non-blocking warning for an uninvoiced plan rate whose quote is already
     * over-billed across standing free invoices + plan rates.
     *
     * @return ?array{quote: string, billed: int, gross: int, excess: int}
     */
    public static function doubleBillingForInstallment(PaymentInstallment $rate): ?array
    {
        if ($rate->isInvoiced() || $rate->isCancelled() || $rate->plan === null) {
            return null;
        }

        $quote = $rate->assignedQuote();

        if ($quote?->status !== QuoteStatus::Accepted) {
            return null;
        }

        $summary = self::billingSummary($quote);

        if (! $summary['overbilled']) {
            return null;
        }

        return [
            'quote' => $summary['quote'],
            'billed' => $summary['alreadyBilled'],
            'gross' => $summary['gross'],
            'excess' => $summary['excess'],
        ];
    }

    /**
     * Non-blocking double-billing warnings for every accepted quote touched by
     * a newly issued invoice (both free -> rate and rate -> free orders).
     *
     * @return list<array{code: string, quote: string, gross: int, billed: int, excess: int, message: string}>
     */
    public static function warningsForInvoice(Invoice $invoice): array
    {
        if ($invoice->isImported() || $invoice->isCancelled()) {
            return [];
        }

        $invoice->loadMissing(['items.quoteItem.quote.items', 'items.timeQuote.items', 'installments.plan.case', 'installments.quote.items']);

        $quotes = collect();

        foreach ($invoice->items as $item) {
            if ($item->quoteItem?->quote?->status === QuoteStatus::Accepted) {
                $quotes->push($item->quoteItem->quote);
            }

            if ($item->timeQuote?->status === QuoteStatus::Accepted) {
                $quotes->push($item->timeQuote);
            }
        }

        foreach ($invoice->installments as $rate) {
            $quote = $rate->assignedQuote();

            if ($quote?->status === QuoteStatus::Accepted) {
                $quotes->push($quote);
            }
        }

        $warnings = [];

        foreach ($quotes->unique('id') as $quote) {
            $summary = self::billingSummary($quote);

            if (! $summary['overbilled']) {
                continue;
            }

            $freeOnThis = (int) (self::freeInvoiceBilling($quote)->firstWhere('invoice.id', $invoice->id)['billed'] ?? 0);
            $ratesOnThis = (int) $invoice->installments
                ->filter(fn (PaymentInstallment $row) => $row->payment_plan_id !== null && $row->assignedQuote()?->is($quote))
                ->sum('amount');
            $priorBilled = max(0, $summary['alreadyBilled'] - $freeOnThis - $ratesOnThis);
            $reportedBilled = $priorBilled > 0 ? $priorBilled : $summary['planTotal'];
            $key = $priorBilled > 0 ? 'payments.doubleBillingWarning' : 'payments.doubleBillingPlannedWarning';

            $warnings[] = [
                'code' => 'double_billing',
                'quote' => $summary['quote'],
                'gross' => $summary['gross'],
                'billed' => $reportedBilled,
                'excess' => $summary['excess'],
                'message' => __($key, [
                    'number' => $summary['quote'],
                    'billed' => DocumentMergeData::money($reportedBilled),
                    'excess' => DocumentMergeData::money($summary['excess']),
                ]),
            ];
        }

        return $warnings;
    }

    /**
     * Accepted quotes currently covered by standing free invoices (openGross <= 1),
     * plus case IDs where such a quote is the case's sole accepted quote.
     *
     * @return array{quoteIds: list<int>, soleCaseIds: list<int>}
     */
    public static function coveredByFreeInvoices(): array
    {
        $standingItemQuotes = DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->join('quote_items', 'quote_items.id', '=', 'invoice_items.quote_item_id')
            ->whereNull('invoices.cancelled_at')
            ->whereNull('invoices.imported_at')
            ->where('invoices.tenant_id', config('tenancy.tenant_id'))
            ->distinct()
            ->pluck('quote_items.quote_id');

        $standingTimeQuotes = DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->whereNotNull('invoice_items.time_quote_id')
            ->whereNull('invoices.cancelled_at')
            ->whereNull('invoices.imported_at')
            ->where('invoices.tenant_id', config('tenancy.tenant_id'))
            ->distinct()
            ->pluck('invoice_items.time_quote_id');

        $candidateIds = $standingItemQuotes->merge($standingTimeQuotes)->unique()->values()->all();

        if ($candidateIds === []) {
            return ['quoteIds' => [], 'soleCaseIds' => []];
        }

        $covered = Quote::query()
            ->own()
            ->where('status', QuoteStatus::Accepted)
            ->whereIn('id', $candidateIds)
            ->with('items')
            ->get()
            ->filter(fn (Quote $quote) => $quote->gross() > 0
                && self::freeInvoiceBilling($quote)->isNotEmpty()
                && self::openGross($quote) <= 1);

        if ($covered->isEmpty()) {
            return ['quoteIds' => [], 'soleCaseIds' => []];
        }

        $caseIds = $covered->pluck('case_id')->unique()->all();
        $acceptedCounts = Quote::query()
            ->own()
            ->where('status', QuoteStatus::Accepted)
            ->whereIn('case_id', $caseIds)
            ->selectRaw('case_id, count(*) as total')
            ->groupBy('case_id')
            ->pluck('total', 'case_id');

        $soleCaseIds = $covered
            ->pluck('case_id')
            ->unique()
            ->filter(fn (int $caseId) => (int) ($acceptedCounts[$caseId] ?? 0) === 1)
            ->values()
            ->all();

        return [
            'quoteIds' => $covered->pluck('id')->values()->all(),
            'soleCaseIds' => $soleCaseIds,
        ];
    }

    /**
     * 'rateIssued' when an issued rate bills this quote, 'rateUnknown' when one
     * without a quote could belong to another accepted quote of the project.
     */
    public static function notice(Quote $quote): ?string
    {
        $quoteIds = PaymentInstallment::query()
            ->whereHas('plan', fn (Builder $plan) => $plan->where('case_id', $quote->case_id))
            ->whereHas('invoice', fn (Builder $invoice) => $invoice->whereNull('cancelled_at'))
            ->where(fn (Builder $rate) => $rate->whereNull('quote_id')->orWhere('quote_id', $quote->id))
            ->pluck('quote_id');

        if ($quoteIds->isEmpty()) {
            return null;
        }

        $ambiguous = ! $quoteIds->contains($quote->id)
            && Quote::query()->own()->where('case_id', $quote->case_id)->where('status', QuoteStatus::Accepted)->count() > 1;

        return $ambiguous ? 'rateUnknown' : 'rateIssued';
    }

    /**
     * The two totals where a quote sent before AURIC-409 taxed its hours
     * differently than the invoice will, as long as nothing of it is billed.
     *
     * @return array{quote: int, invoice: int}|null
     */
    public static function gap(Quote $quote): ?array
    {
        if (! $quote->hasSlider() || $quote->vat_mode !== 'standard' || self::timeBilled($quote)
            || self::billedItems($quote->items->pluck('id')->all())->isNotEmpty()) {
            return null;
        }

        $included = (bool) $quote->prices_include_vat;
        $vat = array_sum(array_column(Quote::rateLines($quote->items, (int) $quote->vat_rate, $quote->priced(), $quote->timeAmount(), $included), 'vat'));
        $gap = ['quote' => $quote->gross(), 'invoice' => $quote->priced() + ($included ? 0 : $vat)];

        return $gap['quote'] === $gap['invoice'] ? null : $gap;
    }

    /**
     * Refuses request positions that bill an unchosen or already billed part
     * of the project's accepted quote. Unknown ids are left to the caller.
     *
     * @param  array<string, mixed>  $validated
     */
    public static function refuse(array $validated): void
    {
        $positions = collect($validated['items'] ?? []);
        $items = self::items($positions->pluck('quote_item_id')->all(), $validated['case_id'] ?? null)
            ->with('quote.items')->get()->keyBy('public_id');
        $quotes = self::hourlyQuotes($positions->pluck('time_quote_id')->all(), $validated['case_id'] ?? null)
            ->get()->keyBy('public_id');
        $rates = PaymentInstallment::query()->whereIn('public_id', $positions->pluck('installment_id')->filter()->all())
            ->with('plan')->get()->keyBy('public_id');

        self::ensureOpen($positions->map(fn (array $position) => [
            'item' => $items->get($position['quote_item_id'] ?? ''),
            'quote' => $quotes->get($position['time_quote_id'] ?? ''),
            'rate' => $rates->get($position['installment_id'] ?? ''),
        ])->all());
    }

    /** @param  array<int, array{item: ?QuoteItem, quote: ?Quote, rate: ?PaymentInstallment}>  $positions  keyed by request index */
    public static function ensureOpen(array $positions): void
    {
        $billed = self::billedItems(collect($positions)->pluck('item.id')->filter()->all());
        $rates = collect($positions)->pluck('rate')->filter();
        $seenItems = $seenQuotes = $errors = [];

        foreach ($positions as $index => ['item' => $item, 'quote' => $quote]) {
            if ($item !== null) {
                if ($item->quote->isConfigurable() && ! $item->isCharged()) {
                    $errors["items.{$index}.quote_item_id"] = __('payments.quoteItemNotChosen');
                } elseif ($billed->contains($item->id) || isset($seenItems[$item->id])) {
                    $errors["items.{$index}.quote_item_id"] = __('payments.quoteItemBilled');
                }

                $seenItems[$item->id] = true;
            }

            if ($quote !== null) {
                $rateBeside = $rates->contains(fn (PaymentInstallment $rate) => $rate->quote_id === $quote->id
                    || ($rate->quote_id === null && $rate->plan?->case_id === $quote->case_id));

                $refusal = match (true) {
                    self::timeInvoiced($quote) => 'payments.quoteTimeBilled',
                    isset($seenQuotes[$quote->id]) => 'payments.quoteTimeTwice',
                    $rateBeside => 'payments.quoteTimeBesideRate',
                    self::timeBilled($quote) => 'payments.quoteTimeAfterRate',
                    default => null,
                };

                if ($refusal !== null) {
                    $errors["items.{$index}.time_quote_id"] = __($refusal);
                }

                $seenQuotes[$quote->id] = true;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, int|string> the billed ones, as $column of the quote item
     */
    private static function billedItems(array $ids, string $column = 'id'): Collection
    {
        return QuoteItem::query()
            ->whereIn('id', InvoiceItem::query()
                ->whereIn('quote_item_id', $ids)
                ->whereHas('invoice', fn (Builder $invoice) => $invoice->whereNull('cancelled_at'))
                ->select('quote_item_id'))
            ->pluck($column);
    }
}

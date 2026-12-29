<?php

namespace App\Payments\Support;

use App\Crm\Models\ClientCase;
use App\Payments\Data\QuoteOfferData;
use App\Payments\Data\QuotePaymentHintData;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Illuminate\Database\Eloquent\Collection;

/** AURIC-444: which accepted quotes the payment plan does not cover yet. */
final class QuotePayments
{
    /** @return list<QuotePaymentHintData> */
    public static function hints(PaymentPlan $plan): array
    {
        $accepted = self::accepted($plan);
        $open = $accepted->reject(QuoteLines::settledQuote(...));

        if (! self::unclear($plan, $accepted)) {
            return $open->whereNull('payments_waived_at')
                ->map(fn (Quote $quote) => new QuotePaymentHintData($quote->public_id, $quote->number, QuoteLines::openGross($quote), false))
                ->values()
                ->all();
        }

        if ($open->count() < 2 || $accepted->whereNull('payments_waived_at')->isEmpty()) {
            return [];
        }

        return [new QuotePaymentHintData(null, null, null, $accepted->contains(fn (Quote $quote) => $quote->hasSlider()))];
    }

    /** @param  ?Collection<int, Quote>  $accepted */
    public static function unclear(PaymentPlan $plan, ?Collection $accepted = null): bool
    {
        return ($accepted ?? self::accepted($plan))->count() > 1
            && $plan->installments()->whereNull('cancelled_at')->whereNull('quote_id')->exists();
    }

    /** @return list<QuoteOfferData> */
    public static function offers(PaymentPlan $plan): array
    {
        if ($plan->isSettled()) {
            return [];
        }

        return self::accepted($plan)
            ->reject(QuoteLines::hasRates(...))
            ->map(function (Quote $quote) {
                $billed = QuoteLines::billedGross($quote);
                $open = max(0, $quote->gross() - $billed);

                return $open > 0
                    ? new QuoteOfferData($quote->public_id, $quote->number, $quote->gross(), $billed > 0, $billed, $open)
                    : null;
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Accepted quotes fully billed via standing free invoices that still hold
     * open uninvoiced plan rates.
     *
     * @return list<array{quoteId: string, number: ?string, amount: int, count: int}>
     */
    public static function waivable(PaymentPlan $plan): array
    {
        if ($plan->isSettled()) {
            return [];
        }

        $accepted = self::accepted($plan);
        $sole = $accepted->count() === 1;
        $openRates = $plan->installments
            ->reject(fn (PaymentInstallment $row) => $row->isCancelled() || $row->isInvoiced() || $row->hasRecordedPayment());

        return $accepted
            ->filter(fn (Quote $quote) => $quote->gross() > 0
                && QuoteLines::freeInvoiceBilling($quote)->isNotEmpty()
                && QuoteLines::openGross($quote) <= 1)
            ->map(function (Quote $quote) use ($openRates, $sole): ?array {
                $rates = $openRates->filter(fn (PaymentInstallment $row) => $row->quote_id === $quote->id
                    || ($sole && $row->quote_id === null));

                if ($rates->isEmpty()) {
                    return null;
                }

                return [
                    'quoteId' => $quote->public_id,
                    'number' => $quote->number,
                    'amount' => (int) $rates->sum('amount'),
                    'count' => $rates->count(),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /** @return list<array{id: string, number: ?string, gross: int}> */
    public static function acceptedChoices(PaymentPlan $plan): array
    {
        return self::accepted($plan)
            ->map(fn (Quote $quote) => [
                'id' => $quote->public_id,
                'number' => $quote->number,
                'gross' => $quote->gross(),
            ])
            ->values()
            ->all();
    }

    public static function forNewPlan(ClientCase $project): ?QuoteOfferData
    {
        $quote = $project->quotes()
            ->own()
            ->where('status', QuoteStatus::Accepted)
            ->with('items')
            ->latest('accepted_at')
            ->first();

        if ($quote === null) {
            return null;
        }

        $billed = QuoteLines::billedGross($quote);
        $open = QuoteLines::openGross($quote);

        return new QuoteOfferData($quote->public_id, $quote->number, $quote->gross(), $billed > 0, $billed, $open);
    }

    /** @return Collection<int, Quote> */
    private static function accepted(PaymentPlan $plan): Collection
    {
        return Quote::query()->own()
            ->where('case_id', $plan->case_id)
            ->where('status', QuoteStatus::Accepted)
            ->with('items')
            ->orderBy('accepted_at')
            ->orderBy('id')
            ->get();
    }
}

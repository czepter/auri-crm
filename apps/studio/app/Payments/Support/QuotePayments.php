<?php

namespace App\Payments\Support;

use App\Payments\Data\QuoteOfferData;
use App\Payments\Data\QuotePaymentHintData;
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

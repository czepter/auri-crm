<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\QuoteLines;
use App\Quotes\Enums\QuoteStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Only a quote with stages decides amounts on its own; without stages the
 * studio still types the dates and the split. Null where nothing was created.
 */
class CreatePaymentPlanFromQuote
{
    public function __construct(private readonly CreatePaymentPlan $create) {}

    public function __invoke(ClientCase $project, bool $onBooking = false): ?PaymentPlan
    {
        return DB::transaction(function () use ($project, $onBooking) {
            // A double click waits here instead of running into the unique index on case_id.
            ClientCase::query()->whereKey($project->id)->lockForUpdate()->first();

            if ($project->paymentPlan()->exists()) {
                return null;
            }

            $quote = $project->quotes()->own()->where('status', QuoteStatus::Accepted)->with('items')->latest('accepted_at')->first();
            $stages = $quote?->paymentStages()->count() ?? 0;

            if ($stages === 0) {
                return null;
            }

            $open = QuoteLines::openGross($quote);

            if ($open <= 0) {
                if ($onBooking) {
                    return null;
                }

                throw ValidationException::withMessages(['paymentPlan' => __('payments.quoteNothingOpen')]);
            }

            $today = today()->toDateString();
            $last = $project->primaryShoot()->value('date') ?? $today;

            return ($this->create)($project, $open, array_pad([$today], $stages, substr((string) $last, 0, 10)), $onBooking ? $quote->public_id : null);
        });
    }
}

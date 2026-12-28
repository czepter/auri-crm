<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Models\User;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\QuoteLines;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WaiveQuoteRemainingInstallments
{
    public function __invoke(ClientCase $project, Quote $quote, ?User $actor = null): void
    {
        DB::transaction(function () use ($project, $quote, $actor) {
            ClientCase::query()->whereKey($project->id)->lockForUpdate()->first();
            $quote = Quote::query()->with('items')->findOrFail($quote->id);
            $plan = $project->paymentPlan()->lockForUpdate()->firstOrFail();

            $refusal = match (true) {
                $quote->case_id !== $project->id || $quote->isImported() || $quote->status !== QuoteStatus::Accepted => 'quotes.revoke.notAccepted',
                $plan->isSettled() => 'payments.planSettled',
                $quote->gross() <= 0 || QuoteLines::freeInvoiceBilling($quote)->isEmpty() || QuoteLines::openGross($quote) > 1 => 'payments.quoteStillOpen',
                default => null,
            };

            if ($refusal !== null) {
                throw ValidationException::withMessages(['quote' => __($refusal)]);
            }

            $sole = Quote::query()
                ->own()
                ->where('case_id', $project->id)
                ->where('status', QuoteStatus::Accepted)
                ->count() === 1;

            $rates = $plan->installments()
                ->whereNull('cancelled_at')
                ->whereNull('invoice_id')
                ->where(fn (Builder $rate) => $rate->where('quote_id', $quote->id)
                    ->when($sole, fn (Builder $rate) => $rate->orWhereNull('quote_id')))
                ->lockForUpdate()
                ->get()
                ->reject(fn (PaymentInstallment $row) => $row->hasRecordedPayment());

            if ($rates->isEmpty()) {
                throw ValidationException::withMessages(['quote' => __('payments.quoteNoWaivableRates')]);
            }

            $removed = (int) $rates->sum('amount');
            PaymentInstallment::query()->whereKey($rates->pluck('id')->all())->delete();
            $plan->update(['total' => max(0, (int) $plan->total - $removed)]);
            $quote->update(['payments_waived_at' => now()]);

            AuditLogger::record(
                event: 'payment_plan.quote_rates_waived',
                actor: $actor,
                context: [
                    'quote' => $quote->public_id,
                    'removed_amount' => $removed,
                    'removed_count' => $rates->count(),
                    'total' => $plan->total,
                ],
                subject: $plan->public_id,
                projectId: $project->id,
            );
        });
    }
}

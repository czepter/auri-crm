<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Enums\WorkflowEventType;
use App\Models\StudioSettings;
use App\Models\User;
use App\Models\WorkflowEvent;
use App\Payments\Support\QuoteLines;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Support\PaymentStageSplitter;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** AURIC-444: rates for a further accepted quote on the project's one plan. */
class AddQuoteInstallments
{
    public function __invoke(ClientCase $project, Quote $quote, ?User $actor): void
    {
        DB::transaction(function () use ($project, $quote, $actor) {
            // A double click waits here and then finds the rates.
            ClientCase::query()->whereKey($project->id)->lockForUpdate()->first();
            $quote = Quote::query()->with('items')->findOrFail($quote->id);
            $plan = $project->paymentPlan()->lockForUpdate()->firstOrFail();
            $open = QuoteLines::openGross($quote);

            $refusal = match (true) {
                $quote->case_id !== $project->id || $quote->isImported() || $quote->status !== QuoteStatus::Accepted => 'quotes.revoke.notAccepted',
                $plan->isSettled() => 'payments.planSettled',
                QuoteLines::hasRates($quote) => 'payments.quoteHasRates',
                $open <= 0 => 'payments.quoteNothingOpen',
                default => null,
            };

            if ($refusal !== null) {
                throw ValidationException::withMessages(['quote' => __($refusal)]);
            }

            $stages = $quote->paymentStages;
            $today = today()->toDateString();
            $rows = $stages->isEmpty()
                ? [['amount' => $open, 'label' => null, 'note' => null, 'due_on' => today()->addDays(StudioSettings::current()->payment_term_days)->toDateString()]]
                : PaymentStageSplitter::split($open, $stages);
            $later = $project->primaryShoot()->value('date') ?? $today;
            $next = (int) $plan->installments()->max('sort_order') + 1;

            foreach ($rows as $index => $row) {
                $installment = $plan->installments()->create([
                    'amount' => $row['amount'],
                    'due_on' => $row['due_on'] ?? ($index === 0 ? $today : substr((string) $later, 0, 10)),
                    'sort_order' => $next + $index,
                    'title' => $row['label'],
                    'note' => $row['note'],
                    'quote_id' => $quote->id,
                ]);

                WorkflowEvent::record(WorkflowEventType::InstallmentCreated, $project->id, ['installment' => $installment->public_id]);
            }

            $plan->update(['total' => $plan->total + $open]);

            AuditLogger::record(
                event: 'payment_plan.extended',
                actor: $actor,
                context: ['total' => $plan->total, 'installments' => count($rows), 'quote' => $quote->public_id],
                subject: $plan->public_id,
                projectId: $project->id,
            );
        });
    }
}

<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Enums\WorkflowEventType;
use App\Models\WorkflowEvent;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\PaymentInstallmentSplitter;
use App\Payments\Support\QuoteLines;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Support\PaymentStageSplitter;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of payment_plans. A plan is created against what the
 * client agreed to, and that is the accepted quote — accepted in the portal
 * with the AGB ticked, or a yes recorded by staff. A signed contract used to
 * be the precondition; it shut out every studio that signs on paper or
 * signs nothing at all.
 *
 * One transaction for plan and installments together, same reasoning as
 * BookCase pairing the booking with its shoots: the deferred constraint
 * trigger on payment_installments (2026_08_09_002500) only checks at COMMIT,
 * so the plan row and the installments that must sum to its total have to
 * land in the same transaction or an intermediate state gets checked and
 * rejected on its own.
 *
 * T-07 allocated an Invoice-type document number here, at plan creation, as
 * the Verwendungszweck the portal prints beside the studio's IBAN. **M-06
 * stopped it**, and the reason is worth keeping: once invoices exist, every
 * number this drew was a number no invoice ever carried, and an invoice
 * sequence with holes in it is exactly what a Betriebsprüfung asks about.
 * The Verwendungszweck is now the issued invoice's own number — which is
 * what a German client is used to typing into a transfer form anyway.
 *
 * `payment_plans.reference` stays, holding the numbers already handed out
 * before this changed. Nothing writes it any more.
 */
class CreatePaymentPlan
{
    /** @param  ?string  $bookingQuote  the quote a booking made this plan from, which RevokeStudioAcceptance may remove again */
    public function __invoke(ClientCase $project, int $total, array $dueDates, ?string $bookingQuote = null): PaymentPlan
    {
        return DB::transaction(function () use ($project, $total, $dueDates, $bookingQuote) {
            ClientCase::query()->whereKey($project->id)->lockForUpdate()->first();

            abort_if($project->paymentPlan()->exists(), 422, 'This project already has a payment plan.');

            $quote = $this->acceptedQuoteFor($project);

            abort_if($quote === null, 422, 'A payment plan requires an accepted quote.');

            if ($quote->gross() > 0 && QuoteLines::openGross($quote) <= 0) {
                throw ValidationException::withMessages(['total' => __('payments.quoteNothingOpen')]);
            }

            // Q-11: where the accepted quote carries stages, they decide the
            // amounts and their wording; a date the studio put on a stage wins
            // over the one typed at booking. An even split otherwise — that is
            // every plan that exists today.
            $stages = $quote->paymentStages;
            $rows = $stages->isEmpty()
                ? collect(PaymentInstallmentSplitter::evenly($total, count($dueDates)))
                    ->map(fn (int $amount) => ['amount' => $amount, 'title' => null, 'note' => null, 'due_on' => null])
                    ->all()
                : collect(PaymentStageSplitter::split($total, $stages))
                    ->map(fn (array $row) => ['amount' => $row['amount'], 'title' => $row['label'], 'note' => $row['note'], 'due_on' => $row['due_on']])
                    ->all();

            $plan = PaymentPlan::create(['case_id' => $project->id, 'total' => $total]);

            foreach (array_values($rows) as $index => $row) {
                $installment = $plan->installments()->create([
                    'amount' => $row['amount'],
                    // due_on is NOT NULL: a stage without a date takes the one
                    // typed at booking, and past the last of those the last one
                    // rather than an invented one. ponytail: derive the dates
                    // from the project's own shoots when a story asks the
                    // booking screen to stop typing them.
                    'due_on' => $row['due_on'] ?? array_values($dueDates)[$index] ?? end($dueDates),
                    'sort_order' => $index,
                    'title' => $row['title'],
                    'note' => $row['note'],
                    'quote_id' => $quote->id,
                ]);

                WorkflowEvent::record(WorkflowEventType::InstallmentCreated, $project->id, ['installment' => $installment->public_id]);
            }

            AuditLogger::record(
                event: 'payment_plan.created',
                actor: auth('staff')->user(),
                context: ['total' => $total, 'installments' => count($rows), ...$bookingQuote === null ? [] : ['booking_quote' => $bookingQuote]],
                subject: $plan->public_id,
                projectId: $project->id,
            );

            return $plan;
        });
    }

    /**
     * AURIC-815: fallback plan from the studio's default deposit percentage
     * (basis points, e.g. 3000 = 30%) when the accepted quote carries no stages.
     */
    public function fromDepositPercentage(
        ClientCase $project,
        int $total,
        int $depositBasisPoints,
        string $depositDueOn,
        string $restDueOn,
        ?string $bookingQuote = null,
    ): ?PaymentPlan {
        if ($depositBasisPoints <= 0 || $total <= 0) {
            return null;
        }

        return DB::transaction(function () use ($project, $total, $depositBasisPoints, $depositDueOn, $restDueOn, $bookingQuote) {
            ClientCase::query()->whereKey($project->id)->lockForUpdate()->first();

            abort_if($project->paymentPlan()->exists(), 422, 'This project already has a payment plan.');

            $quote = $this->acceptedQuoteFor($project);

            abort_if($quote === null, 422, 'A payment plan requires an accepted quote.');

            if ($quote->gross() > 0 && QuoteLines::openGross($quote) <= 0) {
                throw ValidationException::withMessages(['total' => __('payments.quoteNothingOpen')]);
            }

            $deposit = $depositBasisPoints >= 10_000
                ? $total
                : (int) round($total * $depositBasisPoints / 10_000);

            if ($deposit <= 0) {
                return null;
            }

            $rows = $deposit >= $total
                ? [['amount' => $total, 'title' => 'Anzahlung', 'due_on' => $depositDueOn]]
                : [
                    ['amount' => $deposit, 'title' => 'Anzahlung', 'due_on' => $depositDueOn],
                    ['amount' => $total - $deposit, 'title' => 'Restbetrag', 'due_on' => $restDueOn],
                ];

            $plan = PaymentPlan::create(['case_id' => $project->id, 'total' => $total]);

            foreach ($rows as $index => $row) {
                $installment = $plan->installments()->create([
                    'amount' => $row['amount'],
                    'due_on' => $row['due_on'],
                    'sort_order' => $index,
                    'title' => $row['title'],
                    'note' => null,
                    'quote_id' => $quote->id,
                ]);

                WorkflowEvent::record(WorkflowEventType::InstallmentCreated, $project->id, ['installment' => $installment->public_id]);
            }

            AuditLogger::record(
                event: 'payment_plan.created',
                actor: auth('staff')->user(),
                context: ['total' => $total, 'installments' => count($rows), ...$bookingQuote === null ? [] : ['booking_quote' => $bookingQuote]],
                subject: $plan->public_id,
                projectId: $project->id,
            );

            return $plan;
        });
    }

    /**
     * Read off the quote rather than copied onto the project: the quote is the
     * document the client agreed to, and it is the only place that answers
     * what was agreed.
     */
    private function acceptedQuoteFor(ClientCase $project): ?Quote
    {
        return Quote::query()
            ->own()
            ->where('case_id', $project->id)
            ->where('status', QuoteStatus::Accepted)
            ->with('items')
            ->latest('accepted_at')
            ->first();
    }
}

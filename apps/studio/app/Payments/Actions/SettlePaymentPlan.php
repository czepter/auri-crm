<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Documents\Support\DocumentMergeData;
use App\Models\User;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\CreditNote;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\InvoicePaymentRule;
use App\Quotes\Models\Quote;
use App\Support\AuditLogger;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * #418. AdvanceShootStatus::cancel() sets `cancelled_at` on the shoot and
 * nothing else, so the plan kept running: open rates stayed due, the
 * reminder ladder chased a client for a shoot that will not happen, and
 * Stripe Checkout went on taking money.
 *
 * Deliberately not a listener on `shoot.cancelled`. What happens to the
 * Anzahlung comes out of the contract, not out of a status change, so the
 * photographer decides per rate and this action executes that decision.
 *
 * Three outcomes, one per state the rate is in:
 *
 * - nothing issued: the row goes. No document names it and no money touched
 *   it, so there is nothing to keep.
 * - issued and unpaid: Storno kind `void` through CancelInvoice (#408) — the
 *   number stays allocated and the PDF stays readable, which is what GoBD
 *   asks of a retired invoice.
 * - money on it: kept as Ausfallhonorar, or given back through
 *   IssueCreditNote (#409), in full or in part.
 *
 * All of it in one transaction, because the plan's total moves with the rows
 * and the deferred sum trigger (2026_08_09_002500) checks the pair at commit.
 * The total afterwards is what the live rows still hold — a Gutschrift is a
 * document against a rate, never an edit of its amount, so it shows the way
 * it shows everywhere else and not by shrinking the plan.
 *
 * `partial` (#429) reaches the "money on it" branch, where keeping is the
 * only decision it can take: IssueCreditNote is for `paid` and refuses it,
 * since what a part payment gets back is the contract's question and not
 * this dialog's.
 */
class SettlePaymentPlan
{
    public function __construct(
        private readonly CancelInvoice $cancelInvoice,
        private readonly IssueCreditNote $issueCreditNote,
    ) {}

    /**
     * @param  array<string, array{action?: string, amount?: int|null}>  $decisions  keyed by installment public_id
     */
    public function __invoke(PaymentPlan $plan, array $decisions = [], ?User $actor = null): PaymentPlan
    {
        try {
            return Cache::lock("settle-payment-plan:{$plan->id}", 60)->block(10, function () use ($plan, $decisions, $actor) {
                $plan = PaymentPlan::query()->findOrFail($plan->id);

                if ($plan->isSettled()) {
                    throw ValidationException::withMessages(['plan' => __('payments.settleAlreadySettled')]);
                }

                $installments = $plan->installments()->with(['invoice.creditNotes', 'invoice.items.installment', 'stripeCheckoutSessions', 'stripeCheckoutSettlements'])->orderBy('sort_order')->get();
                $this->refuseUndatedTicks($installments);
                $this->validateCredits($plan, $installments, $decisions);

                foreach ($installments as $installment) {
                    if (! $installment->isCancelled() && (int) $installment->paid_amount === 0 && InvoicePaymentRule::hasPendingStripePayment($installment)) {
                        throw ValidationException::withMessages(['plan' => __('payments.manualBlockedByActiveStripe')]);
                    }
                }

                // Credit notes run in their own committed transactions before the plan closes,
                // so a later Stripe failure never rolls back an earlier refund's record.
                $recorded = [];

                foreach ($installments as $installment) {
                    if ($installment->isCancelled() || (int) $installment->paid_amount === 0) {
                        continue;
                    }

                    $recorded[$installment->public_id] = $this->settlePaid($plan, $installment, $decisions[$installment->public_id] ?? [], $actor);
                }

                return DB::transaction(function () use ($plan, $recorded, $actor) {
                    ClientCase::query()->whereKey($plan->case_id)->lockForUpdate()->first();
                    Quote::query()->where('case_id', $plan->case_id)->orderBy('id')->lockForUpdate()->get();
                    $locked = PaymentPlan::query()->lockForUpdate()->findOrFail($plan->id);

                    if ($locked->isSettled()) {
                        throw ValidationException::withMessages(['plan' => __('payments.settleAlreadySettled')]);
                    }

                    $dropped = [];
                    $installments = $locked->installments()->orderBy('id')->lockForUpdate()->get()->sortBy('sort_order')->values();
                    $this->refuseUndatedTicks($installments);

                    foreach ($installments as $installment) {
                        if ($installment->isCancelled() || (int) $installment->paid_amount > 0) {
                            continue;
                        }

                        $dropped[] = $installment->quote_id;
                        $recorded[$installment->public_id] = $this->dropOpen($installment, $actor);
                    }

                    // These quotes had their rates; without the marker they would ask for new ones.
                    Quote::query()->whereKey(array_filter($dropped))->get()->each->update(['payments_waived_at' => now()]);

                    $live = (int) $locked->installments()->whereNull('cancelled_at')->sum('amount');

                    $locked->forceFill(['total' => $live, 'settled_at' => now()])->save();

                    AuditLogger::record(
                        event: 'payment_plan.settled',
                        actor: $actor,
                        context: ['total' => $live, 'decisions' => $recorded],
                        subject: $locked->public_id,
                        projectId: $locked->case_id,
                    );

                    return $locked->fresh();
                }, 3);
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['plan' => __('payments.settleInProgress')]);
        }
    }

    /**
     * @param  Collection<int, PaymentInstallment>  $installments
     * @param  array<string, array{action?: string, amount?: int|null}>  $decisions
     */
    private function validateCredits(PaymentPlan $plan, Collection $installments, array $decisions): void
    {
        $plannedByInvoice = [];
        $plannedItemsByInvoice = [];

        foreach ($installments as $installment) {
            if ($installment->isCancelled() || (int) $installment->paid_amount === 0 || $installment->invoice === null) {
                continue;
            }

            $decision = $decisions[$installment->public_id] ?? [];

            if (($decision['action'] ?? 'keep') !== 'credit') {
                continue;
            }

            $key = $this->settlementKey($plan, $installment);

            if ($installment->invoice->creditNotes->contains('settlement_key', $key)) {
                continue;
            }

            $invoiceId = $installment->invoice->id;
            $amount = (int) ($decision['amount'] ?? $installment->paid_amount);
            $itemIds = $this->rateItemIds($installment);

            $this->issueCreditNote->preflight(
                $installment->invoice,
                $amount,
                refundInstallment: $installment,
                itemIds: $itemIds,
                settlementKey: $key,
                additionalPlannedOnInvoice: $plannedByInvoice[$invoiceId] ?? 0,
                additionalPlannedItemIds: $plannedItemsByInvoice[$invoiceId] ?? [],
            );

            $plannedByInvoice[$invoiceId] = ($plannedByInvoice[$invoiceId] ?? 0) + $amount;

            if ($itemIds !== null) {
                $plannedItemsByInvoice[$invoiceId] = [...($plannedItemsByInvoice[$invoiceId] ?? []), ...$itemIds];
            }
        }
    }

    /** @return list<int>|null */
    private function rateItemIds(PaymentInstallment $installment): ?array
    {
        $invoice = $installment->invoice;

        if ($invoice === null) {
            return null;
        }

        $invoice->loadMissing('items');
        $item = $invoice->items->firstWhere('payment_installment_id', $installment->id);

        return $item !== null ? [(int) $item->id] : null;
    }

    /**
     * An incomplete tick (missing date or amount) cannot be settled safely and would otherwise be dropped as open.
     *
     * @param  Collection<int, PaymentInstallment>  $installments
     */
    private function refuseUndatedTicks(Collection $installments): void
    {
        $incomplete = $installments->filter->isIncompleteTick();

        if ($incomplete->isEmpty()) {
            return;
        }

        $rates = $incomplete->map(fn (PaymentInstallment $row) => PaymentPlanData::labelForInstallment($row)
            .' '.DocumentMergeData::money($row->amount)
            .($row->invoice === null ? '' : " ({$row->invoice->number})"));

        throw ValidationException::withMessages(['plan' => __('payments.settleUndated', ['rates' => $rates->implode(', ')])]);
    }

    /**
     * @param  array{action?: string, amount?: int|null}  $decision
     * @return array<string, mixed>
     */
    private function settlePaid(PaymentPlan $plan, PaymentInstallment $installment, array $decision, ?User $actor): array
    {
        if (($decision['action'] ?? 'keep') !== 'credit' || $installment->invoice === null) {
            return ['action' => 'keep', 'amount' => (int) $installment->paid_amount];
        }

        $key = $this->settlementKey($plan, $installment);
        $existing = CreditNote::query()->where('settlement_key', $key)->first();

        if ($existing !== null) {
            return ['action' => 'credit', 'amount' => (int) $existing->amount, 'number' => $existing->number];
        }

        $amount = (int) ($decision['amount'] ?? $installment->paid_amount);
        $note = ($this->issueCreditNote)(
            $installment->invoice,
            $amount,
            __('payments.settleCreditReason'),
            $actor,
            idempotencyKey: $key,
            settlementKey: $key,
            refundInstallment: $installment,
            itemIds: $this->rateItemIds($installment),
        );

        return ['action' => 'credit', 'amount' => (int) $note->amount, 'number' => $note->number];
    }

    private function settlementKey(PaymentPlan $plan, PaymentInstallment $installment): string
    {
        return "settle:{$plan->public_id}:{$installment->public_id}";
    }

    /** @return array<string, mixed> */
    private function dropOpen(PaymentInstallment $installment, ?User $actor): array
    {
        $invoice = $installment->invoice;

        if ($invoice === null) {
            InvoicePaymentRule::expireOpenStripeSessions($installment, errorKey: 'plan');
            $amount = (int) $installment->amount;

            // Keep installments that ever held a Stripe Checkout Session so a late
            // webhook still resolves the cancelled row and raises StripePaymentConflict.
            if ($installment->stripe_checkout_session_id !== null || $installment->stripeCheckoutSessions()->exists()) {
                $installment->update(['status' => PaymentInstallmentStatus::Cancelled, 'cancelled_at' => now()]);

                return ['action' => 'void', 'amount' => $amount];
            }

            $installment->delete();

            return ['action' => 'delete', 'amount' => $amount];
        }

        // #480: an invoice that also carries a rate with money on it cannot be
        // retired whole. ponytail: the open rate alone leaves the plan and the
        // invoice keeps its number; a Gutschrift covers the paid part.
        if ($invoice->paidAmount() > 0) {
            InvoicePaymentRule::expireOpenStripeSessions($installment, errorKey: 'plan');
            $installment->update(['status' => PaymentInstallmentStatus::Cancelled, 'cancelled_at' => now()]);
            $installment->plan->decrement('total', $installment->amount);

            return ['action' => 'void', 'amount' => (int) $installment->amount, 'number' => $invoice->number];
        }

        if (! $invoice->isCancelled()) {
            ($this->cancelInvoice)($invoice, CancellationKind::Void, __('payments.settleVoidReason'), $actor);
        }

        return ['action' => 'void', 'amount' => (int) $installment->amount, 'number' => $invoice->number];
    }
}

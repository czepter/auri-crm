<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Documents\Support\DocumentMergeData;
use App\Models\User;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\CreditNote;
use App\Payments\Models\CreditNoteRefundAttempt;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\InvoiceFigures;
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
                $this->refuseOpenOffsetDeposits($installments);
                $this->refuseUnvoidableFinals($plan, $installments, $decisions);
                // A hanging refund is booked next; a session that cannot close must refuse before that.
                if (CreditNoteRefundAttempt::query()->whereIn('invoice_id', $installments->pluck('invoice_id')->filter())->where('status', 'pending')->exists()) {
                    $this->closeOpenSessions($installments);
                }

                $this->reconcilePendingRefunds($installments);
                $plannedTaxLines = $this->validateCredits($plan, $installments, $decisions);

                foreach ($installments as $installment) {
                    if (! $installment->isCancelled() && (int) $installment->paid_amount === 0 && InvoicePaymentRule::hasPendingStripePayment($installment)) {
                        throw ValidationException::withMessages(['plan' => __('payments.manualBlockedByActiveStripe')]);
                    }
                }

                // Everything that can still refuse runs before the first Gutschrift is written.
                $this->closeOpenSessions($installments);

                // Credit notes run in their own committed transactions before the plan closes,
                // so a later Stripe failure never rolls back an earlier refund's record.
                $recorded = [];

                foreach ($installments as $installment) {
                    $decision = $this->settlementDecision($installment, $decisions);

                    if ($decision === null) {
                        continue;
                    }

                    $result = $this->settlePaid($plan, $installment, $decision, $actor, $plannedTaxLines[$installment->public_id] ?? null);

                    // An open rate on a paid invoice is recorded when it leaves the plan below.
                    if ((int) $installment->paid_amount > 0) {
                        $recorded[$installment->public_id] = $result;
                    }
                }

                return DB::transaction(function () use ($plan, $decisions, $recorded, $actor) {
                    ClientCase::query()->whereKey($plan->case_id)->lockForUpdate()->first();
                    Quote::query()->where('case_id', $plan->case_id)->orderBy('id')->lockForUpdate()->get();
                    $locked = PaymentPlan::query()->lockForUpdate()->findOrFail($plan->id);

                    if ($locked->isSettled()) {
                        throw ValidationException::withMessages(['plan' => __('payments.settleAlreadySettled')]);
                    }

                    $dropped = [];
                    $installments = $locked->installments()->with('invoice.creditNotes')->orderBy('id')->lockForUpdate()->get()->sortBy('sort_order')->values();
                    $this->refuseUndatedTicks($installments);
                    $this->refusePendingRefundAttempts($installments);

                    // A Schlussrechnung is voided before the invoices it deducts.
                    foreach ($installments->sortByDesc(fn (PaymentInstallment $row) => (int) $row->invoice?->offset_amount > 0)->values() as $installment) {
                        if ($installment->isCancelled()) {
                            continue;
                        }

                        if ((int) $installment->paid_amount > 0) {
                            if ($installment->invoice_id === null
                                && $installment->status === PaymentInstallmentStatus::Partial) {
                                $waived = $installment->remaining();

                                if ($waived > 0) {
                                    $installment->forceFill([
                                        'amount' => (int) $installment->paid_amount,
                                        'status' => PaymentInstallmentStatus::Paid,
                                    ])->save();
                                    $dropped[] = $installment->quote_id;
                                    $recorded[$installment->public_id] = [
                                        'action' => 'keep',
                                        'amount' => (int) $installment->paid_amount,
                                        'waived' => $waived,
                                    ];

                                    continue;
                                }
                            }

                            $decision = $decisions[$installment->public_id] ?? [];

                            if (($decision['action'] ?? 'keep') === 'credit' && $installment->invoice !== null) {
                                $confirmed = (int) ($decision['amount'] ?? $installment->paid_amount);
                                $refunded = (int) $this->settlementCreditNotes($locked, $installment)
                                    ->sum(fn (CreditNote $note) => $note->effectiveRefundAmount());

                                if ($refunded !== $confirmed) {
                                    throw ValidationException::withMessages(['plan' => __('payments.settleSumMismatch')]);
                                }
                            }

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
     * An unpaid § 19 invoice would be voided, which its paid Schlussrechnung
     * forbids; refused before anything is written.
     *
     * @param  Collection<int, PaymentInstallment>  $installments
     */
    private function refuseOpenOffsetDeposits(Collection $installments): void
    {
        foreach ($installments as $installment) {
            $invoice = $installment->invoice;

            if ($installment->isCancelled() || $invoice === null || $invoice->isCancelled() || $invoice->paidAmount() > 0) {
                continue;
            }

            $final = CancelInvoice::deductingInvoice($invoice);

            if ($final !== null && $final->paidAmount() > 0) {
                throw ValidationException::withMessages(['plan' => __('payments.settleOffsetDepositOpen', ['number' => $invoice->number, 'final' => $final->number])]);
            }
        }
    }

    /**
     * An open Schlussrechnung is voided, which a Gutschrift with VAT on a
     * deducted § 19 invoice forbids — also one this settlement would write.
     *
     * @param  Collection<int, PaymentInstallment>  $installments
     * @param  array<string, array{action?: string, amount?: int|null}>  $decisions
     */
    private function refuseUnvoidableFinals(PaymentPlan $plan, Collection $installments, array $decisions): void
    {
        $live = $installments->reject->isCancelled();

        foreach ($live->pluck('invoice')->filter()->unique('id') as $final) {
            if ($final->isCancelled() || $final->offset_amount <= 0 || $final->paidAmount() > 0) {
                continue;
            }

            $deposits = InvoiceFigures::offsetDeposits($final);

            if ($deposits->contains(fn (Invoice $deposit) => $deposit->creditNotes->flatMap->tax_lines->contains(fn (array $line) => $line['rate'] > 0))) {
                throw ValidationException::withMessages(['plan' => __('payments.cancelOffsetCredited')]);
            }

            $writesNote = $live->whereIn('invoice_id', $deposits->pluck('id'))->contains(function (PaymentInstallment $row) use ($plan, $decisions) {
                $decision = $this->settlementDecision($row, $decisions);

                return $decision !== null && $this->creditDelta($plan, $row, $decision) > 0;
            });

            // A hanging refund is booked as a Gutschrift by reconcilePendingRefunds().
            $pending = CreditNoteRefundAttempt::query()->whereIn('invoice_id', $deposits->pluck('id'))->where('status', 'pending')->exists();

            if ($writesNote || $pending) {
                throw ValidationException::withMessages(['plan' => __('payments.settleOffsetFinalOpen', ['number' => $final->number])]);
            }
        }
    }

    /**
     * How this settlement treats a row that has money behind it; null leaves
     * it to be dropped. The one answer for checking and for writing.
     *
     * @param  array<string, array{action?: string, amount?: int|null}>  $decisions
     * @return array{action?: string, amount?: int|null, without_stripe_refund?: bool}|null
     */
    private function settlementDecision(PaymentInstallment $installment, array $decisions): ?array
    {
        return match (true) {
            $installment->isCancelled() => null,
            (int) $installment->paid_amount > 0 => $decisions[$installment->public_id] ?? [],
            $this->isUnpaidOnPaidCombiInvoice($installment) => ['action' => 'keep'],
            default => null,
        };
    }

    /** @param  array{action?: string, amount?: int|null}  $decision */
    private function confirmedRefund(PaymentInstallment $installment, array $decision): int
    {
        return ($decision['action'] ?? 'keep') === 'credit' ? (int) ($decision['amount'] ?? $installment->paid_amount) : 0;
    }

    /**
     * The gross still to be put on a Gutschrift; zero writes none.
     *
     * @param  array{action?: string, amount?: int|null}  $decision
     */
    private function creditDelta(PaymentPlan $plan, PaymentInstallment $installment, array $decision): int
    {
        if ($installment->invoice === null) {
            return 0;
        }

        $booked = (int) $this->settlementCreditNotes($plan, $installment)->sum(fn (CreditNote $note) => $note->effectiveRefundAmount());

        return $installment->remaining() + $this->confirmedRefund($installment, $decision) - $booked;
    }

    /** @param  Collection<int, PaymentInstallment>  $installments */
    private function closeOpenSessions(Collection $installments): void
    {
        foreach ($installments as $installment) {
            if (! $installment->isCancelled() && (int) $installment->paid_amount === 0) {
                InvoicePaymentRule::expireOpenStripeSessions($installment, errorKey: 'plan');
            }
        }
    }

    /**
     * Reconciles any pending CreditNoteRefundAttempt on plan invoices against
     * Stripe before validation so 0-EUR transport failures never permanently
     * block keep or a changed Einbehalt while already-refunded money is booked.
     *
     * @param  Collection<int, PaymentInstallment>  $installments
     */
    private function reconcilePendingRefunds(Collection $installments): void
    {
        $invoices = $installments->pluck('invoice')->filter()->unique('id');

        foreach ($invoices as $invoice) {
            $this->issueCreditNote->reconcilePending($invoice);
            $invoice->unsetRelation('creditNotes');
            $invoice->load(['creditNotes', 'installments.stripeCheckoutSettlements']);
        }

        foreach ($installments as $installment) {
            $installment->load('stripeCheckoutSettlements');
        }
    }

    /**
     * Plans and validates every credit note sequentially (each sees the tax splits
     * planned for earlier installments on the same invoice) BEFORE any Stripe call.
     *
     * @param  Collection<int, PaymentInstallment>  $installments
     * @param  array<string, array{action?: string, amount?: int|null}>  $decisions
     * @return array<string, list<array{rate: int, net: int, vat: int}>>
     */
    private function validateCredits(PaymentPlan $plan, Collection $installments, array $decisions): array
    {
        $plannedByInvoice = [];
        $plannedRefundByInvoice = [];
        $plannedItemsByInvoice = [];
        $plannedNotesByInvoice = [];
        $plannedTaxLines = [];
        $resumedTokens = [];

        foreach ($installments as $installment) {
            $decision = $this->settlementDecision($installment, $decisions);

            if ($decision === null || $installment->invoice === null) {
                continue;
            }

            $isCredit = ($decision['action'] ?? 'keep') === 'credit';
            $skipStripeRefund = (int) $installment->paid_amount === 0 || (bool) ($decision['without_stripe_refund'] ?? false);

            if (! $isCredit) {
                $alreadyRefund = (int) $this->settlementCreditNotes($plan, $installment)
                    ->sum(fn (CreditNote $note) => $note->effectiveRefundAmount());

                if ($alreadyRefund > 0) {
                    throw ValidationException::withMessages([
                        'amount' => __('payments.settleAlreadyExceedsAmount', ['refunded' => $alreadyRefund / 100]),
                    ]);
                }

                if ($installment->remaining() <= 0) {
                    continue;
                }
            }

            $confirmedRefund = $this->confirmedRefund($installment, $decision);
            $invoiceId = $installment->invoice->id;
            $resolved = $this->resolveCreditPlan($plan, $installment, $confirmedRefund);

            if ($resolved['deltaCredit'] === 0) {
                continue;
            }

            $resumedTokens[] = $resolved['partKey'];

            $simulatedEarlier = collect($plannedNotesByInvoice[$invoiceId] ?? []);
            $plannedFigures = $this->issueCreditNote->preflight(
                $installment->invoice,
                $resolved['deltaCredit'],
                refundInstallment: $installment,
                itemIds: $resolved['itemIds'],
                settlementKey: $resolved['partKey'],
                additionalPlannedOnInvoice: $plannedByInvoice[$invoiceId] ?? 0,
                additionalPlannedItemIds: $plannedItemsByInvoice[$invoiceId] ?? [],
                simulatedEarlierCreditNotes: $simulatedEarlier,
                checkStripe: $resolved['deltaRefund'] > 0 && ! $skipStripeRefund,
                refundAmount: $resolved['deltaRefund'],
                additionalPlannedRefundOnInvoice: $plannedRefundByInvoice[$invoiceId] ?? 0,
            );

            if ($plannedFigures !== null) {
                $plannedByInvoice[$invoiceId] = ($plannedByInvoice[$invoiceId] ?? 0) + $resolved['deltaCredit'];
                $plannedRefundByInvoice[$invoiceId] = ($plannedRefundByInvoice[$invoiceId] ?? 0) + $resolved['deltaRefund'];

                if ($resolved['itemIds'] !== null) {
                    $plannedItemsByInvoice[$invoiceId] = [...($plannedItemsByInvoice[$invoiceId] ?? []), ...$resolved['itemIds']];
                }

                $plannedTaxLines[$installment->public_id] = $plannedFigures->rates;
                $simulatedNote = new CreditNote([
                    'amount' => $resolved['deltaCredit'],
                    'refund_amount' => $resolved['deltaRefund'],
                    'credited_item_ids' => $resolved['itemIds'],
                    'tax_lines' => $plannedFigures->rates,
                    'settlement_key' => $resolved['partKey'],
                ]);
                $plannedNotesByInvoice[$invoiceId][] = $simulatedNote;
            }
        }

        $this->refusePendingRefundAttempts($installments, $resumedTokens);

        return $plannedTaxLines;
    }

    /**
     * @param  Collection<int, PaymentInstallment>  $installments
     * @param  list<string>  $resumedTokens
     */
    private function refusePendingRefundAttempts(Collection $installments, array $resumedTokens = []): void
    {
        $invoiceIds = $installments->pluck('invoice_id')->filter()->unique()->values()->all();

        if ($invoiceIds === []) {
            return;
        }

        $pending = CreditNoteRefundAttempt::query()
            ->whereIn('invoice_id', $invoiceIds)
            ->where('status', 'pending')
            ->when($resumedTokens !== [], fn ($q) => $q->whereNotIn('request_token', $resumedTokens))
            ->orderBy('id')
            ->first();

        if ($pending !== null) {
            throw ValidationException::withMessages([
                'plan' => __('payments.settlePendingRefund', ['amount' => ((int) $pending->amount) / 100]),
            ]);
        }
    }

    /**
     * @return Collection<int, CreditNote>
     */
    private function settlementCreditNotes(PaymentPlan $plan, PaymentInstallment $installment): Collection
    {
        $invoice = $installment->invoice;

        if ($invoice === null) {
            return collect();
        }

        $key = $this->settlementKey($plan, $installment);

        return CreditNote::query()
            ->where('invoice_id', $invoice->id)
            ->where(fn ($q) => $q->where('settlement_key', $key)->orWhere('settlement_key', 'like', $key.':part:%'))
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array{alreadyRefund: int, deltaCredit: int, deltaRefund: int, partKey: string, itemIds: list<int>|null, notes: Collection<int, CreditNote>}
     */
    private function resolveCreditPlan(PaymentPlan $plan, PaymentInstallment $installment, int $confirmedRefund): array
    {
        $invoice = $installment->invoice;
        $invoice->load('creditNotes');
        $invoice->loadMissing(['items.installment', 'installments.stripeCheckoutSettlements', 'installments.plan.case']);

        if ($invoice->creditNotes->contains('refund_allocation_unclear', true)) {
            throw ValidationException::withMessages(['plan' => __('payments.settleRefundStateUnclear')]);
        }

        $documentedStripeOnInvoice = (int) $invoice->creditNotes
            ->filter(fn (CreditNote $note) => filled($note->stripe_refund_id) || $note->stripe_refund_skipped_at !== null)
            ->sum(fn (CreditNote $note) => $note->effectiveRefundAmount());
        $totalInvoiceStripeRefunded = (int) $invoice->installments
            ->flatMap(fn (PaymentInstallment $row) => $row->stripeCheckoutSettlements)
            ->where('applied', true)
            ->sum('refunded_amount');

        if ($totalInvoiceStripeRefunded > $documentedStripeOnInvoice) {
            throw ValidationException::withMessages(['plan' => __('payments.settleRefundStateUnclear')]);
        }

        $stripeRefunded = (int) $installment->stripeCheckoutSettlements
            ->where('applied', true)
            ->sum('refunded_amount');
        $key = $this->settlementKey($plan, $installment);
        $rateItemIds = $this->rateItemIds($installment);
        $rateItemId = $rateItemIds[0] ?? null;
        $documentedStripeForInstallment = (int) $invoice->creditNotes
            ->filter(function (CreditNote $note) use ($key, $rateItemId): bool {
                if (! filled($note->stripe_refund_id) && $note->stripe_refund_skipped_at === null) {
                    return false;
                }

                if ($note->settlement_key === $key || ($note->settlement_key !== null && str_starts_with($note->settlement_key, $key.':part:'))) {
                    return true;
                }

                if ($note->credited_item_ids === null) {
                    return true;
                }

                return $rateItemId !== null && in_array($rateItemId, array_map('intval', $note->credited_item_ids), true);
            })
            ->sum(fn (CreditNote $note) => $note->effectiveRefundAmount());

        if ($stripeRefunded > $documentedStripeForInstallment) {
            throw ValidationException::withMessages(['plan' => __('payments.settleRefundStateUnclear')]);
        }

        $notes = $this->settlementCreditNotes($plan, $installment);
        $alreadyRefund = (int) $notes->sum(fn (CreditNote $note) => $note->effectiveRefundAmount());

        if ($alreadyRefund > $confirmedRefund) {
            throw ValidationException::withMessages([
                'amount' => __('payments.settleAlreadyExceedsAmount', ['refunded' => $alreadyRefund / 100]),
            ]);
        }

        $unpaid = $installment->remaining();
        $deltaRefund = $confirmedRefund - $alreadyRefund;
        $deltaCredit = $unpaid + $deltaRefund;

        if ($deltaCredit === 0) {
            return ['alreadyRefund' => $alreadyRefund, 'deltaCredit' => 0, 'deltaRefund' => 0, 'partKey' => $key, 'itemIds' => null, 'notes' => $notes];
        }

        $partKey = $notes->isEmpty() ? $key : "{$key}:part:".($notes->count() + 1);
        $hasUnallocated = $invoice->creditNotes->contains(fn (CreditNote $note) => $note->credited_item_ids === null);
        $invoiceFigures = InvoiceFigures::forInvoice($invoice);
        $itemIds = (count($invoiceFigures->rates) > 1 && $hasUnallocated) ? null : $rateItemIds;

        return ['alreadyRefund' => $alreadyRefund, 'deltaCredit' => $deltaCredit, 'deltaRefund' => $deltaRefund, 'partKey' => $partKey, 'itemIds' => $itemIds, 'notes' => $notes];
    }

    private function isUnpaidOnPaidCombiInvoice(PaymentInstallment $installment): bool
    {
        return ! $installment->isCancelled()
            && (int) $installment->paid_amount === 0
            && $installment->invoice !== null
            && $installment->invoice->paidAmount() > 0
            && $installment->remaining() > 0;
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
     * @param  list<array{rate: int, net: int, vat: int}>|null  $plannedTaxLines
     * @return array<string, mixed>
     */
    private function settlePaid(PaymentPlan $plan, PaymentInstallment $installment, array $decision, ?User $actor, ?array $plannedTaxLines = null): array
    {
        if ($installment->invoice === null) {
            return ['action' => 'keep', 'amount' => (int) $installment->paid_amount];
        }

        $isCredit = ($decision['action'] ?? 'keep') === 'credit';
        $skipStripeRefund = (bool) ($decision['without_stripe_refund'] ?? false);
        $confirmedRefund = $this->confirmedRefund($installment, $decision);

        if (! $isCredit && $installment->remaining() <= 0) {
            return ['action' => 'keep', 'amount' => (int) $installment->paid_amount];
        }

        $resolved = $this->resolveCreditPlan($plan, $installment, $confirmedRefund);

        if ($resolved['deltaCredit'] === 0) {
            return [
                'action' => $isCredit ? 'credit' : 'keep',
                'amount' => $isCredit ? $resolved['alreadyRefund'] : (int) $installment->paid_amount,
                'number' => $resolved['notes']->last()?->number,
            ];
        }

        $note = ($this->issueCreditNote)(
            $installment->invoice,
            $resolved['deltaCredit'],
            $isCredit ? __('payments.settleCreditReason') : __('payments.settleVoidReason'),
            $actor,
            idempotencyKey: $resolved['partKey'],
            settlementKey: $resolved['partKey'],
            refundInstallment: $installment,
            skipStripeRefund: ! $isCredit || $skipStripeRefund,
            itemIds: $resolved['itemIds'],
            plannedTaxLines: $plannedTaxLines,
            refundAmount: $resolved['deltaRefund'],
        );

        return [
            'action' => $isCredit ? 'credit' : 'keep',
            'amount' => $isCredit ? $resolved['alreadyRefund'] + $resolved['deltaRefund'] : (int) $installment->paid_amount,
            'number' => $note->number,
        ];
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

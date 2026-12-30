<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Models\User;
use App\Numbering\Actions\AllocateDocumentNumber;
use App\Numbering\Enums\DocumentType;
use App\Payments\Jobs\RenderCreditNoteJob;
use App\Payments\Models\CreditNote;
use App\Payments\Models\CreditNoteRefundAttempt;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Support\PaymentSettings;
use App\Support\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\PermissionException;
use Stripe\StripeClient;
use Throwable;

/**
 * #409. The document for money that already arrived: its own sequence, a
 * reference to the invoice it corrects (§ 31 Abs. 5 UStDV), the same tax
 * rate as the supply it reverses.
 *
 * Stripe refunds run OUTSIDE the DB transaction against a durable
 * CreditNoteRefundAttempt committed first, so a crash or DB failure after
 * Stripe accepted a refund never triggers a second refund on retry (even >24 h
 * later after Stripe's idempotency window expires).
 */
class IssueCreditNote
{
    private const ADVISORY_LOCK_NAMESPACE = 718294;

    public function __construct(
        private readonly AllocateDocumentNumber $allocate,
    ) {}

    public function __invoke(
        Invoice $invoice,
        int $amount,
        string $reason,
        ?User $actor = null,
        ?string $issuedOn = null,
        ?string $intro = null,
        ?string $outro = null,
        ?string $idempotencyKey = null,
        ?string $settlementKey = null,
        ?PaymentInstallment $refundInstallment = null,
        bool $skipStripeRefund = false,
    ): CreditNote {
        if ($invoice->isCancelled() || $invoice->paidAmount() === 0) {
            throw ValidationException::withMessages(['amount' => __('payments.creditNoteNotPaid')]);
        }

        if ($amount < 1) {
            $remaining = $invoice->paidAmount() - (int) $invoice->creditNotes()->sum('amount');

            throw ValidationException::withMessages([
                'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $remaining) / 100]),
            ]);
        }

        $template = DocumentTemplate::query()
            ->current()
            ->ofType(DocumentTemplateType::CreditNote)
            ->orderBy('id')
            ->first();

        $requestToken = filled($idempotencyKey) ? trim($idempotencyKey) : (string) Str::uuid();

        // Session advisory lock serializes parallel clicks per invoice and is
        // released automatically by PostgreSQL if a worker dies mid-Stripe.
        DB::selectOne('select pg_advisory_lock(?, ?)', [self::ADVISORY_LOCK_NAMESPACE, $invoice->id]);

        try {
            return $this->issue(
                $invoice,
                $amount,
                $reason,
                $actor,
                $issuedOn,
                $intro,
                $outro,
                $template,
                $requestToken,
                $settlementKey,
                $refundInstallment,
                $skipStripeRefund,
            );
        } finally {
            DB::selectOne('select pg_advisory_unlock(?, ?)', [self::ADVISORY_LOCK_NAMESPACE, $invoice->id]);
        }
    }

    private function issue(
        Invoice $invoice,
        int $amount,
        string $reason,
        ?User $actor,
        ?string $issuedOn,
        ?string $intro,
        ?string $outro,
        ?DocumentTemplate $template,
        string $requestToken,
        ?string $settlementKey,
        ?PaymentInstallment $refundInstallment,
        bool $skipStripeRefund,
    ): CreditNote {
        $existingCompleted = $this->findCompletedReplay($invoice, $requestToken, $amount, $settlementKey, $refundInstallment);

        if ($existingCompleted !== null) {
            return $existingCompleted;
        }

        $reconciledMatch = $this->reconcilePendingAttempts(
            $invoice,
            $requestToken,
            $amount,
            $reason,
            $actor,
            $issuedOn,
            $intro,
            $outro,
            $template,
            $settlementKey,
            $refundInstallment,
        );

        if ($reconciledMatch !== null) {
            return $reconciledMatch;
        }

        [
            'creditNote' => $completedNote,
            'attempt' => $attempt,
            'isRetry' => $isRetry,
            'hasStripe' => $hasStripe,
            'createdNow' => $createdNow,
        ] = DB::transaction(function () use (
            $invoice,
            $amount,
            $reason,
            $actor,
            $issuedOn,
            $intro,
            $outro,
            $template,
            $requestToken,
            $settlementKey,
            $refundInstallment,
            $skipStripeRefund,
        ): array {
            if ($invoice->case_id !== null) {
                ClientCase::query()->whereKey($invoice->case_id)->lockForUpdate()->first();
            }

            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($settlementKey !== null) {
                $existingBySettlement = CreditNote::query()->where('settlement_key', $settlementKey)->first();

                if ($existingBySettlement !== null) {
                    return [
                        'creditNote' => $existingBySettlement,
                        'attempt' => null,
                        'isRetry' => false,
                        'hasStripe' => false,
                        'createdNow' => false,
                    ];
                }
            }

            $existingAttempt = CreditNoteRefundAttempt::query()
                ->where('request_token', $requestToken)
                ->lockForUpdate()
                ->first();

            if ($existingAttempt !== null) {
                if ($existingAttempt->invoice_id !== $locked->id
                    || (int) $existingAttempt->amount !== $amount
                    || $existingAttempt->refund_installment_id !== $refundInstallment?->id) {
                    throw ValidationException::withMessages([
                        'amount' => $existingAttempt->status === 'pending'
                            ? __('payments.creditNotePendingMismatch', ['amount' => ((int) $existingAttempt->amount) / 100])
                            : __('payments.creditNoteTokenMismatch'),
                    ]);
                }

                if ($existingAttempt->status === 'completed' && $existingAttempt->credit_note_id !== null) {
                    $existingNote = CreditNote::query()->find($existingAttempt->credit_note_id);

                    if ($existingNote !== null) {
                        return [
                            'creditNote' => $existingNote,
                            'attempt' => null,
                            'isRetry' => false,
                            'hasStripe' => false,
                            'createdNow' => false,
                        ];
                    }
                }

                return [
                    'creditNote' => null,
                    'attempt' => $existingAttempt,
                    'isRetry' => true,
                    'hasStripe' => true,
                    'createdNow' => false,
                ];
            }

            $installments = $locked->installments()->with(['stripeCheckoutSettlements', 'plan.case'])->orderBy('id')->lockForUpdate()->get();
            $hasFrozenVat = $locked->vat_mode !== null || (is_array($locked->tax_lines) && $locked->tax_lines !== []);

            if (! $hasFrozenVat && $installments->contains(fn (PaymentInstallment $row) => $row->hasUnclearQuote())) {
                throw ValidationException::withMessages(['amount' => __('payments.unclearQuoteNotIssuable')]);
            }

            $otherPendingAttempts = CreditNoteRefundAttempt::query()
                ->where('invoice_id', $locked->id)
                ->where('status', 'pending')
                ->where('request_token', '!=', $requestToken)
                ->lockForUpdate()
                ->get();

            $reservedOnInvoice = (int) $otherPendingAttempts->sum('amount');
            $remaining = (int) $installments->sum('paid_amount') - (int) $locked->creditNotes()->sum('amount') - $reservedOnInvoice;

            if ($amount > $remaining) {
                throw ValidationException::withMessages([
                    'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $remaining) / 100]),
                ]);
            }

            $stripeRefundSkipped = $skipStripeRefund
                && $installments->contains(fn (PaymentInstallment $row) => $row->isStripeCheckoutSettled());

            [$steps, $hasStripe] = $skipStripeRefund
                ? [[], false]
                : $this->planSteps(
                    $installments,
                    $refundInstallment,
                    $amount,
                    $requestToken,
                    $otherPendingAttempts,
                );

            if ($steps === []) {
                $note = $this->createCreditNote(
                    $locked,
                    $amount,
                    $reason,
                    $actor,
                    $issuedOn,
                    $intro,
                    $outro,
                    $template,
                    $settlementKey,
                    refundIds: [],
                    refundedAmount: 0,
                    hasStripe: $hasStripe,
                    stripeRefundSkipped: $stripeRefundSkipped,
                );

                CreditNoteRefundAttempt::query()->create([
                    'request_token' => $requestToken,
                    'invoice_id' => $locked->id,
                    'credit_note_id' => $note->id,
                    'refund_installment_id' => $refundInstallment?->id,
                    'amount' => $amount,
                    'status' => 'completed',
                    'steps' => [],
                ]);

                return [
                    'creditNote' => $note,
                    'attempt' => null,
                    'isRetry' => false,
                    'hasStripe' => $hasStripe,
                    'createdNow' => true,
                ];
            }

            foreach ($steps as $planned) {
                if (PaymentSettings::stripeSecretKeyForSession($planned['session_id'] ?? null) === null) {
                    throw ValidationException::withMessages(['amount' => __('payments.creditNoteStripeModeMismatch')]);
                }
            }

            $attempt = CreditNoteRefundAttempt::query()->create([
                'request_token' => $requestToken,
                'invoice_id' => $locked->id,
                'refund_installment_id' => $refundInstallment?->id,
                'amount' => $amount,
                'status' => 'pending',
                'steps' => $steps,
            ]);

            return [
                'creditNote' => null,
                'attempt' => $attempt,
                'isRetry' => false,
                'hasStripe' => true,
                'createdNow' => false,
            ];
        }, 3);

        if ($completedNote !== null) {
            if ($createdNow) {
                RenderCreditNoteJob::dispatch($completedNote);
            }

            return $completedNote;
        }

        // Phase 2: Stripe calls run OUTSIDE any DB transaction so each confirmed
        // refund ID is persisted immediately and survives any later failure.
        $steps = $this->executeStripeSteps(
            $invoice,
            $attempt,
            $isRetry,
            $reason,
            $actor,
            $issuedOn,
            $intro,
            $outro,
            $template,
            $settlementKey,
        );

        // Phase 3: Finalize CreditNote, allocate number, and increment settlement
        // refunded_amount atomically once every Stripe refund step succeeded.
        return $this->finalizeAttempt(
            $invoice,
            $attempt,
            $steps,
            $amount,
            $reason,
            $actor,
            $issuedOn,
            $intro,
            $outro,
            $template,
            $settlementKey,
            $hasStripe,
        );
    }

    private function findCompletedReplay(
        Invoice $invoice,
        string $requestToken,
        int $amount,
        ?string $settlementKey,
        ?PaymentInstallment $refundInstallment,
    ): ?CreditNote {
        if ($settlementKey !== null) {
            $existingBySettlement = CreditNote::query()->where('settlement_key', $settlementKey)->first();

            if ($existingBySettlement !== null) {
                return $existingBySettlement;
            }
        }

        $existingAttempt = CreditNoteRefundAttempt::query()
            ->where('request_token', $requestToken)
            ->where('status', 'completed')
            ->first();

        if ($existingAttempt === null) {
            return null;
        }

        if ($existingAttempt->invoice_id !== $invoice->id
            || (int) $existingAttempt->amount !== $amount
            || $existingAttempt->refund_installment_id !== $refundInstallment?->id) {
            throw ValidationException::withMessages(['amount' => __('payments.creditNoteTokenMismatch')]);
        }

        return $existingAttempt->credit_note_id === null
            ? null
            : CreditNote::query()->find($existingAttempt->credit_note_id);
    }

    private function reconcilePendingAttempts(
        Invoice $invoice,
        string $requestToken,
        int $amount,
        string $reason,
        ?User $actor,
        ?string $issuedOn,
        ?string $intro,
        ?string $outro,
        ?DocumentTemplate $template,
        ?string $settlementKey,
        ?PaymentInstallment $refundInstallment,
    ): ?CreditNote {
        $pendingAttempts = CreditNoteRefundAttempt::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', 'pending')
            ->orderBy('id')
            ->get();

        if ($pendingAttempts->isEmpty()) {
            return null;
        }

        /** @var array<string, StripeClient> $clients */
        $clients = [];
        $matchedNote = null;

        foreach ($pendingAttempts as $pending) {
            $steps = $pending->steps ?? [];
            $stepsChanged = false;

            foreach ($steps as $index => $step) {
                if (($step['status'] ?? 'pending') === 'succeeded' && filled($step['stripe_refund_id'] ?? null)) {
                    continue;
                }

                $client = $this->stripeClientForStep($step, $clients);

                $existingRefundId = $this->findExistingStripeRefund($client, $step['payment_intent_id'], $step['step_key']);

                if ($existingRefundId !== null) {
                    $steps[$index]['status'] = 'succeeded';
                    $steps[$index]['stripe_refund_id'] = $existingRefundId;
                    $stepsChanged = true;
                }
            }

            if ($stepsChanged) {
                $pending->forceFill(['steps' => $steps])->save();
            }

            $succeededSteps = array_values(array_filter(
                $steps,
                fn (array $row): bool => ($row['status'] ?? 'pending') === 'succeeded' && filled($row['stripe_refund_id'] ?? null),
            ));
            $hasPendingSteps = count($succeededSteps) < count($steps);
            $sameToken = $pending->request_token === $requestToken;
            $sameRequest = $sameToken
                && (int) $pending->amount === $amount
                && $pending->refund_installment_id === $refundInstallment?->id;

            if ($succeededSteps === []) {
                $pending->delete();

                continue;
            }

            if (! $hasPendingSteps) {
                if ($sameRequest) {
                    $matchedNote = $this->finalizeAttempt(
                        $invoice,
                        $pending,
                        $steps,
                        $amount,
                        $reason,
                        $actor,
                        $issuedOn,
                        $intro,
                        $outro,
                        $template,
                        $settlementKey,
                        hasStripe: true,
                    );

                    continue;
                }

                $isSettle = str_starts_with($pending->request_token, 'settle:');
                $this->finalizeAttempt(
                    $invoice,
                    $pending,
                    $steps,
                    (int) $pending->amount,
                    $isSettle ? __('payments.settleCreditReason') : __('payments.creditNoteReconciledReason'),
                    actor: null,
                    issuedOn: null,
                    intro: null,
                    outro: null,
                    template: $template,
                    settlementKey: $isSettle ? $pending->request_token : null,
                    hasStripe: true,
                );

                if ($sameToken) {
                    throw ValidationException::withMessages(['amount' => __('payments.creditNoteTokenMismatch')]);
                }

                continue;
            }

            if ($sameRequest) {
                continue;
            }

            $succeededAmount = array_sum(array_map(fn (array $row): int => (int) $row['amount'], $succeededSteps));
            $isSettle = str_starts_with($pending->request_token, 'settle:');
            $partialNote = $this->finalizeAttempt(
                $invoice,
                $pending,
                $succeededSteps,
                $succeededAmount,
                $isSettle ? __('payments.settleCreditReason') : __('payments.creditNoteReconciledReason'),
                actor: null,
                issuedOn: null,
                intro: null,
                outro: null,
                template: $template,
                settlementKey: $isSettle ? $pending->request_token : null,
                hasStripe: true,
            );

            if ($sameToken) {
                if ($amount === $succeededAmount && $pending->refund_installment_id === $refundInstallment?->id) {
                    $matchedNote = $partialNote;

                    continue;
                }

                throw ValidationException::withMessages(['amount' => __('payments.creditNoteTokenMismatch')]);
            }
        }

        return $matchedNote;
    }

    /**
     * @param  list<array{settlement_id: int, payment_intent_id: string, amount: int, step_key: string, status: string, stripe_refund_id: ?string}>  $steps
     */
    private function finalizeAttempt(
        Invoice $invoice,
        CreditNoteRefundAttempt $attempt,
        array $steps,
        int $amount,
        string $reason,
        ?User $actor,
        ?string $issuedOn,
        ?string $intro,
        ?string $outro,
        ?DocumentTemplate $template,
        ?string $settlementKey,
        bool $hasStripe,
    ): CreditNote {
        [$creditNote, $createdNow] = DB::transaction(function () use (
            $invoice,
            $attempt,
            $steps,
            $amount,
            $reason,
            $actor,
            $issuedOn,
            $intro,
            $outro,
            $template,
            $settlementKey,
            $hasStripe,
        ): array {
            if ($invoice->case_id !== null) {
                ClientCase::query()->whereKey($invoice->case_id)->lockForUpdate()->first();
            }

            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $lockedAttempt = CreditNoteRefundAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();

            if ($lockedAttempt->status === 'completed' && $lockedAttempt->credit_note_id !== null) {
                return [CreditNote::query()->findOrFail($lockedAttempt->credit_note_id), false];
            }

            $ids = [];
            $refunded = 0;

            foreach ($steps as $step) {
                $settlement = StripeCheckoutSettlement::query()
                    ->whereKey($step['settlement_id'])
                    ->lockForUpdate()
                    ->first();

                if ($settlement !== null) {
                    $settlement->increment('refunded_amount', (int) $step['amount']);
                }

                $ids[] = (string) $step['stripe_refund_id'];
                $refunded += (int) $step['amount'];
            }

            $creditNote = $this->createCreditNote(
                $locked,
                $amount,
                $reason,
                $actor,
                $issuedOn,
                $intro,
                $outro,
                $template,
                $settlementKey,
                refundIds: $ids,
                refundedAmount: $refunded,
                hasStripe: $hasStripe,
            );

            $lockedAttempt->forceFill([
                'status' => 'completed',
                'amount' => $amount,
                'credit_note_id' => $creditNote->id,
                'steps' => $steps,
            ])->save();

            return [$creditNote, true];
        }, 3);

        if ($createdNow) {
            RenderCreditNoteJob::dispatch($creditNote);
        }

        return $creditNote;
    }

    /**
     * @param  list<string>  $refundIds
     */
    private function createCreditNote(
        Invoice $locked,
        int $amount,
        string $reason,
        ?User $actor,
        ?string $issuedOn,
        ?string $intro,
        ?string $outro,
        ?DocumentTemplate $template,
        ?string $settlementKey,
        array $refundIds,
        int $refundedAmount,
        bool $hasStripe,
        bool $stripeRefundSkipped = false,
    ): CreditNote {
        $number = ($this->allocate)(documentType: DocumentType::CreditNote)['number'];

        $creditNote = $locked->creditNotes()->create([
            'number' => $number,
            'issued_at' => $issuedOn === null ? now() : now()->setDateFrom($issuedOn),
            'amount' => $amount,
            'reason' => $reason,
            'intro' => $intro,
            'outro' => $outro,
            'template_id' => $template?->id,
            'stripe_refund_id' => $refundIds !== [] ? implode(',', $refundIds) : null,
            'settlement_key' => $settlementKey,
            'stripe_refund_skipped_at' => $stripeRefundSkipped ? now() : null,
            'stripe_refund_skipped_by' => $stripeRefundSkipped ? $actor?->id : null,
        ]);

        AuditLogger::record(
            event: 'payments.credit_note.issued',
            actor: $actor,
            context: array_filter([
                'number' => $number,
                'invoice_number' => $locked->number,
                'amount' => $amount,
                'reason' => $reason,
                'stripe_refunded' => $hasStripe ? $refundedAmount : null,
                'stripe_refund_skipped' => $stripeRefundSkipped ? true : null,
            ], fn (mixed $value) => $value !== null),
            subject: $creditNote->public_id,
            projectId: $locked->case_id,
        );

        return $creditNote;
    }

    /**
     * Plans up to $amount across every applied Stripe Checkout settlement on
     * the target installment(s) that still has unrefunded, unreserved balance.
     *
     * @param  Collection<int, PaymentInstallment>  $installments
     * @param  Collection<int, CreditNoteRefundAttempt>  $otherPendingAttempts
     * @return array{0: list<array{settlement_id: int, payment_intent_id: string, amount: int, step_key: string, status: string, stripe_refund_id: ?string}>, 1: bool}
     */
    private function planSteps(
        Collection $installments,
        ?PaymentInstallment $refundInstallment,
        int $amount,
        string $requestToken,
        Collection $otherPendingAttempts,
    ): array {
        $targets = $refundInstallment !== null
            ? collect([$installments->firstWhere('id', $refundInstallment->id)])->filter()
            : $installments;

        $targets = $targets->filter(fn (PaymentInstallment $row) => $row->isStripeCheckoutSettled())->keyBy('id');

        if ($targets->isEmpty()) {
            return [[], false];
        }

        $reservedBySettlement = [];

        foreach ($otherPendingAttempts as $pending) {
            foreach ($pending->steps ?? [] as $step) {
                $sid = (int) ($step['settlement_id'] ?? 0);
                $reservedBySettlement[$sid] = ($reservedBySettlement[$sid] ?? 0) + (int) ($step['amount'] ?? 0);
            }
        }

        $settlements = StripeCheckoutSettlement::query()
            ->whereIn('payment_installment_id', $targets->keys()->all())
            ->where('applied', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $raw = [];
        $remaining = $amount;

        foreach ($settlements as $settlement) {
            if ($remaining <= 0) {
                break;
            }

            $installment = $targets->get($settlement->payment_installment_id);
            $cap = (int) ($settlement->amount ?? $installment?->paid_amount ?? 0);
            $available = max(0, $cap - (int) $settlement->refunded_amount - ($reservedBySettlement[$settlement->id] ?? 0));

            if ($available <= 0) {
                continue;
            }

            $intent = $settlement->payment_intent_id ?: $installment?->payment_reference;

            if (! is_string($intent) || $intent === '') {
                throw ValidationException::withMessages(['amount' => __('payments.creditNoteNoStripePayment')]);
            }

            $chunk = min($remaining, $available);
            $raw[] = [
                'settlement_id' => $settlement->id,
                'session_id' => $settlement->session_id,
                'payment_intent_id' => $intent,
                'amount' => $chunk,
            ];
            $remaining -= $chunk;
        }

        if ($raw === []) {
            return [[], true];
        }

        $steps = [];

        foreach ($raw as $entry) {
            $stepKey = count($raw) === 1 ? $requestToken : "{$requestToken}:{$entry['settlement_id']}";
            $steps[] = [
                'settlement_id' => $entry['settlement_id'],
                'session_id' => $entry['session_id'],
                'payment_intent_id' => $entry['payment_intent_id'],
                'amount' => $entry['amount'],
                'step_key' => $stepKey,
                'status' => 'pending',
                'stripe_refund_id' => null,
            ];
        }

        return [$steps, true];
    }

    /**
     * @return list<array{settlement_id: int, payment_intent_id: string, amount: int, step_key: string, status: string, stripe_refund_id: ?string}>
     */
    private function executeStripeSteps(
        Invoice $invoice,
        CreditNoteRefundAttempt $attempt,
        bool $isRetry,
        string $reason,
        ?User $actor,
        ?string $issuedOn,
        ?string $intro,
        ?string $outro,
        ?DocumentTemplate $template,
        ?string $settlementKey,
    ): array {
        $steps = $attempt->steps ?? [];
        $hasPending = false;

        foreach ($steps as $step) {
            if (($step['status'] ?? 'pending') !== 'succeeded' || ! filled($step['stripe_refund_id'] ?? null)) {
                $hasPending = true;
                break;
            }
        }

        if (! $hasPending) {
            return $steps;
        }

        /** @var array<string, StripeClient> $clients */
        $clients = [];

        foreach ($steps as $index => $step) {
            if (($step['status'] ?? 'pending') === 'succeeded' && filled($step['stripe_refund_id'] ?? null)) {
                continue;
            }

            $client = $this->stripeClientForStep($step, $clients);

            if ($isRetry) {
                $existingRefundId = $this->findExistingStripeRefund($client, $step['payment_intent_id'], $step['step_key']);

                if ($existingRefundId !== null) {
                    $steps[$index]['status'] = 'succeeded';
                    $steps[$index]['stripe_refund_id'] = $existingRefundId;
                    $attempt->forceFill(['steps' => $steps])->save();

                    continue;
                }
            }

            try {
                $refund = $client->refunds->create([
                    'payment_intent' => $step['payment_intent_id'],
                    'amount' => $step['amount'],
                    'metadata' => ['auri_refund_key' => $step['step_key']],
                ], [
                    'idempotency_key' => $step['step_key'],
                ]);
            } catch (CardException|InvalidRequestException|AuthenticationException|PermissionException $e) {
                $succeededSteps = array_values(array_filter(
                    $steps,
                    fn (array $row): bool => ($row['status'] ?? 'pending') === 'succeeded' && filled($row['stripe_refund_id'] ?? null),
                ));

                if ($succeededSteps === []) {
                    $attempt->delete();

                    if ($e instanceof InvalidRequestException && $e->getStripeCode() === 'charge_already_refunded') {
                        throw ValidationException::withMessages([
                            'amount' => __('payments.creditNoteAlreadyRefundedAtStripe'),
                        ]);
                    }

                    if ($e instanceof InvalidRequestException || $e instanceof AuthenticationException || $e instanceof PermissionException) {
                        report($e);

                        throw ValidationException::withMessages([
                            'amount' => __('payments.creditNoteStripeFailed'),
                        ]);
                    }

                    throw $e;
                }

                $succeededAmount = array_sum(array_map(fn (array $row): int => (int) $row['amount'], $succeededSteps));
                $partialNote = $this->finalizeAttempt(
                    $invoice,
                    $attempt,
                    $succeededSteps,
                    $succeededAmount,
                    $reason,
                    $actor,
                    $issuedOn,
                    $intro,
                    $outro,
                    $template,
                    $settlementKey,
                    hasStripe: true,
                );

                throw ValidationException::withMessages([
                    'amount' => __('payments.creditNotePartialRefunded', [
                        'amount' => $succeededAmount / 100,
                        'number' => $partialNote->number,
                    ]),
                ]);
            }

            $steps[$index]['status'] = 'succeeded';
            $steps[$index]['stripe_refund_id'] = $refund->id;
            $attempt->forceFill(['steps' => $steps])->save();
        }

        return $steps;
    }

    /**
     * @param  array<string, mixed>  $step
     * @param  array<string, StripeClient>  $clients
     */
    private function stripeClientForStep(array $step, array &$clients): StripeClient
    {
        $sessionId = is_string($step['session_id'] ?? null)
            ? $step['session_id']
            : (isset($step['settlement_id'])
                ? StripeCheckoutSettlement::query()->whereKey((int) $step['settlement_id'])->value('session_id')
                : null);

        $secret = PaymentSettings::stripeSecretKeyForSession(is_string($sessionId) ? $sessionId : null);

        if ($secret === null) {
            throw ValidationException::withMessages(['amount' => __('payments.creditNoteStripeModeMismatch')]);
        }

        return $clients[$secret] ??= new StripeClient($secret);
    }

    private function findExistingStripeRefund(StripeClient $client, string $paymentIntentId, string $stepKey): ?string
    {
        $startingAfter = null;

        try {
            while (true) {
                $params = ['payment_intent' => $paymentIntentId, 'limit' => 100];

                if ($startingAfter !== null) {
                    $params['starting_after'] = $startingAfter;
                }

                $page = $client->refunds->all($params);
                $items = $page->data ?? [];

                foreach ($items as $refund) {
                    $key = $refund->metadata['auri_refund_key'] ?? null;

                    if ($key === $stepKey && ! in_array($refund->status ?? null, ['failed', 'canceled'], true)) {
                        return (string) $refund->id;
                    }
                }

                if (! ($page->has_more ?? false) || $items === []) {
                    return null;
                }

                $lastId = (string) end($items)->id;

                if ($lastId === '' || $lastId === $startingAfter) {
                    return null;
                }

                $startingAfter = $lastId;
            }
        } catch (Throwable $e) {
            report($e);

            throw ValidationException::withMessages(['amount' => __('payments.creditNoteRefundReconcileFailed')]);
        }
    }
}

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
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Support\PaymentSettings;
use App\Support\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Stripe\StripeClient;

/**
 * #409. The document for money that already arrived: its own sequence, a
 * reference to the invoice it corrects (§ 31 Abs. 5 UStDV), the same tax
 * rate as the supply it reverses.
 *
 * Only once money arrived. An unpaid invoice is retired by CancelInvoice
 * (#408) instead — there is nothing to give back, and issuing a Gutschrift
 * for it would book a refund that never happened.
 *
 * Partial by design, and several per invoice: crediting one line of a shoot
 * that was half delivered is the normal case, so the cap is the amount paid
 * less every Gutschrift already written against it.
 *
 * The Stripe refund runs INSIDE the transaction that writes the row, so a
 * refused refund leaves no document claiming money went back. The number is
 * drawn in the same transaction, so a refused refund also burns no number.
 */
class IssueCreditNote
{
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
    ): CreditNote {
        if ($invoice->isCancelled() || $invoice->paidAmount() === 0) {
            throw ValidationException::withMessages(['amount' => __('payments.creditNoteNotPaid')]);
        }

        if ($settlementKey === null) {
            $remaining = $invoice->paidAmount() - (int) $invoice->creditNotes()->sum('amount');

            if ($amount < 1 || $amount > $remaining) {
                throw ValidationException::withMessages([
                    'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $remaining) / 100]),
                ]);
            }
        } elseif ($amount < 1) {
            throw ValidationException::withMessages([
                'amount' => __('payments.creditNoteTooLarge', ['amount' => 0]),
            ]);
        }

        $template = DocumentTemplate::query()
            ->current()
            ->ofType(DocumentTemplateType::CreditNote)
            ->orderBy('id')
            ->first();

        $creditNote = DB::transaction(function () use ($invoice, $amount, $reason, $issuedOn, $intro, $outro, $template, $actor, $idempotencyKey, $settlementKey, $refundInstallment) {
            if ($invoice->case_id !== null) {
                ClientCase::query()->whereKey($invoice->case_id)->lockForUpdate()->first();
            }

            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($settlementKey !== null) {
                $existing = CreditNote::query()->where('settlement_key', $settlementKey)->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            $installments = $locked->installments()->with(['stripeCheckoutSettlements', 'plan.case'])->orderBy('id')->lockForUpdate()->get();
            $hasFrozenVat = $locked->vat_mode !== null || (is_array($locked->tax_lines) && $locked->tax_lines !== []);

            if (! $hasFrozenVat && $installments->contains(fn (PaymentInstallment $row) => $row->hasUnclearQuote())) {
                throw ValidationException::withMessages(['amount' => __('payments.unclearQuoteNotIssuable')]);
            }

            $remaining = (int) $installments->sum('paid_amount') - (int) $locked->creditNotes()->sum('amount');

            if ($amount > $remaining) {
                throw ValidationException::withMessages([
                    'amount' => __('payments.creditNoteTooLarge', ['amount' => max(0, $remaining) / 100]),
                ]);
            }

            $number = ($this->allocate)(documentType: DocumentType::CreditNote)['number'];

            $creditNote = $locked->creditNotes()->create([
                'number' => $number,
                'issued_at' => $issuedOn === null ? now() : now()->setDateFrom($issuedOn),
                'amount' => $amount,
                'reason' => $reason,
                'intro' => $intro,
                'outro' => $outro,
                'template_id' => $template?->id,
                'settlement_key' => $settlementKey,
            ]);

            $refundResult = $this->refundSettlements($installments, $refundInstallment, $creditNote, $amount, $idempotencyKey);

            if ($refundResult['ids'] !== []) {
                $creditNote->update(['stripe_refund_id' => implode(',', $refundResult['ids'])]);
            }

            AuditLogger::record(
                event: 'payments.credit_note.issued',
                actor: $actor,
                context: array_filter([
                    'number' => $number,
                    'invoice_number' => $locked->number,
                    'amount' => $amount,
                    'reason' => $reason,
                    'stripe_refunded' => $refundResult['hasStripe'] ? $refundResult['refunded'] : null,
                ], fn (mixed $value) => $value !== null),
                subject: $creditNote->public_id,
                projectId: $locked->case_id,
            );

            return $creditNote;
        }, 3);

        if ($template !== null) {
            RenderCreditNoteJob::dispatch($creditNote);
        }

        return $creditNote;
    }

    /**
     * Refunds up to $amount across every applied Stripe Checkout settlement on
     * the target installment(s) that still has unrefunded balance, so split
     * Stripe payments and mixed Stripe+transfer rates never over-refund one PI.
     *
     * @param  Collection<int, PaymentInstallment>  $installments
     * @return array{ids: list<string>, refunded: int, hasStripe: bool}
     */
    private function refundSettlements(
        Collection $installments,
        ?PaymentInstallment $refundInstallment,
        CreditNote $creditNote,
        int $amount,
        ?string $idempotencyKey = null,
    ): array {
        $targets = $refundInstallment !== null
            ? collect([$installments->firstWhere('id', $refundInstallment->id)])->filter()
            : $installments;

        $targets = $targets->filter(fn (PaymentInstallment $row) => $row->isStripeCheckoutSettled())->keyBy('id');

        if ($targets->isEmpty()) {
            return ['ids' => [], 'refunded' => 0, 'hasStripe' => false];
        }

        $settlements = StripeCheckoutSettlement::query()
            ->whereIn('payment_installment_id', $targets->keys()->all())
            ->where('applied', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $plan = [];
        $remaining = $amount;

        foreach ($settlements as $settlement) {
            if ($remaining <= 0) {
                break;
            }

            $installment = $targets->get($settlement->payment_installment_id);
            $cap = (int) ($settlement->amount ?? $installment?->paid_amount ?? 0);
            $available = max(0, $cap - (int) $settlement->refunded_amount);

            if ($available <= 0) {
                continue;
            }

            $intent = $settlement->payment_intent_id ?: $installment?->payment_reference;

            if (! is_string($intent) || $intent === '') {
                throw ValidationException::withMessages(['amount' => __('payments.creditNoteNoStripePayment')]);
            }

            $chunk = min($remaining, $available);
            $plan[] = ['settlement' => $settlement, 'intent' => $intent, 'amount' => $chunk];
            $remaining -= $chunk;
        }

        if ($plan === []) {
            return ['ids' => [], 'refunded' => 0, 'hasStripe' => true];
        }

        $client = new StripeClient(PaymentSettings::activeStripeSecretKey());
        $baseKey = $idempotencyKey ?? $creditNote->public_id;
        $ids = [];
        $refunded = 0;

        foreach ($plan as $step) {
            $stepKey = count($plan) === 1 ? $baseKey : "{$baseKey}:{$step['settlement']->id}";
            $refund = $client->refunds->create([
                'payment_intent' => $step['intent'],
                'amount' => $step['amount'],
            ], [
                'idempotency_key' => $stepKey,
            ]);

            $step['settlement']->increment('refunded_amount', $step['amount']);
            $ids[] = $refund->id;
            $refunded += $step['amount'];
        }

        return ['ids' => $ids, 'refunded' => $refunded, 'hasStripe' => true];
    }
}

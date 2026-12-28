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
use App\Payments\Support\PaymentSettings;
use App\Support\AuditLogger;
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

            $stripe = ($refundInstallment === null ? null : $installments->firstWhere('id', $refundInstallment->id))
                ?? $installments->first(fn (PaymentInstallment $row) => $row->isStripeCheckoutSettled());

            if ($stripe?->isStripeCheckoutSettled()) {
                $creditNote->update(['stripe_refund_id' => $this->refund($stripe, $creditNote, $amount, $idempotencyKey)]);
            }

            AuditLogger::record(
                event: 'payments.credit_note.issued',
                actor: $actor,
                context: [
                    'number' => $number,
                    'invoice_number' => $locked->number,
                    'amount' => $amount,
                    'reason' => $reason,
                ],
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
     * MarkInstallmentPaid stored the PaymentIntent id as the installment's
     * payment_reference (ConfirmInstallmentCheckoutSession passes it), which
     * is the only handle Stripe needs to refund against.
     *
     * ponytail: the idempotency key is the credit note's own public_id, so a
     * retried request cannot double-refund. A refund that succeeds and whose
     * transaction then fails to commit is still refunded with no row naming
     * it — reconcile against Stripe if that ever shows up. An invoice carrying
     * several Stripe-paid rates refunds against the first; Stripe refuses an
     * amount larger than that one payment.
     */
    private function refund(PaymentInstallment $installment, CreditNote $creditNote, int $amount, ?string $idempotencyKey = null): string
    {
        $intent = $installment->stripeCheckoutSettlements->firstWhere('applied', true)?->payment_intent_id
            ?: $installment->payment_reference;

        if (! is_string($intent) || $intent === '') {
            throw ValidationException::withMessages(['amount' => __('payments.creditNoteNoStripePayment')]);
        }

        $refund = (new StripeClient(PaymentSettings::activeStripeSecretKey()))->refunds->create([
            'payment_intent' => $intent,
            'amount' => $amount,
        ], [
            'idempotency_key' => $idempotencyKey ?? $creditNote->public_id,
        ]);

        return $refund->id;
    }
}

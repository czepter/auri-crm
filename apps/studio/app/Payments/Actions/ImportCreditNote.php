<?php

namespace App\Payments\Actions;

use App\Documents\Actions\AttachOriginalFile;
use App\Models\User;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\CreditNoteNumberTaken;
use App\Payments\Support\ImportedInvoiceWriter;
use App\Quotes\Support\ImportedTotals;
use App\Support\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records a credit note a previous system issued against an imported invoice.
 * It draws no number, renders nothing, refunds nothing and sends nothing.
 *
 * Safe to repeat: the same number, invoice, day and amount returns the
 * existing credit note, anything else is CreditNoteNumberTaken. The credit
 * note is new when `wasRecentlyCreated` says so.
 */
class ImportCreditNote
{
    public function __construct(private readonly AttachOriginalFile $attach) {}

    /** @param  array<string, mixed>  $data  validated request, see CreditNoteImportController::rules() */
    public function __invoke(Invoice $invoice, array $data, ?UploadedFile $file, ?User $actor = null): CreditNote
    {
        return DB::transaction(function () use ($invoice, $data, $file, $actor) {
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

            abort_unless($locked->isImported(), 404);
            self::refuseCancelled($locked);

            $existing = CreditNote::query()->imported()->where('number', $data['number'])->first();

            if ($existing !== null) {
                return $this->repeat($existing, $locked, $data, $file);
            }

            self::refuseAboveTotal($locked, (int) $data['amount']);

            $note = new CreditNote;
            $note->forceFill([
                'invoice_id' => $locked->id,
                'number' => $data['number'],
                'issued_at' => ImportedInvoiceWriter::noon($data['issued_on']),
                'amount' => (int) $data['amount'],
                'reason' => $data['reason'] ?? '',
                'imported_at' => now(),
            ]);

            try {
                // Own savepoint: Postgres refuses every later statement of the outer transaction after a unique violation.
                DB::transaction(fn () => $note->save());
            } catch (UniqueConstraintViolationException) {
                return $this->repeat(CreditNote::query()->imported()->where('number', $data['number'])->firstOrFail(), $locked, $data, $file);
            }

            if ($file !== null) {
                ($this->attach)($note, $file);
            }

            AuditLogger::record(
                event: 'payments.credit_note.imported',
                actor: $actor,
                context: ['number' => $note->number, 'invoice_number' => $locked->number, 'issued_on' => $data['issued_on'], 'amount' => (int) $data['amount']],
                subject: $note->public_id,
                projectId: $locked->case_id,
            );

            return $note->refresh();
        });
    }

    /** All credit notes of the invoice together stay at or below its total; $without is a note about to change. */
    public static function refuseAboveTotal(Invoice $invoice, int $amount, int $without = 0): void
    {
        $invoice->load('installments');
        $rest = $invoice->amount() - (int) $invoice->creditNotes()->sum('amount') + $without;

        if ($amount > $rest) {
            throw ValidationException::withMessages(['amount' => __('payments.importCreditNoteTooHigh', ['amount' => ImportedTotals::euros(max(0, $rest))])]);
        }
    }

    /**
     * Deleting or shrinking an imported credit note can leave rows marked Paid
     * solely on the strength of that credit. Reopen any Paid row whose unpaid
     * gap is no longer covered by remaining credit notes so DB status, openAmount,
     * forecasts and RecordInvoicePayment stay consistent.
     */
    public static function reconcilePaidInstallments(Invoice $invoice): void
    {
        $creditLeft = (int) $invoice->creditNotes()->sum('amount');

        $paidRows = PaymentInstallment::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', PaymentInstallmentStatus::Paid)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
            ->values();

        foreach ($paidRows as $row) {
            $unpaid = max(0, (int) $row->amount - $row->effectivePaidAmount());

            if ($unpaid === 0) {
                continue;
            }

            if ($creditLeft >= $unpaid) {
                $creditLeft -= $unpaid;

                continue;
            }

            $row->update([
                'status' => (int) $row->paid_amount > 0
                    ? PaymentInstallmentStatus::Partial
                    : PaymentInstallmentStatus::Invoiced,
            ]);
        }

        $invoice->unsetRelation('installments');
    }

    public static function refuseCancelled(Invoice $invoice): void
    {
        if ($invoice->isCancelled()) {
            throw ValidationException::withMessages(['invoice' => __('payments.importCreditNoteCancelled')]);
        }
    }

    /** @param  array<string, mixed>  $data */
    private function repeat(CreditNote $existing, Invoice $invoice, array $data, ?UploadedFile $file): CreditNote
    {
        if ($existing->invoice_id !== $invoice->id
            || $existing->issued_at->utc()->format('Y-m-d') !== $data['issued_on']
            || (int) $existing->amount !== (int) $data['amount']) {
            throw new CreditNoteNumberTaken($existing);
        }

        if ($file !== null && ! $existing->hasFile()) {
            ($this->attach)($existing, $file);
        }

        return $existing;
    }
}

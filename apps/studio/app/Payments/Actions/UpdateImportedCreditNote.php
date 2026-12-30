<?php

namespace App\Payments\Actions;

use App\Documents\Actions\AttachOriginalFile;
use App\Models\User;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Support\CreditNoteNumberTaken;
use App\Payments\Support\ImportedInvoiceWriter;
use App\Support\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Replaces number, date, amount and reason of an imported credit note, and its file when one comes along. */
class UpdateImportedCreditNote
{
    public function __construct(private readonly AttachOriginalFile $attach) {}

    /** @param  array<string, mixed>  $data  validated request, see CreditNoteImportController::rules() */
    public function __invoke(CreditNote $note, array $data, ?UploadedFile $file, ?User $actor = null): CreditNote
    {
        return DB::transaction(function () use ($note, $data, $file, $actor) {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($note->invoice_id);
            $locked = CreditNote::query()->lockForUpdate()->findOrFail($note->id);

            abort_unless($locked->isImported(), 404);
            ImportCreditNote::refuseCancelled($invoice);
            ImportCreditNote::refuseAboveTotal($invoice, (int) $data['amount'], (int) $locked->amount);

            $before = self::figures($locked);

            $locked->forceFill([
                'number' => $data['number'],
                'issued_at' => ImportedInvoiceWriter::noon($data['issued_on']),
                'amount' => (int) $data['amount'],
                'reason' => $data['reason'] ?? '',
            ]);

            try {
                // Own savepoint, see ImportCreditNote.
                DB::transaction(fn () => $locked->save());
            } catch (UniqueConstraintViolationException) {
                throw new CreditNoteNumberTaken(CreditNote::query()->imported()->where('number', $data['number'])->firstOrFail());
            }

            ImportCreditNote::reconcilePaidInstallments($invoice);

            if ($file !== null) {
                ($this->attach)($locked, $file, replace: true);
            }

            AuditLogger::record(
                event: 'payments.credit_note.import_updated',
                actor: $actor,
                context: ['from' => $before, 'to' => self::figures($locked)],
                subject: $locked->public_id,
                projectId: $invoice->case_id,
            );

            return $locked->refresh();
        });
    }

    /** @return array{number: string, issued_on: string, amount: int} */
    private static function figures(CreditNote $note): array
    {
        return ['number' => $note->number, 'issued_on' => $note->issued_at->utc()->format('Y-m-d'), 'amount' => (int) $note->amount];
    }
}

<?php

namespace App\Payments\Actions;

use App\Documents\Jobs\PurgeDocumentObjects;
use App\Models\User;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

/** Deletes an imported credit note with its file. Own credit notes are issued documents and answer 404. */
class DeleteImportedCreditNote
{
    public function __invoke(CreditNote $note, ?User $actor = null): void
    {
        DB::transaction(function () use ($note, $actor) {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($note->invoice_id);
            $locked = CreditNote::query()->lockForUpdate()->findOrFail($note->id);

            abort_unless($locked->isImported(), 404);

            $path = $locked->file_path;
            $locked->delete();
            ImportCreditNote::reconcilePaidInstallments($invoice);

            if ($path !== null) {
                PurgeDocumentObjects::dispatch([$path])->afterCommit();
            }

            AuditLogger::record(
                event: 'payments.credit_note.import_deleted',
                actor: $actor,
                context: ['number' => $locked->number, 'invoice_number' => $invoice->number, 'issued_on' => $locked->issued_at->utc()->format('Y-m-d'), 'amount' => (int) $locked->amount],
                subject: $locked->public_id,
                projectId: $invoice->case_id,
            );
        });
    }
}

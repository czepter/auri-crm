<?php

namespace App\Payments\Actions;

use App\Models\User;
use App\Payments\Models\Invoice;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Deletes an imported invoice with its rows and its file. Imported credit
 * notes go with it; an own one refuses it, since credit_notes.invoice_id
 * cascades and deleting would silently remove an issued document.
 */
class DeleteImportedInvoice
{
    public function __invoke(Invoice $invoice, ?User $actor = null): void
    {
        DB::transaction(function () use ($invoice, $actor) {
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

            abort_unless($locked->isImported(), 404);

            if ($locked->creditNotes()->own()->exists()) {
                throw ValidationException::withMessages(['invoice' => __('payments.importHasCreditNote')]);
            }

            $locked->load('installments');
            $context = ['number' => $locked->number, 'issued_on' => $locked->issued_at->utc()->format('Y-m-d'), 'amount' => $locked->amount()];
            // Locked before the paths are read: an upload to one of them either commits first and is collected, or finds the row gone.
            $notes = $locked->creditNotes()->lockForUpdate()->get();
            $paths = array_filter([$locked->file_path, ...$notes->pluck('file_path')->all()]);

            foreach ($notes as $note) {
                $note->delete();

                AuditLogger::record(
                    event: 'payments.credit_note.import_deleted',
                    actor: $actor,
                    context: ['number' => $note->number, 'invoice_number' => $locked->number, 'issued_on' => $note->issued_at->utc()->format('Y-m-d'), 'amount' => (int) $note->amount],
                    subject: $note->public_id,
                    projectId: $locked->case_id,
                );
            }

            // The installments reference the invoice with set null, so they would outlive it.
            $locked->installments()->delete();
            $locked->delete();

            if ($paths !== []) {
                DB::afterCommit(fn () => Storage::disk('documents')->delete($paths));
            }

            AuditLogger::record(
                event: 'payments.invoice.import_deleted',
                actor: $actor,
                context: $context,
                subject: $locked->public_id,
                projectId: $locked->case_id,
            );
        });
    }
}

<?php

namespace App\Payments\Actions;

use App\Models\User;
use App\Payments\Models\Invoice;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Deletes an imported invoice with its rows and its file. A credit note
 * refuses it: credit_notes.invoice_id cascades, so deleting would silently
 * remove an issued document.
 */
class DeleteImportedInvoice
{
    public function __invoke(Invoice $invoice, ?User $actor = null): void
    {
        DB::transaction(function () use ($invoice, $actor) {
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

            abort_unless($locked->isImported(), 404);

            if ($locked->creditNotes()->exists()) {
                throw ValidationException::withMessages(['invoice' => __('payments.importHasCreditNote')]);
            }

            $locked->load('installments');
            $context = ['number' => $locked->number, 'issued_on' => $locked->issued_at->utc()->format('Y-m-d'), 'amount' => $locked->amount()];
            $path = $locked->file_path;

            // The installments reference the invoice with set null, so they would outlive it.
            $locked->installments()->delete();
            $locked->delete();

            if ($path !== null) {
                DB::afterCommit(fn () => Storage::disk('s3')->delete($path));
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

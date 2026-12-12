<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Actions\AttachOriginalFile;
use App\Models\User;
use App\Payments\Models\Invoice;
use App\Payments\Support\ImportedInvoiceWriter;
use App\Payments\Support\ImportedTotals;
use App\Payments\Support\ImportNumberTaken;
use App\Support\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Replaces everything of an imported invoice with what the form or the API
 * sends: fields, items and payments, which includes payments staff recorded
 * on it since. Only an import passes; an own invoice is a 404.
 */
class UpdateImportedInvoice
{
    public function __construct(private readonly AttachOriginalFile $attach) {}

    /** @param  array<string, mixed>  $data  validated request, see InvoiceImportController::rules() */
    public function __invoke(Invoice $invoice, array $data, Contact $contact, ?ClientCase $project, ?UploadedFile $file, ?User $actor = null): Invoice
    {
        $resolved = ImportedTotals::resolve($data, $data['number']);

        return DB::transaction(function () use ($invoice, $data, $contact, $project, $file, $actor, $resolved) {
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

            abort_unless($locked->isImported(), 404);

            $credited = (int) $locked->creditNotes()->sum('amount');

            if ((int) $data['total'] < $credited) {
                throw ValidationException::withMessages(['total' => __('payments.importTotalBelowCredits', ['amount' => ImportedTotals::euros($credited)])]);
            }

            $locked->load('installments');
            $before = ['number' => $locked->number, 'issued_on' => $locked->issued_at->utc()->format('Y-m-d'), 'amount' => $locked->amount(), 'paid' => $locked->paidAmount()];

            ImportedInvoiceWriter::fill($locked, $data, $resolved, $contact, $project);

            try {
                // Own savepoint, see ImportInvoice.
                DB::transaction(fn () => $locked->save());
            } catch (UniqueConstraintViolationException) {
                throw new ImportNumberTaken(Invoice::query()->imported()->where('number', $data['number'])->firstOrFail());
            }

            $locked->items()->delete();
            $locked->installments()->delete();
            ImportedInvoiceWriter::writeRows($locked, $data, $resolved);

            if ($file !== null) {
                ($this->attach)($locked, $file, replace: true);
            }

            $locked->load('installments');

            AuditLogger::record(
                event: 'payments.invoice.import_updated',
                actor: $actor,
                context: ['from' => $before, 'to' => ['number' => $locked->number, 'issued_on' => $data['issued_on'], 'amount' => $locked->amount(), 'paid' => $locked->paidAmount()]],
                subject: $locked->public_id,
                projectId: $locked->case_id,
            );

            return $locked->refresh();
        });
    }
}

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

/**
 * Records an invoice a previous system issued. It draws no number, renders
 * nothing and dispatches no event: the row, its items, its payments and the
 * original file are written together and that is all.
 *
 * Safe to repeat. The unique index on imported numbers settles a race: the
 * same number, date and total returns the existing invoice, anything else is
 * ImportNumberTaken.
 */
class ImportInvoice
{
    public function __construct(private readonly AttachOriginalFile $attach) {}

    /**
     * The invoice is new when `wasRecentlyCreated` says so.
     *
     * @param  array<string, mixed>  $data  validated request, see InvoiceImportController::rules()
     */
    public function __invoke(array $data, Contact $contact, ?ClientCase $project, ?UploadedFile $file, ?User $actor = null): Invoice
    {
        $resolved = ImportedTotals::resolve($data, $data['number']);

        return DB::transaction(function () use ($data, $contact, $project, $file, $actor, $resolved) {
            $invoice = new Invoice;
            ImportedInvoiceWriter::fill($invoice, $data, $resolved, $contact, $project);
            $invoice->forceFill(['imported_at' => now()]);

            try {
                // Own savepoint: Postgres refuses every later statement of the outer transaction after a unique violation.
                DB::transaction(fn () => $invoice->save());
            } catch (UniqueConstraintViolationException) {
                return $this->repeat($data, $file);
            }

            ImportedInvoiceWriter::writeRows($invoice, $data, $resolved);

            if ($file !== null) {
                ($this->attach)($invoice, $file);
            }

            AuditLogger::record(
                event: 'payments.invoice.imported',
                actor: $actor,
                context: ['number' => $invoice->number, 'issued_on' => $data['issued_on'], 'amount' => (int) $data['total']],
                subject: $invoice->public_id,
                projectId: $invoice->case_id,
            );

            return $invoice->refresh();
        });
    }

    /** @param  array<string, mixed>  $data */
    private function repeat(array $data, ?UploadedFile $file): Invoice
    {
        $existing = Invoice::query()->imported()->where('number', $data['number'])->with('installments')->firstOrFail();

        if ($existing->issued_at->utc()->format('Y-m-d') !== $data['issued_on'] || $existing->amount() !== (int) $data['total']) {
            throw new ImportNumberTaken($existing);
        }

        if ($file !== null && ! $existing->hasFile()) {
            ($this->attach)($existing, $file);
        }

        return $existing;
    }
}

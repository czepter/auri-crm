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

            $locked->load('installments', 'items');
            $resolved = self::keepFrozenLines($locked, $data, $resolved);
            $before = ['number' => $locked->number, 'issued_on' => $locked->issued_at->utc()->format('Y-m-d'), 'amount' => $locked->amount(), 'paid' => $locked->paidAmount()];

            // A body without the key leaves a cancellation as it is; an explicit null lifts it.
            $kept = ! array_key_exists('cancelled_on', $data) && $locked->cancelled_at !== null && ! isset($data['paid_on']) && empty($data['payments'])
                ? $locked->only(['cancellation_kind', 'cancellation_reason'])
                : null;

            if ($kept !== null) {
                $data['cancelled_on'] = $locked->cancelled_at->utc()->format('Y-m-d');
            }

            ImportedInvoiceWriter::fill($locked, $data, $resolved, $contact, $project);

            if ($kept !== null) {
                $locked->forceFill($kept);
            }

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

    /**
     * Items, discount and total as stored: the frozen lines stay, or a few cents
     * the items compute differently would rewrite what the paper says.
     *
     * @param  array<string, mixed>  $data
     * @param  array{items: list<array<string, mixed>>, lines: list<array{rate: int, net: int, vat: int}>}  $resolved
     * @return array{items: list<array<string, mixed>>, lines: list<array{rate: int, net: int, vat: int}>}
     */
    private static function keepFrozenLines(Invoice $invoice, array $data, array $resolved): array
    {
        $keys = ['title', 'description', 'quantity', 'unit_price', 'vat_rate', 'discount_type', 'discount_value'];
        $stored = $invoice->items->map(fn ($item) => [...$item->only($keys), 'discount_type' => $item->discount_type?->value])->all();

        // A multipart update brings numbers as strings.
        $discount = isset($data['discount_value']) ? (int) $data['discount_value'] : null;

        $unchanged = ! isset($data['tax_lines'])
            && $invoice->tax_lines !== null
            && (int) $data['total'] === $invoice->amount()
            && ($data['discount_type'] ?? null) === $invoice->discount_type?->value
            && $discount === $invoice->discount_value
            && $stored == array_map(fn (array $item) => array_intersect_key($item, array_flip($keys)), $resolved['items']);

        return $unchanged ? [...$resolved, 'lines' => $invoice->tax_lines] : $resolved;
    }
}

<?php

namespace App\Payments\Http\Controllers;

use App\Documents\Actions\AttachOriginalFile;
use App\Documents\Http\Controllers\LegacyDocumentController;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Payments\Actions\DeleteImportedCreditNote;
use App\Payments\Actions\ImportCreditNote;
use App\Payments\Actions\UpdateImportedCreditNote;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Support\CreditNoteNumberTaken;
use App\Support\AuditLogger;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Credit notes a previous system issued, recorded against an imported invoice
 * with their original file. Every action checks the authority the invoice list
 * does; an own invoice or an own credit note answers as if there were no route.
 */
class CreditNoteImportController extends Controller
{
    /** @return array<string, string> The labels of this form, so no message says Belegdatum. */
    public static function attributes(): array
    {
        return ['number' => 'Gutschriftnummer', 'issued_on' => 'Gutschriftdatum', 'amount' => 'Betrag', 'reason' => 'Grund'];
    }

    /** @return array<string, list<mixed>> */
    public static function rules(Invoice $invoice): array
    {
        return [
            'number' => ['required', 'string', 'max:64'],
            'issued_on' => [
                'required',
                'date_format:Y-m-d',
                'before_or_equal:today',
                function (string $attribute, mixed $value, \Closure $fail) use ($invoice) {
                    if (Carbon::parse($value)->startOfDay()->lt($invoice->issued_at->utc()->startOfDay())) {
                        $fail(__('payments.issuedBeforeLatest', ['date' => $invoice->issued_at->utc()->format('d.m.Y')]));
                    }
                },
            ],
            'amount' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'file' => ['nullable', ...LegacyDocumentController::fileRules()],
        ];
    }

    public static function attachFile(CreditNote $note, UploadedFile $file, ?User $actor): CreditNote
    {
        $note = app(AttachOriginalFile::class)($note, $file);

        AuditLogger::record(
            event: 'payments.credit_note.file_attached',
            actor: $actor,
            context: ['number' => $note->number, 'invoice_number' => $note->invoice->number],
            subject: $note->public_id,
            projectId: $note->invoice->case_id,
        );

        return $note;
    }

    public function store(Request $request, Invoice $invoice, ImportCreditNote $import): RedirectResponse
    {
        self::authorizeImport($invoice);

        $validated = $request->validate([...self::rules($invoice), 'file' => ['required', ...LegacyDocumentController::fileRules()]], [], self::attributes());

        try {
            $import($invoice, $validated, $request->file('file'), $request->user('staff'));
        } catch (CreditNoteNumberTaken $taken) {
            throw ValidationException::withMessages(['number' => $taken->getMessage()]);
        }

        return back();
    }

    public function update(Request $request, Invoice $invoice, CreditNote $creditNote, UpdateImportedCreditNote $update): RedirectResponse
    {
        self::authorizeImport($invoice, $creditNote);

        $validated = $request->validate(self::rules($invoice), [], self::attributes());

        try {
            $update($creditNote, $validated, $request->file('file'), $request->user('staff'));
        } catch (CreditNoteNumberTaken $taken) {
            throw ValidationException::withMessages(['number' => $taken->getMessage()]);
        }

        return back();
    }

    public function destroy(Request $request, Invoice $invoice, CreditNote $creditNote, DeleteImportedCreditNote $delete): RedirectResponse
    {
        self::authorizeImport($invoice, $creditNote);

        $number = $creditNote->number;
        $delete($creditNote, $request->user('staff'));

        return back()->with('status', __('payments.importCreditNoteDeleted', ['number' => $number]));
    }

    public function file(Request $request, Invoice $invoice, CreditNote $creditNote): RedirectResponse
    {
        self::authorizeImport($invoice, $creditNote);

        $request->validate(['file' => ['required', ...LegacyDocumentController::fileRules()]]);

        self::attachFile($creditNote, $request->file('file'), $request->user('staff'));

        return back();
    }

    private static function authorizeImport(Invoice $invoice, ?CreditNote $creditNote = null): void
    {
        abort_unless($invoice->isImported(), 404);
        abort_if($creditNote !== null && ($creditNote->invoice_id !== $invoice->id || ! $creditNote->isImported()), 404);
        InvoiceController::authorizeProject($invoice->case);
    }
}

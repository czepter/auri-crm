<?php

namespace App\Payments\Http\Controllers;

use App\Crm\Actions\CreateContact;
use App\Crm\Data\CaseSuggestionData;
use App\Crm\Data\ContactSuggestionData;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Actions\AttachOriginalFile;
use App\Documents\Http\Controllers\LegacyDocumentController;
use App\Documents\Http\OriginalPreview;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Payments\Actions\DeleteImportedInvoice;
use App\Payments\Actions\ImportInvoice;
use App\Payments\Actions\UpdateImportedInvoice;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceItem;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\ImportNumberTaken;
use App\Support\AuditLogger;
use App\Tax\Support\TaxCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Invoices a previous system issued, recorded with their original file.
 * Every action checks the same authority the invoice list does, for the
 * project the invoice has and for the one an edit moves it to.
 */
class InvoiceImportController extends Controller
{
    /** @return array<string, string> The labels of this form, so no message says Belegdatum. */
    public static function attributes(): array
    {
        return ['number' => 'Rechnungsnummer', 'issued_on' => 'Rechnungsdatum', 'due_on' => 'Fälligkeitsdatum', 'items.*.title' => 'Titel', 'items.*.unit_price' => 'Preis', 'items.*.quantity' => 'Menge'];
    }

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        $day = ['date_format:Y-m-d'];
        $past = [...$day, 'before_or_equal:today'];
        $discount = ['nullable', 'in:percentage,amount'];

        return [
            'number' => ['required', 'string', 'max:64'],
            'issued_on' => ['required', ...$past],
            'due_on' => ['nullable', ...$day, 'after_or_equal:issued_on'],
            'contact_id' => ['nullable', 'required_without:case_id', 'string'],
            'case_id' => ['nullable', 'string'],
            'total' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'vat_rate' => ['required_without:items', 'nullable', 'integer', 'min:0', 'max:10000'],
            'items' => ['nullable', 'array', 'max:200'],
            'items.*.title' => ['required', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:2000'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.unit_price' => ['required', 'integer', 'min:-2147483647', 'max:2147483647'],
            'items.*.vat_rate' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'items.*.discount_type' => $discount,
            'items.*.discount_value' => ['nullable', 'integer', 'min:1'],
            'discount_type' => $discount,
            'discount_value' => ['nullable', 'integer', 'min:1'],
            'tax_lines' => ['nullable', 'array', 'min:1', 'max:10'],
            'tax_lines.*.rate' => ['required', 'integer', 'min:0', 'max:10000', 'distinct'],
            'tax_lines.*.net' => ['required', 'integer'],
            'tax_lines.*.vat' => ['required', 'integer'],
            'paid_on' => ['nullable', ...$past, 'prohibits:payments'],
            'payments' => ['nullable', 'array', 'max:50'],
            'payments.*.amount' => ['required', 'integer', 'min:1'],
            'payments.*.paid_on' => ['required', ...$past],
            'payments.*.method' => ['nullable', 'in:transfer,manual'],
            'payments.*.reference' => ['nullable', 'string', 'max:255'],
            'cancelled_on' => ['nullable', ...$past, 'after_or_equal:issued_on', 'prohibits:paid_on,payments'],
            'file' => ['nullable', ...LegacyDocumentController::fileRules()],
        ];
    }

    /**
     * Resolves through the scoped models, so a foreign id is a 404. A project
     * alone brings its primary contact along.
     *
     * @param  array<string, mixed>  $validated
     * @return array{contact: Contact, project: ?ClientCase}
     */
    public static function resolve(array $validated): array
    {
        $project = isset($validated['case_id'])
            ? ClientCase::query()->where('public_id', $validated['case_id'])->firstOrFail()
            : null;
        $contact = isset($validated['contact_id'])
            ? Contact::query()->where('public_id', $validated['contact_id'])->firstOrFail()
            : $project?->primaryContact();

        if ($contact === null) {
            throw ValidationException::withMessages(['contact_id' => __('validation.required', ['attribute' => __('validation.attributes.contact_id')])]);
        }

        return ['contact' => $contact, 'project' => $project];
    }

    public static function attachFile(Invoice $invoice, UploadedFile $file, ?User $actor): Invoice
    {
        $invoice = app(AttachOriginalFile::class)($invoice, $file);

        AuditLogger::record(
            event: 'payments.invoice.file_attached',
            actor: $actor,
            context: ['number' => $invoice->number],
            subject: $invoice->public_id,
            projectId: $invoice->case_id,
        );

        return $invoice;
    }

    public function create(Request $request): Response
    {
        InvoiceController::authorizeProject(null);

        $viewer = $request->user('staff');
        $project = $request->query('projekt') === null
            ? null
            : ClientCase::query()->visibleTo($viewer)->where('public_id', $request->query('projekt'))->first();
        $contact = $project !== null || $request->query('kontakt') === null
            ? null
            : Contact::query()->where('public_id', $request->query('kontakt'))->withCount('cases')->first();

        return Inertia::render('Invoices/Import', [
            'invoice' => null,
            'project' => $project === null ? null : CaseSuggestionData::fromModel($project),
            'contact' => $contact === null ? null : ContactSuggestionData::fromModel($contact),
        ]);
    }

    public function store(Request $request, ImportInvoice $import, CreateContact $createContact): RedirectResponse
    {
        InvoiceController::authorizeProject(null);

        $validated = $request->validate([
            ...self::rules(),
            'contact_id' => ['nullable', 'string', 'required_without_all:case_id,contact.name'],
            'contact.name' => ['nullable', 'string', 'max:255'],
            'contact.email' => ['nullable', 'email', 'max:255'],
            'contact.street' => ['nullable', 'string', 'max:255'],
            'contact.postcode' => ['nullable', 'string', 'max:20'],
            'contact.city' => ['nullable', 'string', 'max:255'],
            'file' => ['required', ...LegacyDocumentController::fileRules()],
        ], [], self::attributes());

        $project = isset($validated['case_id']) ? ClientCase::query()->where('public_id', $validated['case_id'])->firstOrFail() : null;
        InvoiceController::authorizeProject($project);

        $contact = isset($validated['contact_id']) || $project !== null
            ? self::resolve($validated)['contact']
            : $createContact(array_filter($validated['contact'], fn ($value) => $value !== null));

        try {
            $invoice = $import($validated, $contact, $project, $request->file('file'), $request->user('staff'));
        } catch (ImportNumberTaken $taken) {
            throw ValidationException::withMessages(['number' => $taken->getMessage()]);
        }

        return redirect("/rechnungen/{$invoice->public_id}");
    }

    public function edit(Invoice $invoice): Response
    {
        self::authorizeImport($invoice);
        abort_if($invoice->isCancelled(), 404);

        $invoice->load(['items', 'installments', 'contact', 'case']);

        return Inertia::render('Invoices/Import', [
            'invoice' => self::form($invoice),
            'project' => $invoice->case === null ? null : CaseSuggestionData::fromModel($invoice->case),
            'contact' => $invoice->case !== null || $invoice->contact === null ? null : ContactSuggestionData::fromModel($invoice->contact->loadCount('cases')),
        ]);
    }

    public function update(Request $request, Invoice $invoice, UpdateImportedInvoice $update): RedirectResponse
    {
        self::authorizeImport($invoice);
        abort_if($invoice->isCancelled(), 404);

        $validated = $request->validate(self::rules(), [], self::attributes());

        ['contact' => $contact, 'project' => $project] = self::resolve($validated);
        InvoiceController::authorizeProject($project);

        try {
            $update($invoice, $validated, $contact, $project, $request->file('file'), $request->user('staff'));
        } catch (ImportNumberTaken $taken) {
            throw ValidationException::withMessages(['number' => $taken->getMessage()]);
        }

        return redirect("/rechnungen/{$invoice->public_id}");
    }

    public function destroy(Request $request, Invoice $invoice, DeleteImportedInvoice $delete): RedirectResponse
    {
        self::authorizeImport($invoice);

        $number = $invoice->number;
        $delete($invoice, $request->user('staff'));

        return redirect('/rechnungen')->with('status', __('payments.importDeleted', ['number' => $number]));
    }

    public function file(Request $request, Invoice $invoice): RedirectResponse
    {
        self::authorizeImport($invoice);

        $request->validate(['file' => ['required', ...LegacyDocumentController::fileRules()]]);

        self::attachFile($invoice, $request->file('file'), $request->user('staff'));

        return back();
    }

    public function previewPages(Invoice $invoice, OriginalPreview $preview): JsonResponse
    {
        self::authorizeImport($invoice);

        return $preview->pages($invoice);
    }

    public function previewPage(Invoice $invoice, int $page, OriginalPreview $preview): HttpResponse
    {
        self::authorizeImport($invoice);

        return $preview->page($invoice, $page);
    }

    /** Own invoices have no import routes: they answer as if there were none. */
    private static function authorizeImport(Invoice $invoice): void
    {
        abort_unless($invoice->isImported(), 404);
        InvoiceController::authorizeProject($invoice->case);
    }

    /**
     * What the form needs to start from an import already stored. The mode
     * is recovered from the rows: one line titled with the number was the
     * quick path.
     *
     * @return array<string, mixed>
     */
    private static function form(Invoice $invoice): array
    {
        $quick = $invoice->items->count() === 1 && $invoice->items->first()->title === "Rechnung {$invoice->number}" && count($invoice->tax_lines) === 1;
        $paid = $invoice->installments->filter(fn (PaymentInstallment $row) => $row->paid_on !== null)->values();
        $open = $invoice->installments->first(fn (PaymentInstallment $row) => $row->paid_on === null);

        return [
            'id' => $invoice->public_id,
            'number' => $invoice->number,
            'issuedOn' => $invoice->issued_at->utc()->format('Y-m-d'),
            'dueOn' => ($open ?? $invoice->installments->first())?->due_on->format('Y-m-d'),
            'mode' => $quick ? 'total' : 'items',
            'total' => $invoice->amount(),
            'rate' => $invoice->tax_lines[0]['rate'],
            'vat' => array_sum(array_column($invoice->tax_lines, 'vat')),
            'vatEdited' => array_sum(array_column($invoice->tax_lines, 'vat')) !== app(TaxCalculator::class)->vatFromGross($invoice->amount(), (int) $invoice->tax_lines[0]['rate']),
            'taxLines' => $invoice->tax_lines,
            'discountType' => $invoice->discount_type?->value,
            'discountValue' => $invoice->discount_value,
            'items' => $invoice->items->map(fn (InvoiceItem $item) => [
                'title' => $item->title,
                'description' => $item->description,
                'quantity' => (int) $item->quantity,
                'unit_price' => (int) $item->unit_price,
                'discount_type' => $item->discount_type?->value,
                'discount_value' => $item->discount_value,
                'vat_rate' => $item->vat_rate,
            ])->all(),
            'payments' => $paid->map(fn (PaymentInstallment $row) => ['amount' => (int) $row->paid_amount, 'paidOn' => $row->paid_on->format('Y-m-d')])->all(),
            'fileName' => $invoice->file_name,
        ];
    }
}

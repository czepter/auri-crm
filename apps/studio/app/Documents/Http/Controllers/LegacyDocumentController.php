<?php

namespace App\Documents\Http\Controllers;

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Actions\AttachLegacyDocumentFile;
use App\Documents\Actions\DeleteLegacyDocument;
use App\Documents\Actions\StoreLegacyDocument;
use App\Documents\Enums\LegacyDocumentType;
use App\Documents\Models\LegacyDocument;
use App\Http\Controllers\Controller;
use App\Payments\Http\Controllers\InvoiceController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Altdokumente: what the studio's previous system issued, filed under a
 * contact and a project. Gated like the invoice list, by ManageContracts and
 * the project's payment-plan authority.
 */
class LegacyDocumentController extends Controller
{
    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(LegacyDocumentType::class)],
            'number' => ['nullable', 'required_if:type,invoice,quote,credit_note', 'string', 'max:64'],
            'issued_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'contact_id' => ['nullable', 'required_without:case_id', 'string'],
            'case_id' => ['nullable', 'string'],
            'note' => ['nullable', 'string', 'max:2000'],
            'file' => ['nullable', ...self::fileRules()],
        ];
    }

    /** @return list<string> */
    public static function fileRules(): array
    {
        return ['file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'];
    }

    /**
     * Resolves through the scoped models, so a foreign id is a 404 rather than a pass.
     *
     * @param  array<string, mixed>  $validated
     * @return array{contact: ?Contact, project: ?ClientCase}
     */
    public static function resolve(array $validated): array
    {
        $contact = isset($validated['contact_id'])
            ? Contact::query()->where('public_id', $validated['contact_id'])->firstOrFail()
            : null;
        $project = isset($validated['case_id'])
            ? ClientCase::query()->where('public_id', $validated['case_id'])->firstOrFail()
            : null;

        return ['contact' => $contact ?? $project?->primaryContact(), 'project' => $project];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function attributes(array $validated, ?Contact $contact, ?ClientCase $project): array
    {
        return [
            ...collect($validated)->only(['type', 'number', 'issued_on', 'amount', 'note'])->all(),
            'contact_id' => $contact?->id,
            'case_id' => $project?->id,
        ];
    }

    private static function authorizeDocument(LegacyDocument $document, string $section): void
    {
        abort_unless($document->type->section() === $section, 404);
        InvoiceController::authorizeProject($document->case);
    }

    public function store(Request $request, string $section, StoreLegacyDocument $store): RedirectResponse
    {
        InvoiceController::authorizeProject(null);

        $validated = $request->validate(self::rules());
        abort_unless(LegacyDocumentType::from($validated['type'])->section() === $section, 404);
        ['contact' => $contact, 'project' => $project] = self::resolve($validated);
        InvoiceController::authorizeProject($project);

        $store(self::attributes($validated, $contact, $project), $request->file('file'), $request->user('staff'));

        return back();
    }

    public function storeFile(Request $request, string $section, LegacyDocument $legacyDocument, AttachLegacyDocumentFile $attach): RedirectResponse
    {
        self::authorizeDocument($legacyDocument, $section);

        $request->validate(['file' => ['required', ...self::fileRules()]]);

        $attach($legacyDocument, $request->file('file'), $request->user('staff'));

        return back();
    }

    public function file(string $section, LegacyDocument $legacyDocument): StreamedResponse
    {
        self::authorizeDocument($legacyDocument, $section);

        abort_unless($legacyDocument->hasFile(), 404);

        return Storage::disk('s3')->download($legacyDocument->file_path, $legacyDocument->file_name, [
            'Content-Type' => $legacyDocument->file_mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function destroy(Request $request, string $section, LegacyDocument $legacyDocument, DeleteLegacyDocument $delete): RedirectResponse
    {
        self::authorizeDocument($legacyDocument, $section);

        $delete($legacyDocument, $request->user('staff'));

        return back();
    }
}

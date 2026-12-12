<?php

namespace App\Documents\Http\Controllers;

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Actions\AttachOriginalFile;
use App\Documents\Actions\DeleteLegacyDocument;
use App\Documents\Actions\StoreLegacyDocument;
use App\Documents\Enums\LegacyDocumentType;
use App\Documents\Models\LegacyDocument;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Payments\Http\Controllers\InvoiceController;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Uploaded documents: what the studio's previous system issued, filed under a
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
            'number' => ['nullable', 'string', 'max:64'],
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

    public static function attach(LegacyDocument $document, UploadedFile $file, ?User $actor): LegacyDocument
    {
        $document = app(AttachOriginalFile::class)($document, $file);

        AuditLogger::record(
            event: 'legacy_document.file_attached',
            actor: $actor,
            context: ['type' => $document->type->value, 'contact' => $document->contact?->public_id],
            subject: $document->public_id,
            projectId: $document->case_id,
        );

        return $document;
    }

    private static function authorizeDocument(LegacyDocument $document, string $section): void
    {
        abort_unless($document->type->section() === $section, 404);
        InvoiceController::authorizeProject($document->case);
    }

    public function store(Request $request, string $section, StoreLegacyDocument $store): RedirectResponse
    {
        InvoiceController::authorizeProject(null);

        $type = LegacyDocumentType::forSection($section);
        $validated = [...$request->validate([...Arr::except(self::rules(), 'type'), 'file' => ['required', ...self::fileRules()]]), 'type' => $type->value];
        ['contact' => $contact, 'project' => $project] = self::resolve($validated);
        InvoiceController::authorizeProject($project);

        $store(self::attributes($validated, $contact, $project), $request->file('file'), $request->user('staff'));

        return back();
    }

    public function storeFile(Request $request, string $section, LegacyDocument $legacyDocument): RedirectResponse
    {
        self::authorizeDocument($legacyDocument, $section);

        $request->validate(['file' => ['required', ...self::fileRules()]]);

        self::attach($legacyDocument, $request->file('file'), $request->user('staff'));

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

<?php

namespace App\Integration\Http\Controllers;

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Actions\DeleteLegacyDocument;
use App\Documents\Actions\StoreLegacyDocument;
use App\Documents\Data\LegacyDocumentData;
use App\Documents\Enums\LegacyDocumentType;
use App\Documents\Http\Controllers\LegacyDocumentController as AdminLegacyDocumentController;
use App\Documents\Models\LegacyDocument;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureApiTokenScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;

/**
 * The api surface's mirror of App\Documents\Http\Controllers\LegacyDocumentController.
 * A tool call carries JSON only, so a document made without its file hands
 * back a signed URL that takes the bytes: single use, fifteen minutes, no bearer.
 */
class LegacyDocumentController extends Controller
{
    private const UPLOAD_MINUTES = 15;

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'type' => ['sometimes', Rule::enum(LegacyDocumentType::class)],
            'contact_id' => ['sometimes', 'string'],
            'case_id' => ['sometimes', 'string'],
        ]);

        $contact = isset($filters['contact_id']) ? Contact::query()->where('public_id', $filters['contact_id'])->firstOrFail() : null;
        $project = isset($filters['case_id']) ? ClientCase::query()->where('public_id', $filters['case_id'])->firstOrFail() : null;

        $user = EnsureApiTokenScope::userOf($request->user('api'));

        $query = LegacyDocument::query()
            ->when($user !== null, fn (Builder $q) => $q->visibleTo($user))
            ->when($filters['type'] ?? null, fn (Builder $q, string $type) => $q->where('type', $type))
            ->when($contact, fn (Builder $q, Contact $contact) => $q->where('contact_id', $contact->id))
            ->when($project, fn (Builder $q, ClientCase $project) => $q->where('case_id', $project->id))
            ->with(['contact', 'case']);

        return CrmReadController::page($query, $request, LegacyDocumentData::class);
    }

    public function show(LegacyDocument $legacyDocument): JsonResponse
    {
        return response()->json(['data' => LegacyDocumentData::fromModel($legacyDocument)]);
    }

    public function store(Request $request, StoreLegacyDocument $store): JsonResponse
    {
        $validated = $request->validate(AdminLegacyDocumentController::rules());
        ['contact' => $contact, 'project' => $project] = AdminLegacyDocumentController::resolve($validated);

        $principal = $request->user('api');
        $scopedUser = EnsureApiTokenScope::userOf($principal);
        abort_if($project !== null && $scopedUser !== null && ! $scopedUser->can('managePaymentPlan', $project), 403);

        $document = $store(
            AdminLegacyDocumentController::attributes($validated, $contact, $project),
            $request->file('file'),
            $principal instanceof User ? $principal : null,
        );

        return response()->json([
            'data' => LegacyDocumentData::fromModel($document),
            'upload' => $document->hasFile() ? null : self::upload($document),
        ], 201);
    }

    public function storeFile(Request $request, LegacyDocument $legacyDocument): JsonResponse
    {
        $request->validate(['file' => ['required', ...AdminLegacyDocumentController::fileRules()]]);

        $user = $request->user('api');
        $document = AdminLegacyDocumentController::attach($legacyDocument, $request->file('file'), $user instanceof User ? $user : null);

        return response()->json(['data' => LegacyDocumentData::fromModel($document)]);
    }

    /** The signature is the only credential, so the answer is the file's metadata and nothing else. */
    public function receive(Request $request, LegacyDocument $legacyDocument): JsonResponse
    {
        $request->validate(['file' => ['required', ...AdminLegacyDocumentController::fileRules()]]);

        $document = AdminLegacyDocumentController::attach($legacyDocument, $request->file('file'), null);

        return response()->json(['data' => ['id' => $document->public_id, 'fileName' => $document->file_name, 'size' => $document->file_size]]);
    }

    public function uploadLink(LegacyDocument $legacyDocument): JsonResponse
    {
        abort_if($legacyDocument->hasFile(), 409, __('payments.fileExists'));

        return response()->json(['upload' => self::upload($legacyDocument)]);
    }

    public function destroy(Request $request, LegacyDocument $legacyDocument, DeleteLegacyDocument $delete): Response
    {
        $user = $request->user('api');
        $delete($legacyDocument, $user instanceof User ? $user : null);

        return response()->noContent();
    }

    /**
     * Signed relative, then prefixed: an MCP call runs in a request for
     * `localhost`, so an absolute URL would carry the wrong host.
     *
     * @return array{url: string, expiresAt: string}
     */
    private static function upload(LegacyDocument $document): array
    {
        $expires = now()->addMinutes(self::UPLOAD_MINUTES);
        $path = URL::temporarySignedRoute('api.legacy-document-uploads.store', $expires, ['legacyDocument' => $document->public_id], absolute: false);

        return ['url' => config('services.api.url').$path, 'expiresAt' => $expires->toIso8601String()];
    }
}

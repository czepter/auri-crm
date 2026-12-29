<?php

namespace App\Integration\Http\Controllers;

use App\Crm\Models\ClientCase;
use App\Documents\Http\Controllers\LegacyDocumentController as AdminLegacyDocumentController;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureApiTokenScope;
use App\Models\User;
use App\Payments\Actions\DeleteImportedCreditNote;
use App\Payments\Actions\ImportCreditNote;
use App\Payments\Actions\UpdateImportedCreditNote;
use App\Payments\Data\CreditNoteRowData;
use App\Payments\Http\Controllers\CreditNoteImportController as AdminCreditNoteImportController;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Support\CreditNoteNumberTaken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;

/**
 * The api surface's mirror of App\Payments\Http\Controllers\CreditNoteImportController.
 * A tool call carries JSON only, so an import without its file hands back a
 * signed URL that takes the bytes: single use, fifteen minutes, no bearer.
 * A staff token still has to reach the project of the invoice; a machine
 * token has no crew to narrow it.
 */
class CreditNoteImportController extends Controller
{
    private const UPLOAD_MINUTES = 15;

    public function store(Request $request, Invoice $invoice, ImportCreditNote $import): JsonResponse
    {
        abort_unless($invoice->isImported(), 404);
        $actor = self::user($request);
        $scopedUser = EnsureApiTokenScope::userOf($request->user('api'));
        self::mayManage($scopedUser, $invoice->case);

        $validated = $request->validate(AdminCreditNoteImportController::rules($invoice), [], AdminCreditNoteImportController::attributes());

        try {
            $note = $import($invoice, $validated, $request->file('file'), $actor);
        } catch (CreditNoteNumberTaken $taken) {
            return self::taken($taken, $scopedUser);
        }

        $created = $note->wasRecentlyCreated;

        return $this->answer($note, $created, $created ? 201 : 200);
    }

    public function update(Request $request, CreditNote $creditNote, UpdateImportedCreditNote $update): JsonResponse
    {
        $actor = self::user($request);
        $scopedUser = EnsureApiTokenScope::userOf($request->user('api'));
        self::authorizeImport($creditNote, $scopedUser);

        $validated = $request->validate(AdminCreditNoteImportController::rules($creditNote->invoice), [], AdminCreditNoteImportController::attributes());

        try {
            $creditNote = $update($creditNote, $validated, $request->file('file'), $actor);
        } catch (CreditNoteNumberTaken $taken) {
            return self::taken($taken, $scopedUser);
        }

        return $this->answer($creditNote, false, 200);
    }

    public function destroy(Request $request, CreditNote $creditNote, DeleteImportedCreditNote $delete): Response
    {
        self::authorizeImport($creditNote, EnsureApiTokenScope::userOf($request->user('api')));

        $delete($creditNote, self::user($request));

        return response()->noContent();
    }

    public function storeFile(Request $request, CreditNote $creditNote): JsonResponse
    {
        self::authorizeImport($creditNote, EnsureApiTokenScope::userOf($request->user('api')));

        $request->validate(['file' => ['required', ...AdminLegacyDocumentController::fileRules()]]);

        $creditNote = AdminCreditNoteImportController::attachFile($creditNote, $request->file('file'), self::user($request));

        return response()->json(['data' => CreditNoteRowData::fromModel($creditNote->load('invoice.case', 'invoice.contact'))]);
    }

    public function uploadLink(Request $request, CreditNote $creditNote): JsonResponse
    {
        self::authorizeImport($creditNote, EnsureApiTokenScope::userOf($request->user('api')));
        abort_if($creditNote->hasFile(), 409, __('payments.fileExists'));

        return response()->json(['upload' => self::signedUpload($creditNote)]);
    }

    /** The signature is the only credential, so the answer is the file's metadata and nothing else. */
    public function upload(Request $request, CreditNote $creditNote): JsonResponse
    {
        abort_unless($creditNote->isImported(), 404);

        $request->validate(['file' => ['required', ...AdminLegacyDocumentController::fileRules()]]);

        $creditNote = AdminCreditNoteImportController::attachFile($creditNote, $request->file('file'), null);

        return response()->json(['data' => ['id' => $creditNote->public_id, 'fileName' => $creditNote->file_name, 'size' => $creditNote->file_size]]);
    }

    private function answer(CreditNote $note, bool $created, int $status): JsonResponse
    {
        $note = $note->fresh(['invoice.case', 'invoice.contact']);

        return response()->json([
            'data' => CreditNoteRowData::fromModel($note),
            'created' => $created,
            'upload' => $note->hasFile() ? null : self::signedUpload($note),
        ], $status);
    }

    /** The id of the clashing credit note goes only to a caller who may see its invoice. */
    private static function taken(CreditNoteNumberTaken $taken, ?User $user): JsonResponse
    {
        $case = $taken->existing->invoice->case;

        return response()->json([
            'message' => $taken->getMessage(),
            ...($user === null || $case === null || $user->can('managePaymentPlan', $case) ? ['id' => $taken->existing->public_id] : []),
        ], 409);
    }

    private static function authorizeImport(CreditNote $creditNote, ?User $user): void
    {
        abort_unless($creditNote->isImported(), 404);
        self::mayManage($user, $creditNote->invoice->case);
    }

    private static function mayManage(?User $user, ?ClientCase $project): void
    {
        abort_if($project !== null && $user !== null && ! $user->can('managePaymentPlan', $project), 403);
    }

    private static function user(Request $request): ?User
    {
        $user = $request->user('api');

        return $user instanceof User ? $user : null;
    }

    /**
     * Signed relative, then prefixed: an MCP call runs in a request for
     * `localhost`, so an absolute URL would carry the wrong host.
     *
     * @return array{url: string, expiresAt: string}
     */
    private static function signedUpload(CreditNote $creditNote): array
    {
        $expires = now()->addMinutes(self::UPLOAD_MINUTES);
        $path = URL::temporarySignedRoute('api.credit-note-uploads.store', $expires, ['creditNote' => $creditNote->public_id], absolute: false);

        return ['url' => config('services.api.url').$path, 'expiresAt' => $expires->toIso8601String()];
    }
}

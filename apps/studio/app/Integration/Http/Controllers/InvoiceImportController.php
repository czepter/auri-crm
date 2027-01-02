<?php

namespace App\Integration\Http\Controllers;

use App\Crm\Models\ClientCase;
use App\Documents\Http\Controllers\LegacyDocumentController as AdminLegacyDocumentController;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureApiTokenScope;
use App\Models\User;
use App\Payments\Actions\DeleteImportedInvoice;
use App\Payments\Actions\ImportInvoice;
use App\Payments\Actions\UpdateImportedInvoice;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Http\Controllers\InvoiceImportController as AdminInvoiceImportController;
use App\Payments\Models\Invoice;
use App\Payments\Support\ImportNumberTaken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;

/**
 * The api surface's mirror of App\Payments\Http\Controllers\InvoiceImportController.
 * A tool call carries JSON only, so an import without its file hands back a
 * signed URL that takes the bytes: single use, fifteen minutes, no bearer.
 * A staff token still has to reach the project an invoice names; a machine
 * token has no crew to narrow it.
 */
class InvoiceImportController extends Controller
{
    private const UPLOAD_MINUTES = 15;

    public function store(Request $request, ImportInvoice $import): JsonResponse
    {
        $validated = $request->validate(AdminInvoiceImportController::rules(), [], AdminInvoiceImportController::attributes());
        ['contact' => $contact, 'project' => $project] = AdminInvoiceImportController::resolve($validated);
        $actor = self::user($request);
        $scopedUser = EnsureApiTokenScope::userOf($request->user('api'));
        self::mayManage($scopedUser, $project);

        try {
            $invoice = $import($validated, $contact, $project, $request->file('file'), $actor);
        } catch (ImportNumberTaken $taken) {
            return self::taken($taken, $scopedUser);
        }

        $created = $invoice->wasRecentlyCreated;

        if (! $created && ! self::sees($scopedUser, $invoice)) {
            return response()->json(['message' => __('payments.importNumberExists', ['number' => $invoice->number])], 409);
        }

        return $this->answer($invoice, $created, $created ? 201 : 200);
    }

    public function update(Request $request, Invoice $invoice, UpdateImportedInvoice $update): JsonResponse
    {
        abort_unless($invoice->isImported(), 404);
        $actor = self::user($request);
        $scopedUser = EnsureApiTokenScope::userOf($request->user('api'));
        self::mayManage($scopedUser, $invoice->case);

        $validated = $request->validate(AdminInvoiceImportController::rules(), [], AdminInvoiceImportController::attributes());
        ['contact' => $contact, 'project' => $project] = AdminInvoiceImportController::resolve($validated);
        self::mayManage($scopedUser, $project);

        try {
            $invoice = $update($invoice, $validated, $contact, $project, $request->file('file'), $actor);
        } catch (ImportNumberTaken $taken) {
            return self::taken($taken, $scopedUser);
        }

        return $this->answer($invoice, false, 200);
    }

    public function destroy(Request $request, Invoice $invoice, DeleteImportedInvoice $delete): Response
    {
        abort_unless($invoice->isImported(), 404);
        self::mayManage(EnsureApiTokenScope::userOf($request->user('api')), $invoice->case);

        $delete($invoice, self::user($request));

        return response()->noContent();
    }

    public function storeFile(Request $request, Invoice $invoice): JsonResponse
    {
        abort_unless($invoice->isImported(), 404);
        self::mayManage(EnsureApiTokenScope::userOf($request->user('api')), $invoice->case);

        $request->validate(['file' => ['required', ...AdminLegacyDocumentController::fileRules()]]);

        $invoice = AdminInvoiceImportController::attachFile($invoice, $request->file('file'), self::user($request));

        return response()->json(['data' => InvoiceDetailData::fromModel($invoice->fresh())]);
    }

    public function uploadLink(Request $request, Invoice $invoice): JsonResponse
    {
        abort_unless($invoice->isImported(), 404);
        self::mayManage(EnsureApiTokenScope::userOf($request->user('api')), $invoice->case);
        abort_if($invoice->hasFile(), 409, __('payments.fileExists'));

        return response()->json(['upload' => self::signedUpload($invoice)]);
    }

    /** The signature is the only credential, so the answer is the file's metadata and nothing else. */
    public function upload(Request $request, Invoice $invoice): JsonResponse
    {
        abort_unless($invoice->isImported(), 404);

        $request->validate(['file' => ['required', ...AdminLegacyDocumentController::fileRules()]]);

        $invoice = AdminInvoiceImportController::attachFile($invoice, $request->file('file'), null);

        return response()->json(['data' => ['id' => $invoice->public_id, 'fileName' => $invoice->file_name, 'size' => $invoice->file_size]]);
    }

    private function answer(Invoice $invoice, bool $created, int $status): JsonResponse
    {
        $invoice = $invoice->fresh();

        return response()->json([
            'data' => InvoiceDetailData::fromModel($invoice),
            'created' => $created,
            'upload' => $invoice->hasFile() ? null : self::signedUpload($invoice),
        ], $status);
    }

    /** The id of the clashing invoice goes only to a caller who may see it. */
    private static function taken(ImportNumberTaken $taken, ?User $user): JsonResponse
    {
        return response()->json([
            'message' => $taken->getMessage(),
            ...(self::sees($user, $taken->existing) ? ['id' => $taken->existing->public_id] : []),
        ], 409);
    }

    private static function sees(?User $user, Invoice $invoice): bool
    {
        return $user === null || $invoice->case === null || $user->can('managePaymentPlan', $invoice->case);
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
    private static function signedUpload(Invoice $invoice): array
    {
        $expires = now()->addMinutes(self::UPLOAD_MINUTES);
        $path = URL::temporarySignedRoute('api.invoice-uploads.store', $expires, ['invoice' => $invoice->public_id], absolute: false);

        return ['url' => config('services.api.url').$path, 'expiresAt' => $expires->toIso8601String()];
    }
}

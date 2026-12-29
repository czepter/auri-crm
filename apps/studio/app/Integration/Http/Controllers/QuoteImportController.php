<?php

namespace App\Integration\Http\Controllers;

use App\Crm\Models\ClientCase;
use App\Documents\Http\Controllers\LegacyDocumentController as AdminLegacyDocumentController;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureApiTokenScope;
use App\Models\User;
use App\Quotes\Actions\DeleteImportedQuote;
use App\Quotes\Actions\ImportQuote;
use App\Quotes\Actions\UpdateImportedQuote;
use App\Quotes\Data\QuoteData;
use App\Quotes\Http\Controllers\QuoteImportController as AdminQuoteImportController;
use App\Quotes\Models\Quote;
use App\Quotes\Support\ImportedQuoteNumberTaken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;

/**
 * The api surface's mirror of App\Quotes\Http\Controllers\QuoteImportController.
 * A tool call carries JSON only, so an import without its file hands back a
 * signed URL that takes the bytes: single use, fifteen minutes, no bearer.
 * A staff token still has to reach the project a quote names; a machine
 * token has no crew to narrow it.
 */
class QuoteImportController extends Controller
{
    private const UPLOAD_MINUTES = 15;

    public function store(Request $request, ImportQuote $import): JsonResponse
    {
        $validated = $request->validate(AdminQuoteImportController::rules(), [], AdminQuoteImportController::attributes());
        $project = AdminQuoteImportController::project($validated);
        $actor = self::user($request);
        $scopedUser = EnsureApiTokenScope::userOf($request->user('api'));
        self::mayManage($scopedUser, $project);

        try {
            $quote = $import($validated, $project, $request->file('file'), $actor);
        } catch (ImportedQuoteNumberTaken $taken) {
            return self::taken($taken, $scopedUser);
        }

        $created = $quote->wasRecentlyCreated;

        if (! $created && ! self::sees($scopedUser, $quote)) {
            return response()->json(['message' => __('quotes.importNumberExists', ['number' => $quote->number])], 409);
        }

        return $this->answer($quote, $created, $created ? 201 : 200);
    }

    public function update(Request $request, Quote $quote, UpdateImportedQuote $update): JsonResponse
    {
        abort_unless($quote->isImported(), 404);
        $actor = self::user($request);
        $scopedUser = EnsureApiTokenScope::userOf($request->user('api'));
        self::mayManage($scopedUser, $quote->case);

        $validated = $request->validate(AdminQuoteImportController::rules(), [], AdminQuoteImportController::attributes());
        $project = AdminQuoteImportController::project($validated);
        self::mayManage($scopedUser, $project);

        try {
            $quote = $update($quote, $validated, $project, $request->file('file'), $actor);
        } catch (ImportedQuoteNumberTaken $taken) {
            return self::taken($taken, $scopedUser);
        }

        return $this->answer($quote, false, 200);
    }

    public function destroy(Request $request, Quote $quote, DeleteImportedQuote $delete): Response
    {
        abort_unless($quote->isImported(), 404);
        self::mayManage(EnsureApiTokenScope::userOf($request->user('api')), $quote->case);

        $delete($quote, self::user($request));

        return response()->noContent();
    }

    public function storeFile(Request $request, Quote $quote): JsonResponse
    {
        abort_unless($quote->isImported(), 404);
        self::mayManage(EnsureApiTokenScope::userOf($request->user('api')), $quote->case);

        $request->validate(['file' => ['required', ...AdminLegacyDocumentController::fileRules()]]);

        $quote = AdminQuoteImportController::attachFile($quote, $request->file('file'), self::user($request));

        return response()->json(['data' => QuoteData::fromModel($quote->fresh(['items', 'paymentStages', 'predecessor']))]);
    }

    public function uploadLink(Request $request, Quote $quote): JsonResponse
    {
        abort_unless($quote->isImported(), 404);
        self::mayManage(EnsureApiTokenScope::userOf($request->user('api')), $quote->case);
        abort_if($quote->hasFile(), 409, __('payments.fileExists'));

        return response()->json(['upload' => self::signedUpload($quote)]);
    }

    /** The signature is the only credential, so the answer is the file's metadata and nothing else. */
    public function upload(Request $request, Quote $quote): JsonResponse
    {
        abort_unless($quote->isImported(), 404);

        $request->validate(['file' => ['required', ...AdminLegacyDocumentController::fileRules()]]);

        $quote = AdminQuoteImportController::attachFile($quote, $request->file('file'), null);

        return response()->json(['data' => ['id' => $quote->public_id, 'fileName' => $quote->file_name, 'size' => $quote->file_size]]);
    }

    private function answer(Quote $quote, bool $created, int $status): JsonResponse
    {
        $quote = $quote->fresh(['items', 'paymentStages', 'predecessor']);

        return response()->json([
            'data' => QuoteData::fromModel($quote),
            'created' => $created,
            'upload' => $quote->hasFile() ? null : self::signedUpload($quote),
        ], $status);
    }

    /** The id of the clashing quote goes only to a caller who may see it. */
    private static function taken(ImportedQuoteNumberTaken $taken, ?User $user): JsonResponse
    {
        return response()->json([
            'message' => $taken->getMessage(),
            ...(self::sees($user, $taken->existing) ? ['id' => $taken->existing->public_id] : []),
        ], 409);
    }

    private static function sees(?User $user, Quote $quote): bool
    {
        return $user === null || $user->can('manageContracts', $quote->case);
    }

    private static function mayManage(?User $user, ClientCase $project): void
    {
        abort_if($user !== null && ! $user->can('manageContracts', $project), 403);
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
    private static function signedUpload(Quote $quote): array
    {
        $expires = now()->addMinutes(self::UPLOAD_MINUTES);
        $path = URL::temporarySignedRoute('api.quote-uploads.store', $expires, ['quote' => $quote->public_id], absolute: false);

        return ['url' => config('services.api.url').$path, 'expiresAt' => $expires->toIso8601String()];
    }
}

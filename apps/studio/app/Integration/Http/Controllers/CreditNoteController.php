<?php

namespace App\Integration\Http\Controllers;

use App\Documents\Support\InlineHtmlSanitizer;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureApiTokenScope;
use App\Notifications\NotificationService;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Data\CreditNoteRowData;
use App\Payments\Http\Controllers\InvoiceController as AdminInvoiceController;
use App\Payments\Models\CreditNote;
use App\Payments\Models\CreditNoteDraft;
use App\Payments\Models\Invoice;
use App\Payments\Notifications\CreditNoteSent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The Gutschrift on the api surface: issued through IssueCreditNote, its draft kept one per invoice as the admin builder keeps it. */
class CreditNoteController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = EnsureApiTokenScope::userOf($request->user('api'));

        $query = CreditNote::query()
            ->when($user !== null, fn (Builder $q) => $q->whereHas('invoice', fn (Builder $invoice) => $invoice
                ->where(fn (Builder $q) => $q->whereNull('case_id')
                    ->orWhereHas('case', fn (Builder $case) => $case->visibleTo($user)))))
            ->with(['invoice.case', 'invoice.contact', 'stripeRefundSkippedBy']);

        return CrmReadController::page($query, $request, CreditNoteRowData::class);
    }

    public function store(Request $request, Invoice $invoice, IssueCreditNote $issue, NotificationService $notifications): JsonResponse
    {
        $rules = AdminInvoiceController::creditNoteRules();

        $validated = $request->validate([
            ...$rules,
            'issued_on' => [...$rules['issued_on'], fn (string $attribute, mixed $value, \Closure $fail) => AdminInvoiceController::notBeforeLatestCreditNote($invoice, $attribute, $value, $fail)],
            'positions' => ['nullable', 'array', 'min:1'],
            'positions.*' => ['integer', 'min:1'],
            'amount' => ['required_without_all:positions,refund_amount', 'nullable', 'integer', 'min:1'],
            'refund_amount' => ['nullable', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'max:1000'],
            'send' => ['sometimes', 'boolean'],
            'without_stripe_refund' => ['sometimes', 'boolean'],
        ]);

        $principal = $request->user('api');
        $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
        $refundToken = ($idempotencyKey !== '' && $principal !== null)
            ? 'api:'.hash('sha256', $principal::class.'|'.$principal->getKey().'|'.$idempotencyKey)
            : null;
        $itemIds = isset($validated['positions'])
            ? IssueCreditNote::resolvePositionsToItemIds($invoice, $validated['positions'])
            : null;

        $note = $issue(
            $invoice,
            $validated['amount'] ?? null,
            $validated['reason'],
            EnsureApiTokenScope::userOf($principal),
            $validated['issued_on'] ?? null,
            InlineHtmlSanitizer::letter($validated['intro'] ?? null),
            InlineHtmlSanitizer::letter($validated['outro'] ?? null),
            idempotencyKey: $refundToken,
            skipStripeRefund: $request->boolean('without_stripe_refund'),
            itemIds: $itemIds,
            refundAmount: isset($validated['refund_amount']) ? (int) $validated['refund_amount'] : null,
        );

        $invoice->creditNoteDraft()->delete();

        $recipient = AdminInvoiceController::mailRecipient($invoice, CreditNoteSent::class);

        if ($note->wasRecentlyCreated && $request->boolean('send') && $recipient->blocker === null) {
            $notifications->send($recipient->contact, new CreditNoteSent($note));
        }

        $response = response()->json(['data' => CreditNoteRowData::fromModel($note->load('invoice.case', 'invoice.contact', 'stripeRefundSkippedBy'))], 201);

        return $note->wasRecentlyCreated
            ? $response
            : $response->header('X-Idempotent-Replay', '1');
    }

    public function showDraft(Invoice $invoice): JsonResponse
    {
        return response()->json(['data' => InlineHtmlSanitizer::letterPayload($invoice->creditNoteDraft?->payload)]);
    }

    public function saveDraft(Request $request, Invoice $invoice): JsonResponse
    {
        $validated = InlineHtmlSanitizer::letterPayload($request->validate([
            ...AdminInvoiceController::creditNoteRules(),
            'taken' => ['array'],
            'taken.*' => ['boolean'],
            'positions' => ['nullable', 'array'],
            'positions.*' => ['integer', 'min:1'],
            'credit_full_remainder' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'send' => ['boolean'],
        ]));

        $draft = CreditNoteDraft::updateOrCreate(
            ['invoice_id' => $invoice->id],
            ['payload' => $validated, 'created_by' => EnsureApiTokenScope::userOf($request->user('api'))?->id],
        );

        return response()->json(['data' => InlineHtmlSanitizer::letterPayload($draft->payload)]);
    }

    public function destroyDraft(Invoice $invoice): Response
    {
        $invoice->creditNoteDraft()->delete();

        return response()->noContent();
    }
}

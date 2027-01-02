<?php

namespace App\Integration\Http\Controllers;

use App\Crm\Models\ClientCase;
use App\Documents\Support\DocumentMergeData;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Actions\AssignInstallmentQuote;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\UpdatePaymentPlan;
use App\Payments\Data\PaymentInstallmentData;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\QuoteLines;
use App\Quotes\Models\Quote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The api surface's mirror of App\Payments\Http\Controllers\
 * PaymentPlanController and PaymentInstallmentController — same Actions,
 * `scope:` in place of the staff Policy those reuse (see QuoteController's
 * own doc comment on why no $this->authorize() call appears here).
 */
class PaymentController extends Controller
{
    public function store(Request $request, ClientCase $case, CreatePaymentPlan $create): JsonResponse
    {
        abort_unless($case->isBooked(), 404);

        $validated = $request->validate([
            'total' => ['required', 'integer', 'min:0'],
            'installments' => ['required', 'array', 'min:1'],
            'installments.*.due_on' => ['required', 'date'],
        ]);

        $plan = $create($case, $validated['total'], collect($validated['installments'])->pluck('due_on')->all());

        return response()->json(['data' => PaymentPlanData::fromModel($plan->fresh('installments'))], 201);
    }

    public function update(Request $request, PaymentPlan $paymentPlan, UpdatePaymentPlan $update): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'total' => ['required', 'integer', 'min:0'],
            'installments' => ['required', 'array', 'min:1'],
            /** Existing installment public id to keep in place; omit to create a new installment. */
            'installments.*.public_id' => ['nullable', 'string'],
            'installments.*.due_on' => ['required', 'date'],
            'installments.*.amount' => ['required', 'integer', 'min:0'],
            'installments.*.status' => ['required', 'in:scheduled,paid'],
            /** Required when marking an installment paid (YYYY-MM-DD, never in the future). */
            'installments.*.paid_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.now(StudioSettings::current()->localTimezone())->toDateString()],
        ]);

        // Same friendly 422 as PaymentPlanController::update() — the
        // constraint trigger (2026_08_09_002500) is the backstop, not the
        // only check.
        $validator->after(function ($validator) use ($request, $paymentPlan) {
            $total = (int) $request->input('total');
            $issued = $paymentPlan->installments()->whereNotNull('invoice_id')->get()
                ->mapWithKeys(fn ($row) => [$row->public_id => $row->isCancelled() ? 0 : $row->amount]);
            $sum = collect($request->input('installments', []))
                ->sum(fn ($item) => (int) ($issued[$item['public_id'] ?? ''] ?? $item['amount'] ?? 0));

            if ($sum !== $total) {
                $validator->errors()->add('installments', __('payments.sumDiffers', [
                    'sum' => DocumentMergeData::money($sum),
                    'total' => DocumentMergeData::money($total),
                ]));
            }
        });

        $validated = $validator->validate();

        $plan = $update($paymentPlan, $validated['total'], $validated['installments']);

        return response()->json(['data' => PaymentPlanData::fromModel($plan)]);
    }

    public function markPaid(Request $request, PaymentInstallment $installment, MarkInstallmentPaid $markPaid): JsonResponse
    {
        $validated = $request->validate([
            'paid_on' => ['required', 'date', 'before_or_equal:'.now(StudioSettings::current()->localTimezone())->toDateString()],
            'method' => ['required', Rule::in(SettledVia::manualValues())],
            'reference' => ['nullable', 'string', 'max:255'],
            'amount' => ['nullable', 'integer', 'min:1'],
            'expected_remaining' => ['nullable', 'integer', 'min:0'],
        ], $request->input('method') === SettledVia::Stripe->value ? ['method.in' => __('payments.stripeManualNotAllowed')] : []);

        $markPaid(
            $installment,
            SettledVia::from($validated['method']),
            $validated['paid_on'],
            $validated['reference'] ?? null,
            $this->actor($request),
            $validated['amount'] ?? null,
            expectedRemaining: $validated['expected_remaining'] ?? null,
            exactAmount: true,
        );

        return response()->json(['data' => $this->installmentData($installment->fresh())]);
    }

    public function issueInvoice(Request $request, PaymentInstallment $installment, IssueInvoice $issue): JsonResponse
    {
        $validated = $request->validate(['service_on' => ['nullable', 'date']]);
        $invoice = $issue($installment, $this->actor($request), $validated);

        return response()->json([
            'data' => $this->installmentData($installment->fresh()),
            'warnings' => QuoteLines::warningsForInvoice($invoice->fresh()),
        ]);
    }

    public function assignQuote(Request $request, PaymentInstallment $installment, AssignInstallmentQuote $assign): JsonResponse
    {
        abort_if($installment->plan === null, 404);

        $user = $this->actor($request);
        abort_if($user !== null && ! $user->can('managePaymentPlan', $installment->plan->case), 403);

        $validated = $request->validate([
            'quote_id' => ['required', 'string'],
        ]);

        $quote = Quote::query()->where('public_id', $validated['quote_id'])->first();

        if ($quote === null) {
            throw ValidationException::withMessages(['quote_id' => __('payments.quoteNotAcceptedForCase')]);
        }

        $updated = $assign($installment, $quote, $user);

        return response()->json(['data' => $this->installmentData($updated)]);
    }

    private function installmentData(PaymentInstallment $installment): PaymentInstallmentData
    {
        return PaymentInstallmentData::fromModel($installment, PaymentPlanData::labelForInstallment($installment));
    }

    /** N-04: the consenting staff member behind an OAuth token, null for a machine one. */
    private function actor(Request $request): ?User
    {
        $principal = $request->user('api');

        return $principal instanceof User ? $principal : null;
    }
}

<?php

namespace App\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Payments\Actions\AssignInstallmentQuote;
use App\Payments\Actions\DateTickedInstallment;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\UndoInstallmentPayment;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\PaymentInstallment;
use App\Quotes\Models\Quote;
use App\Support\AuditLogger;
use App\Support\LiveUpdate;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * T-07's staff action: mark one installment paid, with the date, method and
 * reference staff actually have in hand — never a status flipped on its own.
 * Reuses managePaymentPlan (App\Policies\ClientCasePolicy) rather than a new
 * capability: marking a payment settled is exactly as sensitive as creating
 * or editing the plan it belongs to.
 */
class PaymentInstallmentController extends Controller
{
    public function markPaid(Request $request, PaymentInstallment $installment, MarkInstallmentPaid $markPaid): RedirectResponse
    {
        InvoiceController::authorizeProject($installment->case());

        $validated = $request->validate([
            'paid_on' => ['required', 'date', 'before_or_equal:'.now(StudioSettings::current()->localTimezone())->toDateString()],
            'method' => ['required', Rule::in(SettledVia::manualValues())],
            'reference' => ['nullable', 'string', 'max:255'],
            'amount' => ['nullable', 'integer', 'min:1'],
            'expected_remaining' => ['nullable', 'integer', 'min:0'],
            'send_thanks' => ['sometimes', 'boolean'],
        ], $request->input('method') === SettledVia::Stripe->value ? ['method.in' => __('payments.stripeManualNotAllowed')] : []);

        $markPaid(
            $installment,
            SettledVia::from($validated['method']),
            $validated['paid_on'],
            $validated['reference'] ?? null,
            auth('staff')->user(),
            $validated['amount'] ?? null,
            expectedRemaining: $validated['expected_remaining'] ?? null,
            sendThanks: $request->boolean('send_thanks'),
        );

        return back();
    }

    public function toggleReminderAutomation(Request $request, PaymentInstallment $installment): JsonResponse|RedirectResponse
    {
        InvoiceController::authorizeProject($installment->case());

        $validated = $request->validate([
            'paused' => ['required', 'boolean'],
        ]);

        $paused = (bool) $validated['paused'];

        $updated = DB::transaction(function () use ($installment, $paused): PaymentInstallment {
            $locked = PaymentInstallment::query()
                ->with(['invoice.items', 'invoice.creditNotes', 'invoice.installments', 'plan'])
                ->lockForUpdate()
                ->findOrFail($installment->id);

            if ($locked->invoice === null
                || $locked->invoice->isImported()
                || $locked->invoice->isCancelled()
                || $locked->isCancelled()
                || ! in_array($locked->status, PaymentInstallmentStatus::open(), true)
                || $locked->remaining() <= 0
                || $locked->plan?->settled_at !== null
                || $locked->first_reminder_sent_at === null
                || $locked->reminder_escalated_at !== null) {
                throw ValidationException::withMessages(['paused' => __('payments.reminderAutomationNotActive')]);
            }

            $locked->forceFill([
                'reminder_automation_paused_at' => $paused ? now('UTC') : null,
            ])->save();

            return $locked;
        }, 3);

        AuditLogger::record(
            event: 'payments.reminder.automation_toggled',
            actor: $request->user('staff'),
            context: [
                'paused' => $paused,
                'number' => $updated->invoice?->number,
            ],
            subject: $updated->public_id,
            projectId: $updated->case()?->id,
        );

        LiveUpdate::publish();

        if ($request->expectsJson()) {
            $timezone = StudioSettings::current()->localTimezone();

            return response()->json([
                'installmentId' => $updated->public_id,
                'reminderPausedAt' => $updated->reminder_automation_paused_at?->setTimezone($timezone)->toIso8601String(),
                'nextReminderOn' => $updated->nextSecondReminderDate($timezone)?->toDateString(),
                'escalateOn' => $updated->nextEscalationDate($timezone)?->toDateString(),
            ]);
        }

        return back();
    }

    public function dateTick(Request $request, PaymentInstallment $installment, DateTickedInstallment $date): RedirectResponse
    {
        InvoiceController::authorizeProject($installment->case());

        $validated = $request->validate([
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(StudioSettings::current()->localTimezone())->toDateString()],
            'expected_paid_on' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $date(
            $installment,
            $validated['paid_on'],
            auth('staff')->user(),
            checkExpected: $request->has('expected_paid_on'),
            expectedPaidOn: $validated['expected_paid_on'] ?? null,
        );

        return back();
    }

    public function undoPaid(PaymentInstallment $installment, UndoInstallmentPayment $undo): RedirectResponse
    {
        InvoiceController::authorizeProject($installment->case());

        try {
            $undo($installment, auth('staff')->user());
        } catch (DomainException) {
            throw ValidationException::withMessages(['installment' => __('payments.undoRefused')]);
        }

        return back();
    }

    /**
     * M-06: one rate on its own invoice, straight into the compose screen.
     * Sending stays a second decision (#415).
     */
    public function issueInvoice(Request $request, PaymentInstallment $installment, IssueInvoice $issue): RedirectResponse
    {
        abort_if($installment->plan === null, 404);
        $this->authorize('managePaymentPlan', $installment->plan->case);

        if ($installment->isInvoiced()) {
            throw ValidationException::withMessages(['installments' => __('payments.alreadyInvoiced')]);
        }

        $validated = $request->validate(['service_on' => ['nullable', 'date']]);
        $invoice = $issue($installment, auth('staff')->user(), $validated);

        return redirect("/rechnungen/{$invoice->public_id}/versenden");
    }

    public function assignQuote(Request $request, PaymentInstallment $installment, AssignInstallmentQuote $assign): RedirectResponse
    {
        abort_if($installment->plan === null, 404);
        $this->authorize('managePaymentPlan', $installment->plan->case);

        $validated = $request->validate([
            'quote_id' => ['required', 'string'],
        ]);

        $quote = Quote::query()->where('public_id', $validated['quote_id'])->first();

        if ($quote === null) {
            throw ValidationException::withMessages(['quote_id' => __('payments.quoteNotAcceptedForCase')]);
        }

        $assign($installment, $quote, auth('staff')->user());

        return back();
    }
}

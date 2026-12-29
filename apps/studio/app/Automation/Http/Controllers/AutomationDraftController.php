<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Notifications\AutomationReminder;
use App\Automation\Notifications\PaymentReminderMail;
use App\Crm\Models\Contact;
use App\Enums\Capability;
use App\Http\Controllers\Controller;
use App\Notifications\NotificationService;
use App\Notifications\Support\MailPreview;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Notifications\PaymentReminder;
use App\Payments\Support\InvoicePaymentRule;
use App\Support\LiveUpdate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * #438: a client mail an automation drafted, sent or discarded by the studio.
 * Listed in the Posteingang, gated like it.
 */
class AutomationDraftController extends Controller
{
    public function compose(AutomationRun $automationRun): Response
    {
        abort_unless($automationRun->status === AutomationRunStatus::AwaitingApproval, 404);
        $this->authorizeDraft($automationRun);

        $contacts = $automationRun->contacts();
        $mail = $automationRun->anchorable instanceof PaymentInstallment ? PaymentReminderMail::class : AutomationReminder::class;

        return Inertia::render('Automation/SendDraft', [
            'draftId' => $automationRun->public_id,
            'subject' => $automationRun->subject,
            'body' => $automationRun->body,
            'recipients' => $contacts->map(fn (Contact $contact) => ['name' => $contact->name, 'email' => $contact->email])->values()->all(),
            'mailHtml' => MailPreview::html(
                new $mail($automationRun->subject, MailPreview::MESSAGE),
                $contacts->first() ?? (object) [],
            ),
        ]);
    }

    public function send(Request $request, AutomationRun $automationRun, NotificationService $notifications): RedirectResponse
    {
        $this->authorizeDraft($automationRun);

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:20000'],
        ]);

        // Claimed before sending: a second click or the new invoice reminder drawer finds nothing left to send.
        $claim = DB::transaction(function () use ($automationRun, $validated): array {
            $installment = $automationRun->anchorable instanceof PaymentInstallment
                ? PaymentInstallment::query()
                    ->with(['invoice.installments.stripeCheckoutSessions', 'invoice.installments.stripeCheckoutSettlements', 'plan.case'])
                    ->lockForUpdate()
                    ->find($automationRun->anchorable_id)
                : null;

            if ($installment !== null) {
                if ($installment->isCancelled()
                    || $installment->invoice?->isCancelled()
                    || ! in_array($installment->status, PaymentInstallmentStatus::open(), true)
                    || $installment->remaining() <= 0) {
                    return ['claimed' => 0, 'installment' => null];
                }

                if (InvoicePaymentRule::hasPendingStripePayment($installment)) {
                    throw ValidationException::withMessages(['draft' => __('payments.reminderBlockedByActiveStripe')]);
                }

                if ($installment->first_reminder_sent_at !== null || $installment->last_reminded_at !== null) {
                    return ['claimed' => 0, 'installment' => null];
                }
            }

            $claimed = AutomationRun::query()
                ->whereKey($automationRun->getKey())
                ->where('status', AutomationRunStatus::AwaitingApproval)
                ->update(['status' => AutomationRunStatus::Sent, 'subject' => $validated['subject'], 'body' => $validated['message']]);

            if ($claimed === 1 && $installment !== null) {
                $installment->forceFill(['last_reminded_at' => now('UTC')])->save();
            }

            return ['claimed' => $claimed, 'installment' => $installment];
        }, 3);

        if ($claim['claimed'] === 0) {
            WorkflowDraftController::gone();
        }

        $installment = $claim['installment'];

        $mail = $installment === null ? AutomationReminder::class : PaymentReminderMail::class;

        try {
            foreach ($automationRun->contacts() as $contact) {
                $mailBody = $installment === null ? null : (new PaymentReminder($installment))->withInvoiceLink($validated['message'], $contact);
                $notifications->send($contact, new $mail($validated['subject'], $validated['message'], $installment?->invoice, $mailBody));
            }
        } catch (Throwable $e) {
            DB::transaction(function () use ($automationRun, $installment, $e): void {
                $automationRun->update(['status' => AutomationRunStatus::Failed, 'error' => $e->getMessage()]);

                if ($installment !== null) {
                    PaymentInstallment::query()
                        ->whereKey($installment->id)
                        ->whereNull('first_reminder_sent_at')
                        ->update(['last_reminded_at' => null]);
                }
            }, 3);

            throw $e;
        }

        LiveUpdate::publish();

        return redirect('/posteingang/entwuerfe')->with('status', __('automation.draft_sent'));
    }

    public function discard(AutomationRun $automationRun): RedirectResponse
    {
        $this->authorizeDraft($automationRun);

        $claimed = AutomationRun::query()
            ->whereKey($automationRun->getKey())
            ->where('status', AutomationRunStatus::AwaitingApproval)
            ->update(['status' => AutomationRunStatus::Skipped]);

        if ($claimed === 0) {
            WorkflowDraftController::gone();
        }

        LiveUpdate::publish();

        return redirect('/posteingang/entwuerfe')->with('status', __('automation.draft_discarded'));
    }

    private function authorizeDraft(AutomationRun $run): void
    {
        abort_unless(auth('staff')->user()?->can(Capability::ManageMessages->value) ?? false, 403);

        if ($run->status !== AutomationRunStatus::AwaitingApproval) {
            WorkflowDraftController::gone();
        }

        if ($run->anchorable === null) {
            abort_unless(auth('staff')->user()->can(Capability::ViewAllCases->value), 403);

            return;
        }

        $project = AutomationRun::projectOf($run->anchorable);
        if ($project !== null) {
            $this->authorize('manageMessages', $project);
            abort_unless($run->draftOpenFor(auth('staff')->user(), $project), 403);
        }
    }
}

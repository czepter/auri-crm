<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Actions\DraftPaymentReminders;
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
use App\Support\AuditLogger;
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
        $installment = $automationRun->anchorable instanceof PaymentInstallment ? $automationRun->anchorable : null;

        if ($installment !== null && $installment->remaining() <= 0) {
            abort(404);
        }

        $subject = $automationRun->subject;
        $body = $automationRun->body;

        if ($installment !== null && $contacts->first() !== null) {
            $refreshed = (new PaymentReminder($installment))->refreshStoredDraft(
                $subject,
                $body,
                $contacts->first(),
                $automationRun->idempotency_key === DraftPaymentReminders::secondReminderDraftKey($installment),
            );
            $subject = $refreshed['subject'];
            $body = $refreshed['body'];
        }

        $mail = $installment !== null ? PaymentReminderMail::class : AutomationReminder::class;

        return Inertia::render('Automation/SendDraft', [
            'draftId' => $automationRun->public_id,
            'subject' => $subject,
            'body' => $body,
            'recipients' => $contacts->map(fn (Contact $contact) => ['name' => $contact->name, 'email' => $contact->email])->values()->all(),
            'mailHtml' => MailPreview::html(
                new $mail($subject, MailPreview::MESSAGE),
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

        // Claimed before sending: a second click, sibling recipient draft, or the invoice reminder drawer finds nothing left to send.
        $claim = DB::transaction(function () use ($automationRun, $validated): array {
            $lockedRun = AutomationRun::query()
                ->whereKey($automationRun->getKey())
                ->lockForUpdate()
                ->first();

            if ($lockedRun === null || $lockedRun->status !== AutomationRunStatus::AwaitingApproval) {
                return ['claimed' => 0, 'installment' => null, 'siblingIds' => [], 'originalSubject' => null, 'originalBody' => null, 'isSecondReminder' => false, 'previousLastRemindedAt' => null];
            }

            $installment = $lockedRun->anchorable instanceof PaymentInstallment
                ? PaymentInstallment::query()
                    ->with(['invoice.items', 'invoice.creditNotes', 'invoice.installments.stripeCheckoutSessions', 'invoice.installments.stripeCheckoutSettlements', 'plan.case'])
                    ->lockForUpdate()
                    ->find($lockedRun->anchorable_id)
                : null;

            $isSecondReminder = false;
            $previousLastRemindedAt = null;

            if ($installment !== null) {
                if ($installment->isCancelled()
                    || $installment->invoice?->isCancelled()
                    || ! in_array($installment->status, PaymentInstallmentStatus::open(), true)
                    || $installment->remaining() <= 0) {
                    return ['claimed' => 0, 'installment' => null, 'siblingIds' => [], 'originalSubject' => null, 'originalBody' => null, 'isSecondReminder' => false, 'previousLastRemindedAt' => null];
                }

                if (InvoicePaymentRule::hasPendingStripePayment($installment)) {
                    throw ValidationException::withMessages(['draft' => __('payments.reminderBlockedByActiveStripe')]);
                }

                $isSecondReminder = $lockedRun->idempotency_key === DraftPaymentReminders::secondReminderDraftKey($installment);

                if ($isSecondReminder) {
                    if ($installment->second_reminder_sent_at !== null) {
                        return ['claimed' => 0, 'installment' => null, 'siblingIds' => [], 'originalSubject' => null, 'originalBody' => null, 'isSecondReminder' => true, 'previousLastRemindedAt' => null];
                    }
                } elseif ($installment->first_reminder_sent_at !== null || $installment->last_reminded_at !== null) {
                    return ['claimed' => 0, 'installment' => null, 'siblingIds' => [], 'originalSubject' => null, 'originalBody' => null, 'isSecondReminder' => false, 'previousLastRemindedAt' => null];
                }
            }

            $originalSubject = $lockedRun->subject;
            $originalBody = $lockedRun->body;

            $claimed = AutomationRun::query()
                ->whereKey($lockedRun->getKey())
                ->where('status', AutomationRunStatus::AwaitingApproval)
                ->update(['status' => AutomationRunStatus::Sent, 'subject' => $validated['subject'], 'body' => $validated['message']]);

            $siblingIds = [];

            if ($claimed === 1 && $installment !== null) {
                $siblingIds = AutomationRun::query()
                    ->whereMorphedTo('anchorable', $installment)
                    ->where('status', AutomationRunStatus::AwaitingApproval)
                    ->whereKeyNot($lockedRun->getKey())
                    ->lockForUpdate()
                    ->pluck('id')
                    ->all();

                if ($siblingIds !== []) {
                    AutomationRun::query()
                        ->whereIn('id', $siblingIds)
                        ->update(['status' => AutomationRunStatus::Skipped]);
                }

                $previousLastRemindedAt = $installment->last_reminded_at;
                $now = now('UTC');
                $installment->forceFill($isSecondReminder
                    ? ['second_reminder_sent_at' => $now, 'last_reminded_at' => $now]
                    : ['last_reminded_at' => $now])->save();
            }

            return [
                'claimed' => $claimed,
                'installment' => $installment,
                'siblingIds' => $siblingIds,
                'originalSubject' => $originalSubject,
                'originalBody' => $originalBody,
                'isSecondReminder' => $isSecondReminder,
                'previousLastRemindedAt' => $previousLastRemindedAt,
            ];
        }, 3);

        if ($claim['claimed'] === 0) {
            WorkflowDraftController::gone();
        }

        $installment = $claim['installment'];

        $mail = $installment === null ? AutomationReminder::class : PaymentReminderMail::class;

        try {
            foreach ($automationRun->contacts() as $contact) {
                $mailBody = $installment === null ? null : (new PaymentReminder($installment))->withInvoiceLink($validated['message'], $contact);
                $notifications->sendNow($contact, new $mail($validated['subject'], $validated['message'], $installment?->invoice, $mailBody));
            }
        } catch (Throwable $e) {
            if ($installment !== null) {
                DB::transaction(function () use ($automationRun, $installment, $claim): void {
                    AutomationRun::query()
                        ->whereKey($automationRun->getKey())
                        ->update([
                            'status' => AutomationRunStatus::AwaitingApproval,
                            'subject' => $claim['originalSubject'],
                            'body' => $claim['originalBody'],
                        ]);

                    if ($claim['siblingIds'] !== []) {
                        AutomationRun::query()
                            ->whereIn('id', $claim['siblingIds'])
                            ->update(['status' => AutomationRunStatus::AwaitingApproval]);
                    }

                    if ($claim['isSecondReminder']) {
                        PaymentInstallment::query()
                            ->whereKey($installment->id)
                            ->update([
                                'second_reminder_sent_at' => null,
                                'last_reminded_at' => $claim['previousLastRemindedAt'],
                            ]);
                    } else {
                        PaymentInstallment::query()
                            ->whereKey($installment->id)
                            ->whereNull('first_reminder_sent_at')
                            ->update(['last_reminded_at' => null]);
                    }
                }, 3);

                report($e);

                throw ValidationException::withMessages(['draft' => __('payments.reminderDeliveryFailed')]);
            }

            $automationRun->update(['status' => AutomationRunStatus::Failed, 'error' => $e->getMessage()]);

            throw $e;
        }

        if ($installment !== null && $claim['isSecondReminder']) {
            AuditLogger::record(
                event: 'payments.reminder.second_sent',
                actor: auth('staff')->user(),
                context: [
                    'number' => $installment->invoice?->number,
                    'installment' => $installment->public_id,
                    'contact' => $automationRun->contacts()->first()?->public_id,
                ],
                subject: $installment->public_id,
                projectId: $installment->case()?->id,
            );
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

        if ($automationRun->anchorable instanceof PaymentInstallment
            && $automationRun->idempotency_key === DraftPaymentReminders::secondReminderDraftKey($automationRun->anchorable)) {
            app(DraftPaymentReminders::class)->escalateDiscardedIfDue($automationRun->anchorable);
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
        } elseif ($run->anchorable instanceof PaymentInstallment) {
            abort_unless($run->paymentDraftOpenFor(auth('staff')->user(), null), 403);
        }
    }
}

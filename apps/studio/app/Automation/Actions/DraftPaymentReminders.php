<?php

namespace App\Automation\Actions;

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Notifications\PaymentReminderMail;
use App\Models\StudioSettings;
use App\Notifications\NotificationService;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Notifications\PaymentReminder;
use App\Payments\Support\InvoiceMailRecipient;
use App\Payments\Support\InvoicePaymentRule;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * AURIC-816: two-stage payment reminders replace the old Fibonacci draft ladder.
 * Stage 1 is sent manually from the invoice drawer (stamping first_reminder_sent_at).
 * Stage 2 goes out automatically 7 days later when still open and unpaused.
 * 7 days after Stage 2, still-open unpaused installments escalate to "Anrufen" on the studio list.
 *
 * Legacy rows carrying only client_reminders_sent (first_reminder_sent_at === null)
 * are never touched and existing AutomationRun drafts are never deleted.
 */
class DraftPaymentReminders
{
    private const SECOND_REMINDER_DAYS = 7;

    private const ESCALATION_DAYS = 7;

    public function __construct(
        private readonly NotificationService $notifications,
    ) {}

    public function __invoke(): void
    {
        $settings = StudioSettings::current();

        if (! (bool) $settings->payments_reminders_enabled || (bool) $settings->portal_maintenance_enabled) {
            return;
        }

        $timezone = $settings->localTimezone();
        $cutoffDate = now($timezone)->startOfDay()->subDays(self::SECOND_REMINDER_DAYS)->toDateString();
        $escalationCutoffDate = now($timezone)->startOfDay()->subDays(self::ESCALATION_DAYS)->toDateString();

        $this->sendSecondReminders($timezone, $cutoffDate);
        $this->escalateUnpaid($timezone, $escalationCutoffDate);
    }

    private function sendSecondReminders(string $timezone, string $cutoffDate): void
    {
        $candidates = PaymentInstallment::query()
            ->whereIn('status', PaymentInstallmentStatus::open())
            ->whereNull('cancelled_at')
            ->invoiced()
            ->own()
            ->whereNotNull('first_reminder_sent_at')
            ->whereNull('second_reminder_sent_at')
            ->whereNull('reminder_automation_paused_at')
            ->where(fn ($q) => $q->whereNull('payment_plan_id')->orWhereHas('plan', fn ($plan) => $plan->whereNull('settled_at')))
            ->whereHas('invoice', fn ($invoice) => $invoice->whereNull('cancelled_at')->whereNull('imported_at'))
            ->with(['invoice.contact', 'invoice.case', 'invoice.installments.stripeCheckoutSessions', 'invoice.installments.stripeCheckoutSettlements', 'plan.case'])
            ->get()
            ->filter(fn (PaymentInstallment $installment) => $installment->first_reminder_sent_at->setTimezone($timezone)->toDateString() <= $cutoffDate);

        foreach ($candidates as $candidate) {
            $claim = DB::transaction(function () use ($candidate, $timezone, $cutoffDate): ?array {
                $locked = PaymentInstallment::query()
                    ->with(['invoice.contact', 'invoice.case', 'invoice.installments.stripeCheckoutSessions', 'invoice.installments.stripeCheckoutSettlements', 'plan.case'])
                    ->lockForUpdate()
                    ->find($candidate->id);

                if ($locked === null
                    || $locked->isCancelled()
                    || ! in_array($locked->status, PaymentInstallmentStatus::open(), true)
                    || $locked->remaining() <= 0
                    || $locked->invoice === null
                    || $locked->invoice->isCancelled()
                    || $locked->invoice->isImported()
                    || $locked->plan?->settled_at !== null
                    || $locked->first_reminder_sent_at === null
                    || $locked->first_reminder_sent_at->setTimezone($timezone)->toDateString() > $cutoffDate
                    || $locked->second_reminder_sent_at !== null
                    || $locked->reminder_automation_paused_at !== null
                    || InvoicePaymentRule::hasPendingStripePayment($locked)) {
                    return null;
                }

                $recipient = InvoiceMailRecipient::for($locked->invoice, PaymentReminderMail::class);

                if ($recipient->blocker !== null) {
                    return null;
                }

                $contact = $recipient->contact;
                $now = now('UTC');
                $draft = (new PaymentReminder($locked))->secondDraft($contact);

                $openDrafts = AutomationRun::query()
                    ->whereMorphedTo('anchorable', $locked)
                    ->where('status', AutomationRunStatus::AwaitingApproval)
                    ->lockForUpdate()
                    ->get(['id', 'subject', 'body']);

                if ($openDrafts->isNotEmpty()) {
                    AutomationRun::query()
                        ->whereIn('id', $openDrafts->pluck('id'))
                        ->update([
                            'status' => AutomationRunStatus::Sent,
                            'subject' => $draft['subject'],
                            'body' => $draft['body'],
                        ]);
                }

                $previousLastRemindedAt = $locked->last_reminded_at;

                $locked->forceFill([
                    'second_reminder_sent_at' => $now,
                    'last_reminded_at' => $now,
                ])->save();

                return [
                    'installment' => $locked,
                    'contact' => $contact,
                    'draft' => $draft,
                    'previousLastRemindedAt' => $previousLastRemindedAt,
                    'revertedDrafts' => $openDrafts->map(fn (AutomationRun $run) => [
                        'id' => $run->id,
                        'subject' => $run->subject,
                        'body' => $run->body,
                    ])->all(),
                ];
            }, 3);

            if ($claim === null) {
                continue;
            }

            $locked = $claim['installment'];
            $contact = $claim['contact'];
            $draft = $claim['draft'];

            try {
                $mailBody = (new PaymentReminder($locked))->withInvoiceLink($draft['body'], $contact);
                $this->notifications->sendNow(
                    $contact,
                    new PaymentReminderMail($draft['subject'], $draft['body'], $locked->invoice, $mailBody),
                );
            } catch (Throwable $e) {
                DB::transaction(function () use ($locked, $claim): void {
                    PaymentInstallment::query()
                        ->whereKey($locked->id)
                        ->update([
                            'second_reminder_sent_at' => null,
                            'last_reminded_at' => $claim['previousLastRemindedAt'],
                        ]);

                    foreach ($claim['revertedDrafts'] as $savedDraft) {
                        AutomationRun::query()
                            ->whereKey($savedDraft['id'])
                            ->update([
                                'status' => AutomationRunStatus::AwaitingApproval,
                                'subject' => $savedDraft['subject'],
                                'body' => $savedDraft['body'],
                            ]);
                    }
                }, 3);

                report($e);

                continue;
            }

            AuditLogger::record(
                event: 'payments.reminder.second_sent',
                actor: null,
                context: [
                    'number' => $locked->invoice->number,
                    'installment' => $locked->public_id,
                    'contact_id' => $contact->public_id,
                ],
                subject: $locked->public_id,
                projectId: $locked->case()?->id,
            );
        }
    }

    private function escalateUnpaid(string $timezone, string $cutoffDate): void
    {
        $candidates = PaymentInstallment::query()
            ->whereIn('status', PaymentInstallmentStatus::open())
            ->whereNull('cancelled_at')
            ->invoiced()
            ->own()
            ->whereNotNull('second_reminder_sent_at')
            ->whereNull('reminder_escalated_at')
            ->whereNull('reminder_automation_paused_at')
            ->where(fn ($q) => $q->whereNull('payment_plan_id')->orWhereHas('plan', fn ($plan) => $plan->whereNull('settled_at')))
            ->whereHas('invoice', fn ($invoice) => $invoice->whereNull('cancelled_at')->whereNull('imported_at'))
            ->with(['invoice.installments.stripeCheckoutSessions', 'invoice.installments.stripeCheckoutSettlements', 'plan.case'])
            ->get()
            ->filter(fn (PaymentInstallment $installment) => $installment->second_reminder_sent_at->setTimezone($timezone)->toDateString() <= $cutoffDate);

        foreach ($candidates as $candidate) {
            if (InvoicePaymentRule::hasPendingStripePayment($candidate)) {
                continue;
            }

            $updated = PaymentInstallment::query()
                ->whereKey($candidate->id)
                ->whereIn('status', PaymentInstallmentStatus::open())
                ->whereNull('cancelled_at')
                ->whereNotNull('second_reminder_sent_at')
                ->whereNull('reminder_escalated_at')
                ->whereNull('reminder_automation_paused_at')
                ->update(['reminder_escalated_at' => now('UTC')]);

            if ($updated > 0) {
                AuditLogger::record(
                    event: 'payments.reminder.escalated',
                    actor: null,
                    context: [
                        'number' => $candidate->invoice?->number,
                        'installment' => $candidate->public_id,
                    ],
                    subject: $candidate->public_id,
                    projectId: $candidate->case()?->id,
                );
            }
        }
    }
}

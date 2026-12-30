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

    public static function secondReminderDraftKey(PaymentInstallment $installment): string
    {
        return PaymentInstallment::secondReminderDraftKey($installment->id);
    }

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
            ->whereHas('invoice', fn ($invoice) => $invoice->whereNull('cancelled_at')->whereNull('imported_at')->whereNotNull('sent_at'))
            ->with(['invoice.contact', 'invoice.case', 'invoice.items', 'invoice.creditNotes', 'invoice.installments.stripeCheckoutSessions', 'invoice.installments.stripeCheckoutSettlements', 'plan.case'])
            ->get()
            ->filter(fn (PaymentInstallment $installment) => $installment->first_reminder_sent_at->setTimezone($timezone)->toDateString() <= $cutoffDate);

        foreach ($candidates as $candidate) {
            $claim = DB::transaction(function () use ($candidate, $timezone, $cutoffDate): ?array {
                $locked = PaymentInstallment::query()
                    ->with(['invoice.contact', 'invoice.case', 'invoice.items', 'invoice.creditNotes', 'invoice.installments.stripeCheckoutSessions', 'invoice.installments.stripeCheckoutSettlements', 'plan.case'])
                    ->lockForUpdate()
                    ->find($candidate->id);

                if ($locked === null
                    || $locked->isCancelled()
                    || ! in_array($locked->status, PaymentInstallmentStatus::open(), true)
                    || $locked->openAmountAfterCredits() <= 0
                    || $locked->invoice === null
                    || $locked->invoice->isCancelled()
                    || $locked->invoice->isImported()
                    || $locked->invoice->sent_at === null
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
                $draftKey = self::secondReminderDraftKey($locked);

                if ($this->hasUnresolvedStripeSession($locked)) {
                    AutomationRun::query()->firstOrCreate(
                        ['idempotency_key' => $draftKey],
                        [
                            'anchorable_type' => $locked->getMorphClass(),
                            'anchorable_id' => $locked->getKey(),
                            'fired_at' => $now,
                            'status' => AutomationRunStatus::AwaitingApproval,
                            'subject' => $draft['subject'],
                            'body' => $draft['body'],
                            'contact_ids' => [$contact->id],
                        ],
                    );

                    return null;
                }

                if (AutomationRun::query()
                    ->where('idempotency_key', $draftKey)
                    ->where('status', AutomationRunStatus::Skipped)
                    ->exists()) {
                    return null;
                }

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
                    'contact' => $contact->public_id,
                ],
                subject: $locked->public_id,
                projectId: $locked->case()?->id,
            );
        }
    }

    public function escalateDiscardedIfDue(PaymentInstallment $installment): void
    {
        $settings = StudioSettings::current();

        if (! (bool) $settings->payments_reminders_enabled || (bool) $settings->portal_maintenance_enabled) {
            return;
        }

        $timezone = $settings->localTimezone();
        $cutoffDate = now($timezone)->startOfDay()->subDays(self::SECOND_REMINDER_DAYS + self::ESCALATION_DAYS)->toDateString();

        $fresh = PaymentInstallment::query()
            ->whereKey($installment->id)
            ->whereIn('status', PaymentInstallmentStatus::open())
            ->whereNull('cancelled_at')
            ->invoiced()
            ->own()
            ->whereNotNull('first_reminder_sent_at')
            ->whereNull('second_reminder_sent_at')
            ->whereNull('reminder_escalated_at')
            ->whereNull('reminder_automation_paused_at')
            ->where(fn ($q) => $q->whereNull('payment_plan_id')->orWhereHas('plan', fn ($plan) => $plan->whereNull('settled_at')))
            ->whereHas('invoice', fn ($invoice) => $invoice->whereNull('cancelled_at')->whereNull('imported_at')->whereNotNull('sent_at'))
            ->with(['invoice.items', 'invoice.creditNotes', 'invoice.installments.stripeCheckoutSessions', 'invoice.installments.stripeCheckoutSettlements', 'plan.case'])
            ->first();

        if ($fresh === null
            || $fresh->openAmountAfterCredits() <= 0
            || $fresh->first_reminder_sent_at->setTimezone($timezone)->toDateString() > $cutoffDate
            || ! $this->hasDiscardedSecondReminderDraft($fresh)
            || InvoicePaymentRule::hasBlockingStripeSessionForEscalation($fresh)) {
            return;
        }

        $this->escalateInstallment($fresh, requireSecondReminderSent: false);
    }

    private function escalateUnpaid(string $timezone, string $cutoffDate): void
    {
        $discardedCutoffDate = now($timezone)->startOfDay()->subDays(self::SECOND_REMINDER_DAYS + self::ESCALATION_DAYS)->toDateString();

        $base = fn () => PaymentInstallment::query()
            ->whereIn('status', PaymentInstallmentStatus::open())
            ->whereNull('cancelled_at')
            ->invoiced()
            ->own()
            ->whereNull('reminder_escalated_at')
            ->whereNull('reminder_automation_paused_at')
            ->where(fn ($q) => $q->whereNull('payment_plan_id')->orWhereHas('plan', fn ($plan) => $plan->whereNull('settled_at')))
            ->whereHas('invoice', fn ($invoice) => $invoice->whereNull('cancelled_at')->whereNull('imported_at')->whereNotNull('sent_at'))
            ->with(['invoice.items', 'invoice.creditNotes', 'invoice.installments.stripeCheckoutSessions', 'invoice.installments.stripeCheckoutSettlements', 'plan.case']);

        $afterSecond = $base()
            ->whereNotNull('second_reminder_sent_at')
            ->get()
            ->filter(fn (PaymentInstallment $installment) => $installment->openAmountAfterCredits() > 0
                && $installment->second_reminder_sent_at->setTimezone($timezone)->toDateString() <= $cutoffDate);

        foreach ($afterSecond as $candidate) {
            if (! InvoicePaymentRule::hasBlockingStripeSessionForEscalation($candidate)) {
                $this->escalateInstallment($candidate, requireSecondReminderSent: true);
            }
        }

        $afterDiscardedDraft = $base()
            ->whereNotNull('first_reminder_sent_at')
            ->whereNull('second_reminder_sent_at')
            ->get()
            ->filter(fn (PaymentInstallment $installment) => $installment->openAmountAfterCredits() > 0
                && $installment->first_reminder_sent_at->setTimezone($timezone)->toDateString() <= $discardedCutoffDate
                && $this->hasDiscardedSecondReminderDraft($installment));

        foreach ($afterDiscardedDraft as $candidate) {
            if (! InvoicePaymentRule::hasBlockingStripeSessionForEscalation($candidate)) {
                $this->escalateInstallment($candidate, requireSecondReminderSent: false);
            }
        }
    }

    private function escalateInstallment(PaymentInstallment $candidate, bool $requireSecondReminderSent): void
    {
        $query = PaymentInstallment::query()
            ->whereKey($candidate->id)
            ->whereIn('status', PaymentInstallmentStatus::open())
            ->whereNull('cancelled_at')
            ->whereNull('reminder_escalated_at')
            ->whereNull('reminder_automation_paused_at');

        $updated = ($requireSecondReminderSent
            ? $query->whereNotNull('second_reminder_sent_at')
            : $query->whereNotNull('first_reminder_sent_at')->whereNull('second_reminder_sent_at'))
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

    private function hasDiscardedSecondReminderDraft(PaymentInstallment $installment): bool
    {
        return AutomationRun::query()
            ->where('idempotency_key', self::secondReminderDraftKey($installment))
            ->where('status', AutomationRunStatus::Skipped)
            ->exists();
    }

    private function hasUnresolvedStripeSession(PaymentInstallment $installment): bool
    {
        $rows = $installment->invoice !== null
            ? $installment->invoice->installments
            : collect([$installment]);

        $settledSessionIds = $rows
            ->flatMap(fn (PaymentInstallment $row) => $row->stripeCheckoutSettlements->pluck('session_id'))
            ->flip()
            ->all();

        foreach ($rows as $row) {
            $trackedIds = [];

            foreach ($row->stripeCheckoutSessions as $session) {
                $trackedIds[$session->session_id] = true;

                if ($session->expired_at === null
                    && $session->failed_at === null
                    && ! isset($settledSessionIds[$session->session_id])) {
                    return true;
                }
            }

            if ($row->stripe_checkout_session_id !== null
                && ! isset($trackedIds[$row->stripe_checkout_session_id])
                && ! isset($settledSessionIds[$row->stripe_checkout_session_id])) {
                return true;
            }
        }

        return false;
    }
}

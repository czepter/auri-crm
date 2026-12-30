<?php

namespace App\Automation\Actions;

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Notifications\PaymentReminderMail;
use App\Crm\Models\ClientCase;
use App\Models\User;
use App\Notifications\NotificationService;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Notifications\PaymentReminder;
use App\Payments\Support\InvoiceMailRecipient;
use App\Payments\Support\InvoicePaymentRule;
use App\Support\AuditLogger;
use App\Support\LiveUpdate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class SendFirstPaymentReminder
{
    public function __construct(
        private readonly NotificationService $notifications,
    ) {}

    /** @return array{sent: bool, installment: PaymentInstallment} */
    public function __invoke(
        Invoice $invoice,
        User $actor,
        string $subject,
        string $message,
        ?string $installmentPublicId = null,
        ?string $sendToken = null,
    ): array {
        $tokenKey = $sendToken === null ? null : "invoice-reminder-token:{$invoice->id}:{$sendToken}";

        if ($tokenKey !== null && ! Cache::add($tokenKey, true, now()->addMinutes(10))) {
            $target = $this->resolveTarget($invoice->fresh(['installments', 'items', 'creditNotes']), $installmentPublicId);

            return ['sent' => false, 'installment' => $target ?? $invoice->installments()->firstOrFail()];
        }

        try {
            $claim = DB::transaction(function () use ($invoice, $subject, $message, $installmentPublicId): array {
                if ($invoice->case_id !== null) {
                    ClientCase::query()->whereKey($invoice->case_id)->lockForUpdate()->first();
                }

                $lockedInvoice = Invoice::query()
                    ->with(['contact', 'case', 'items', 'creditNotes'])
                    ->lockForUpdate()
                    ->findOrFail($invoice->id);

                if ($lockedInvoice->isImported() || $lockedInvoice->isCancelled()) {
                    throw ValidationException::withMessages(['reminder' => __('payments.cancelledNotRemindable')]);
                }

                if ($lockedInvoice->sent_at === null) {
                    throw ValidationException::withMessages(['reminder' => __('payments.unsentNotRemindable')]);
                }

                $installments = PaymentInstallment::query()
                    ->where('invoice_id', $lockedInvoice->id)
                    ->orderBy('due_on')
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->with(['plan.case', 'stripeCheckoutSessions', 'stripeCheckoutSettlements'])
                    ->get();

                $installments->each->setRelation('invoice', $lockedInvoice);
                $lockedInvoice->setRelation('installments', $installments);

                $target = $this->resolveTarget($lockedInvoice, $installmentPublicId);

                if ($target === null) {
                    throw ValidationException::withMessages(['reminder' => __('payments.alreadyPaidNotRemindable')]);
                }

                if (InvoicePaymentRule::hasPendingStripePayment($target)) {
                    throw ValidationException::withMessages(['reminder' => __('payments.reminderBlockedByActiveStripe')]);
                }

                $legacySent = AutomationRun::query()
                    ->whereMorphedTo('anchorable', $target)
                    ->where('status', AutomationRunStatus::Sent)
                    ->exists();

                if ($target->first_reminder_sent_at !== null || $target->last_reminded_at !== null || $legacySent) {
                    return ['claimed' => false, 'installment' => $target];
                }

                $contact = InvoiceMailRecipient::for($lockedInvoice, PaymentReminderMail::class)->orFail('recipient');
                $now = now('UTC');

                // Transition open legacy Posteingang drafts atomically without deleting them.
                $openDrafts = AutomationRun::query()
                    ->whereMorphedTo('anchorable', $target)
                    ->where('status', AutomationRunStatus::AwaitingApproval)
                    ->lockForUpdate()
                    ->get(['id', 'subject', 'body']);

                if ($openDrafts->isNotEmpty()) {
                    AutomationRun::query()
                        ->whereIn('id', $openDrafts->pluck('id'))
                        ->update([
                            'status' => AutomationRunStatus::Sent,
                            'subject' => $subject,
                            'body' => $message,
                        ]);
                }

                $target->forceFill([
                    'first_reminder_sent_at' => $now,
                    'last_reminded_at' => $now,
                ])->save();

                return [
                    'claimed' => true,
                    'invoice' => $lockedInvoice,
                    'installment' => $target,
                    'contact' => $contact,
                    'revertedDrafts' => $openDrafts->map(fn (AutomationRun $run) => [
                        'id' => $run->id,
                        'subject' => $run->subject,
                        'body' => $run->body,
                    ])->all(),
                ];
            }, 3);
        } catch (ValidationException $e) {
            if ($tokenKey !== null) {
                Cache::forget($tokenKey);
            }

            throw $e;
        }

        if (! $claim['claimed']) {
            return ['sent' => false, 'installment' => $claim['installment']];
        }

        $lockedInvoice = $claim['invoice'];
        $target = $claim['installment'];
        $contact = $claim['contact'];

        try {
            $mailBody = (new PaymentReminder($target))->withInvoiceLink($message, $contact);
            $this->notifications->sendNow(
                $contact,
                new PaymentReminderMail($subject, $message, $lockedInvoice, $mailBody),
            );
        } catch (Throwable $e) {
            if ($tokenKey !== null) {
                Cache::forget($tokenKey);
            }

            DB::transaction(function () use ($target, $claim): void {
                PaymentInstallment::query()
                    ->whereKey($target->id)
                    ->update([
                        'first_reminder_sent_at' => null,
                        'last_reminded_at' => null,
                    ]);

                foreach ($claim['revertedDrafts'] as $draft) {
                    AutomationRun::query()
                        ->whereKey($draft['id'])
                        ->update([
                            'status' => AutomationRunStatus::AwaitingApproval,
                            'subject' => $draft['subject'],
                            'body' => $draft['body'],
                        ]);
                }
            }, 3);

            report($e);

            throw ValidationException::withMessages(['reminder' => __('payments.reminderDeliveryFailed')]);
        }

        AuditLogger::record(
            event: 'payments.reminder.first_sent',
            actor: $actor,
            context: [
                'number' => $lockedInvoice->number,
                'installment' => $target->public_id,
                'contact' => $contact->public_id,
            ],
            subject: $target->public_id,
            projectId: $lockedInvoice->case_id,
        );

        LiveUpdate::publish();

        return ['sent' => true, 'installment' => $target->fresh()];
    }

    private function resolveTarget(Invoice $invoice, ?string $installmentPublicId): ?PaymentInstallment
    {
        $open = $invoice->installments
            ->filter(fn (PaymentInstallment $row) => in_array($row->status, PaymentInstallmentStatus::open(), true) && ! $row->isCancelled() && $row->openAmountAfterCredits() > 0)
            ->values();

        if ($installmentPublicId !== null) {
            return $open->firstWhere('public_id', $installmentPublicId);
        }

        $legacySentIds = $open->isEmpty()
            ? []
            : AutomationRun::query()
                ->where('anchorable_type', (new PaymentInstallment)->getMorphClass())
                ->whereIn('anchorable_id', $open->pluck('id'))
                ->where('status', AutomationRunStatus::Sent)
                ->pluck('anchorable_id')
                ->flip()
                ->all();

        $isUnreminded = fn (PaymentInstallment $row): bool => $row->first_reminder_sent_at === null
            && $row->last_reminded_at === null
            && ! isset($legacySentIds[$row->id]);

        return $open->first(fn (PaymentInstallment $row) => $row->isLate() && $isUnreminded($row))
            ?? $open->first($isUnreminded)
            ?? $open->first(fn (PaymentInstallment $row) => $row->isLate())
            ?? $open->first();
    }
}

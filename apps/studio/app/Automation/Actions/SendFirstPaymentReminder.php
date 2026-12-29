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
            $target = $this->resolveTarget($invoice->fresh(['installments']), $installmentPublicId);

            return ['sent' => false, 'installment' => $target ?? $invoice->installments()->firstOrFail()];
        }

        try {
            $outcome = DB::transaction(function () use ($invoice, $actor, $subject, $message, $installmentPublicId): array {
                if ($invoice->case_id !== null) {
                    ClientCase::query()->whereKey($invoice->case_id)->lockForUpdate()->first();
                }

                $lockedInvoice = Invoice::query()
                    ->with(['contact', 'case'])
                    ->lockForUpdate()
                    ->findOrFail($invoice->id);

                if ($lockedInvoice->isImported() || $lockedInvoice->isCancelled()) {
                    throw ValidationException::withMessages(['reminder' => __('payments.cancelledNotRemindable')]);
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

                if ($target->first_reminder_sent_at !== null) {
                    return ['sent' => false, 'installment' => $target];
                }

                $contact = InvoiceMailRecipient::for($lockedInvoice, PaymentReminderMail::class)->orFail('recipient');
                $now = now('UTC');

                // Transition open legacy Posteingang drafts atomically without deleting them.
                AutomationRun::query()
                    ->whereMorphedTo('anchorable', $target)
                    ->where('status', AutomationRunStatus::AwaitingApproval)
                    ->lockForUpdate()
                    ->update([
                        'status' => AutomationRunStatus::Sent,
                        'subject' => $subject,
                        'body' => $message,
                    ]);

                $target->forceFill([
                    'first_reminder_sent_at' => $now,
                    'last_reminded_at' => $now,
                ])->save();

                $mailBody = (new PaymentReminder($target))->withInvoiceLink($message, $contact);
                $this->notifications->sendNow(
                    $contact,
                    new PaymentReminderMail($subject, $message, $lockedInvoice, $mailBody),
                );

                AuditLogger::record(
                    event: 'payments.reminder.first_sent',
                    actor: $actor,
                    context: [
                        'number' => $lockedInvoice->number,
                        'installment' => $target->public_id,
                        'recipient' => $contact->email,
                    ],
                    subject: $target->public_id,
                    projectId: $lockedInvoice->case_id,
                );

                return ['sent' => true, 'installment' => $target->fresh()];
            }, 3);
        } catch (ValidationException $e) {
            if ($tokenKey !== null) {
                Cache::forget($tokenKey);
            }

            throw $e;
        } catch (Throwable $e) {
            if ($tokenKey !== null) {
                Cache::forget($tokenKey);
            }

            report($e);

            throw ValidationException::withMessages(['reminder' => __('payments.reminderDeliveryFailed')]);
        }

        if ($outcome['sent']) {
            LiveUpdate::publish();
        }

        return $outcome;
    }

    private function resolveTarget(Invoice $invoice, ?string $installmentPublicId): ?PaymentInstallment
    {
        $open = $invoice->installments
            ->filter(fn (PaymentInstallment $row) => in_array($row->status, PaymentInstallmentStatus::open(), true) && ! $row->isCancelled() && $row->remaining() > 0)
            ->values();

        if ($installmentPublicId !== null) {
            return $open->firstWhere('public_id', $installmentPublicId);
        }

        return $open->first(fn (PaymentInstallment $row) => $row->isLate()) ?? $open->first();
    }
}

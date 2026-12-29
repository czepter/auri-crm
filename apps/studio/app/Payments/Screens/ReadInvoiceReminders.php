<?php

namespace App\Payments\Screens;

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Documents\Data\TimelineEntryData;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;

class ReadInvoiceReminders
{
    /** @return list<TimelineEntryData> */
    public function __invoke(Invoice $invoice): array
    {
        $invoice->loadMissing('installments');

        $runs = AutomationRun::query()
            ->whereNull('automation_rule_id')
            ->where('anchorable_type', (new PaymentInstallment)->getMorphClass())
            ->whereIn('anchorable_id', $invoice->installments->modelKeys())
            ->whereIn('status', [AutomationRunStatus::Sent, AutomationRunStatus::AwaitingApproval])
            ->get();

        $entries = [];
        $installmentsWithNewStage = [];

        foreach ($invoice->installments as $installment) {
            if ($installment->first_reminder_sent_at !== null) {
                $installmentsWithNewStage[$installment->id] = true;
                $entries[] = TimelineEntryData::at('reminded', $installment->first_reminder_sent_at);
            }

            if ($installment->second_reminder_sent_at !== null) {
                $entries[] = TimelineEntryData::at('remindedSecond', $installment->second_reminder_sent_at);
            }

            if ($installment->reminder_escalated_at !== null) {
                $entries[] = TimelineEntryData::at('reminderEscalated', $installment->reminder_escalated_at);
            }
        }

        // Legacy sent drafts that were not transitioned as part of the new 1st reminder.
        foreach ($runs->where('status', AutomationRunStatus::Sent) as $run) {
            if (isset($installmentsWithNewStage[$run->anchorable_id])) {
                continue;
            }

            $entries[] = TimelineEntryData::at('reminded', $run->updated_at);
        }

        $draft = $invoice->isCancelled()
            ? null
            : $runs->first(fn (AutomationRun $run) => $run->status === AutomationRunStatus::AwaitingApproval && ! isset($installmentsWithNewStage[$run->anchorable_id]));

        return $draft === null
            ? $entries
            : [...$entries, TimelineEntryData::next('reminderDraft', "/posteingang/entwuerfe/{$draft->public_id}/senden")];
    }
}

<?php

namespace App\Payments\Screens;

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Documents\Data\TimelineEntryData;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;

class ReadInvoiceReminders
{
    /** @return list<TimelineEntryData> the reminders sent so far, and the draft waiting in the Posteingang as next step */
    public function __invoke(Invoice $invoice): array
    {
        $runs = AutomationRun::query()
            ->whereNull('automation_rule_id')
            ->where('anchorable_type', (new PaymentInstallment)->getMorphClass())
            ->whereIn('anchorable_id', $invoice->installments->modelKeys())
            ->whereIn('status', [AutomationRunStatus::Sent, AutomationRunStatus::AwaitingApproval])
            ->get();

        $entries = $runs->where('status', AutomationRunStatus::Sent)
            ->map(fn (AutomationRun $run) => TimelineEntryData::at('reminded', $run->updated_at))
            ->values()
            ->all();

        $draft = $invoice->isCancelled() ? null : $runs->firstWhere('status', AutomationRunStatus::AwaitingApproval);

        return $draft === null ? $entries : [...$entries, TimelineEntryData::next('reminderDraft', "/posteingang/entwuerfe/{$draft->public_id}/senden")];
    }
}

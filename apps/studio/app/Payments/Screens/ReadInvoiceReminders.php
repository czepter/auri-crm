<?php

namespace App\Payments\Screens;

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Documents\Data\TimelineEntryData;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class ReadInvoiceReminders
{
    /**
     * Latest sent legacy AutomationRun timestamp per installment id for a collection of invoices.
     *
     * @param  Collection<int, Invoice>  $invoices
     * @return array<int, CarbonImmutable>
     */
    public static function legacySentMap(Collection $invoices): array
    {
        $rateIds = $invoices
            ->flatMap(fn (Invoice $invoice) => $invoice->installments->pluck('id'))
            ->unique()
            ->values()
            ->all();

        if ($rateIds === []) {
            return [];
        }

        $runs = AutomationRun::query()
            ->where('anchorable_type', (new PaymentInstallment)->getMorphClass())
            ->whereIn('anchorable_id', $rateIds)
            ->where('status', AutomationRunStatus::Sent)
            ->orderByDesc('updated_at')
            ->get(['anchorable_id', 'updated_at', 'fired_at']);

        $map = [];

        foreach ($runs as $run) {
            if (isset($map[$run->anchorable_id])) {
                continue;
            }

            $at = $run->updated_at ?? $run->fired_at;
            if ($at !== null) {
                $map[$run->anchorable_id] = CarbonImmutable::instance($at);
            }
        }

        return $map;
    }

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
        $remindedInstallments = [];

        foreach ($invoice->installments as $installment) {
            if ($installment->first_reminder_sent_at !== null) {
                $installmentsWithNewStage[$installment->id] = true;
                $remindedInstallments[$installment->id] = true;
                $entries[] = TimelineEntryData::at('reminded', $installment->first_reminder_sent_at);
            } elseif ($installment->last_reminded_at !== null) {
                $remindedInstallments[$installment->id] = true;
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
            $remindedInstallments[$run->anchorable_id] = true;

            if (isset($installmentsWithNewStage[$run->anchorable_id])) {
                continue;
            }

            $entries[] = TimelineEntryData::at('reminded', $run->updated_at);
        }

        $draft = $invoice->isCancelled()
            ? null
            : $runs->first(fn (AutomationRun $run) => $run->status === AutomationRunStatus::AwaitingApproval && ! isset($remindedInstallments[$run->anchorable_id]));

        return $draft === null
            ? $entries
            : [...$entries, TimelineEntryData::next('reminderDraft', "/posteingang/entwuerfe/{$draft->public_id}/senden")];
    }
}

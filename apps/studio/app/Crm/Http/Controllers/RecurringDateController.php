<?php

namespace App\Crm\Http\Controllers;

use App\Automation\Actions\StartYearlyWorkflows;
use App\Automation\Actions\StopWorkflowRun;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Models\WorkflowRun;
use App\Crm\Enums\RecurringDateKind;
use App\Crm\Models\ClientCase;
use App\Crm\Models\RecurringDate;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** AURIC-150: the yearly dates the recurring workflows read, and nothing else. */
class RecurringDateController extends Controller
{
    public function store(Request $request, ClientCase $case, StartYearlyWorkflows $start): RedirectResponse
    {
        $this->authorize('manageMessages', $case);

        $data = $request->validate([
            'kind' => ['required', Rule::enum(RecurringDateKind::class)],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);

        $case->recurringDates()->create($data);
        $start($case);

        return back();
    }

    public function destroy(ClientCase $case, RecurringDate $recurringDate, StopWorkflowRun $stop): RedirectResponse
    {
        $this->authorize('manageMessages', $case);

        WorkflowRun::query()
            ->where('recurring_date_id', $recurringDate->id)
            ->whereIn('status', [WorkflowRunStatus::Running, WorkflowRunStatus::Waiting])
            ->get()
            ->each(fn (WorkflowRun $run) => $stop($run, WorkflowReason::AnchorMissing));

        $recurringDate->delete();

        return back();
    }
}

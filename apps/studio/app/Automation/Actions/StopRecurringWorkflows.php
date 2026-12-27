<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Models\WorkflowRun;
use App\Crm\Models\Contact;

/**
 * AURIC-149: an unsubscribe ends the yearly runs on the contact's cases at
 * once. Other runs stop at their next mail, where the guardrail finds every
 * recipient unsubscribed.
 */
class StopRecurringWorkflows
{
    public function __construct(private readonly StopWorkflowRun $stop) {}

    public function __invoke(Contact $contact): void
    {
        WorkflowRun::query()
            ->whereIn('case_id', $contact->cases()->select('cases.id'))
            ->whereIn('status', [WorkflowRunStatus::Running, WorkflowRunStatus::Waiting])
            ->with('version')
            ->get()
            ->filter(fn (WorkflowRun $run) => collect($run->version->graph['nodes'])->firstWhere('type', 'trigger')['params']['kind'] === 'yearly')
            ->each(fn (WorkflowRun $run) => ($this->stop)($run, WorkflowReason::Unsubscribed));
    }
}

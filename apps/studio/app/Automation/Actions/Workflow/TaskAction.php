<?php

namespace App\Automation\Actions\Workflow;

use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Support\WorkflowAction;
use App\Automation\Support\WorkflowPlaceholders;
use App\Automation\Support\WorkflowStep;
use App\Crm\Actions\AssignTask;
use App\Crm\Actions\CreateTask;
use App\Crm\Enums\TaskAudience;
use App\Crm\Models\ClientCase;
use App\Models\StudioSettings;

class TaskAction implements WorkflowAction
{
    public function __construct(
        private readonly WorkflowPlaceholders $placeholders,
        private readonly CreateTask $tasks,
    ) {}

    public function missingFacts(array $params, ClientCase $case): array
    {
        return [];
    }

    public function run(array $params, WorkflowStep $step): WorkflowStepResult
    {
        [$title] = $this->placeholders->fill($params['title'], $step->case, $step->case->primaryContact());

        ($this->tasks)([
            'case_id' => $step->case->id,
            'title' => $title,
            'audience' => TaskAudience::Internal,
            'due_on' => now(StudioSettings::current()->localTimezone())->addDays($params['due_in_days'])->toDateString(),
            'assignee_id' => AssignTask::userId($params['assignee'] ?? null),
        ]);

        return WorkflowStepResult::Sent;
    }
}

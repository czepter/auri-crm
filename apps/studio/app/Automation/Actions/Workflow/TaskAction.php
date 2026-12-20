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
use App\Crm\Models\Task;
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

        // A chain (Gestalten → Bestellen → Ausliefern) waits on the task this run made before.
        $previous = ($params['waits_on_previous'] ?? false)
            ? Task::query()->where('workflow_run_id', $step->run->id)->latest('id')->value('id')
            : null;

        ($this->tasks)([
            'case_id' => $step->case->id,
            'workflow_run_id' => $step->run->id,
            'depends_on_task_id' => $previous,
            'title' => $title,
            'audience' => TaskAudience::Internal,
            'due_on' => now(StudioSettings::current()->localTimezone())->addDays($params['due_in_days'])->toDateString(),
            'assignee_id' => AssignTask::userId($params['assignee'] ?? null),
        ]);

        return WorkflowStepResult::Sent;
    }
}

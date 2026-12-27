<?php

namespace App\Automation\Actions\Workflow;

use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Support\WorkflowAction;
use App\Automation\Support\WorkflowStep;
use App\Crm\Actions\CreateTask;
use App\Crm\Actions\ShareQuestionnaire;
use App\Crm\Enums\TaskAudience;
use App\Crm\Models\ClientCase;
use App\Crm\Models\FormInstance;
use App\Models\StudioSettings;

/**
 * Releasing mails the customer, so it is a customer send: only in automatic
 * mode with automatic sending unlocked. Every other time the studio gets the
 * task to release it by hand.
 */
class ReleaseQuestionnaireAction implements WorkflowAction
{
    public function __construct(
        private readonly CreateTask $tasks,
        private readonly ShareQuestionnaire $share,
    ) {}

    public function missingFacts(array $params, ClientCase $case): array
    {
        return FormInstance::query()->where('case_id', $case->id)->exists() ? [] : ['Fragebogen'];
    }

    public function run(array $params, WorkflowStep $step): WorkflowStepResult
    {
        $questionnaire = $this->questionnaire($step->case);

        if ($questionnaire === null && $this->missingFacts($params, $step->case) === []) {
            return WorkflowStepResult::Skipped;
        }

        if ($step->send && $questionnaire !== null && config('automation.workflow_auto_send')) {
            ($this->share)($questionnaire, true);

            return WorkflowStepResult::Sent;
        }

        ($this->tasks)([
            'case_id' => $step->case->id,
            'workflow_run_id' => $step->run->id,
            'title' => 'Fragebogen freigeben',
            'audience' => TaskAudience::Internal,
            'due_on' => now(StudioSettings::current()->localTimezone())->toDateString(),
        ]);

        return WorkflowStepResult::Draft;
    }

    private function questionnaire(ClientCase $case): ?FormInstance
    {
        return FormInstance::query()->where('case_id', $case->id)->whereNull('shared_at')->oldest('id')->first();
    }
}

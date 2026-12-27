<?php

namespace App\Automation\Actions\Workflow;

use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Support\WorkflowAction;
use App\Automation\Support\WorkflowStep;
use App\Crm\Actions\AdvanceLeadStage;
use App\Crm\Enums\StageAnchor;
use App\Crm\Enums\StagePipeline;
use App\Crm\Models\ClientCase;
use App\Crm\Support\CrmVocabulary;
use DomainException;

class SetStatusAction implements WorkflowAction
{
    public function __construct(
        private readonly CrmVocabulary $stages,
        private readonly AdvanceLeadStage $advance,
    ) {}

    public function missingFacts(array $params, ClientCase $case): array
    {
        return [];
    }

    public function run(array $params, WorkflowStep $step): WorkflowStepResult
    {
        $lead = $step->case->lead;
        $stage = $this->stages->byKey(StagePipeline::Lead, $params['stage']);

        // Booking is a person's decision (AURIC-33), never a workflow's.
        if ($lead === null || $stage === null || $stage->anchor === StageAnchor::Won) {
            return WorkflowStepResult::Skipped;
        }

        try {
            ($this->advance)($lead, $stage);
        } catch (DomainException) {
            return WorkflowStepResult::Skipped;
        }

        return WorkflowStepResult::Sent;
    }
}

<?php

namespace App\Automation\Actions\Workflow;

use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Support\WorkflowAction;
use App\Automation\Support\WorkflowPlaceholders;
use App\Automation\Support\WorkflowStep;
use App\Crm\Models\ClientCase;

class NoteAction implements WorkflowAction
{
    public function __construct(private readonly WorkflowPlaceholders $placeholders) {}

    public function missingFacts(array $params, ClientCase $case): array
    {
        return [];
    }

    public function run(array $params, WorkflowStep $step): WorkflowStepResult
    {
        [$text] = $this->placeholders->fill($params['text'], $step->case, $step->case->primaryContact());

        $step->case->notes()->create(['author_id' => null, 'body' => $text]);

        return WorkflowStepResult::Sent;
    }
}

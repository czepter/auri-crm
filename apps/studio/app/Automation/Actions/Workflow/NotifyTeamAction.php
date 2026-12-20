<?php

namespace App\Automation\Actions\Workflow;

use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Notifications\AutomationReminder;
use App\Automation\Support\WorkflowAction;
use App\Automation\Support\WorkflowPlaceholders;
use App\Automation\Support\WorkflowStep;
use App\Crm\Models\ClientCase;
use App\Crm\Support\StudioAudience;
use App\Notifications\NotificationService;

class NotifyTeamAction implements WorkflowAction
{
    public function __construct(
        private readonly WorkflowPlaceholders $placeholders,
        private readonly StudioAudience $audience,
        private readonly NotificationService $notifications,
    ) {}

    public function missingFacts(array $params, ClientCase $case): array
    {
        return [];
    }

    public function run(array $params, WorkflowStep $step): WorkflowStepResult
    {
        [$text] = $this->placeholders->fill($params['text'], $step->case, null);
        $notice = new AutomationReminder($step->run->definition->name, $text);

        foreach ($this->audience->forCase($step->case) as $user) {
            $this->notifications->send($user, $notice);
        }

        return WorkflowStepResult::Sent;
    }
}

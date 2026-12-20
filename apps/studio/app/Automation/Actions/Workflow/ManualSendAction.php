<?php

namespace App\Automation\Actions\Workflow;

use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Support\WorkflowAction;
use App\Automation\Support\WorkflowPlaceholders;
use App\Automation\Support\WorkflowStep;
use App\Crm\Actions\CreateTask;
use App\Crm\Enums\TaskAudience;
use App\Crm\Models\ClientCase;
use App\Models\StudioSettings;

/**
 * AURIC-153: a channel without a connection. The studio gets the finished
 * text as a task, sends it itself and ticks it off; the tick is the log
 * entry (DeliverWorkflowEvent::sentByHand).
 */
class ManualSendAction implements WorkflowAction
{
    public const TITLES = ['whatsapp' => 'WhatsApp senden', 'sms' => 'SMS senden', 'instagram' => 'Instagram-Nachricht senden'];

    public function __construct(
        private readonly WorkflowPlaceholders $placeholders,
        private readonly CreateTask $tasks,
    ) {}

    public function missingFacts(array $params, ClientCase $case): array
    {
        return $this->placeholders->fill($params['body'], $case, $case->primaryContact())[1];
    }

    public function run(array $params, WorkflowStep $step): WorkflowStepResult
    {
        $contact = $step->case->primaryContact();
        [$body] = $this->placeholders->fill($params['body'], $step->case, $contact);

        ($this->tasks)([
            'case_id' => $step->case->id,
            'contact_id' => $contact?->id,
            'workflow_run_id' => $step->run->id,
            'workflow_node_id' => $step->nodeId,
            'send_channel' => $params['channel'],
            'title' => self::TITLES[$params['channel']],
            'description' => $contact === null ? $body : MessageAction::greeting(collect([$contact]))."\n\n".$body,
            'audience' => TaskAudience::Internal,
            'due_on' => now(StudioSettings::current()->localTimezone())->toDateString(),
        ]);

        return WorkflowStepResult::Draft;
    }
}

<?php

namespace App\Automation\Support;

use App\Automation\Models\WorkflowRun;
use App\Crm\Models\ClientCase;

final readonly class WorkflowStep
{
    /**
     * @param  string  $effectKey  the idempotency reference a send carries, the same on every retry
     * @param  bool  $send  false means draft: the mode is not automatic, or a fact is missing
     */
    public function __construct(
        public WorkflowRun $run,
        public ClientCase $case,
        public string $nodeId,
        public string $effectKey,
        public bool $send,
        public WorkflowStepNote $note = new WorkflowStepNote,
    ) {}
}

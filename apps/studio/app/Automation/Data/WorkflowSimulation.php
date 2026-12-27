<?php

namespace App\Automation\Data;

use App\Automation\Enums\WorkflowRunStatus;

final readonly class WorkflowSimulation
{
    /**
     * @param  WorkflowRunStatus  $status  waiting when the run still waits once the events run out
     * @param  list<WorkflowSimulationStep>  $steps
     */
    public function __construct(
        public WorkflowRunStatus $status,
        public array $steps,
    ) {}
}

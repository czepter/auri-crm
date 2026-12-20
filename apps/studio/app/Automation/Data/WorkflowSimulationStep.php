<?php

namespace App\Automation\Data;

use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowStepResult;
use Carbon\CarbonImmutable;

/** One node a simulated run entered, at the simulated time it entered it. */
final readonly class WorkflowSimulationStep
{
    /**
     * @param  ?WorkflowStepResult  $result  what an action would have done (sent means would send), or why the run ended here
     * @param  ?CarbonImmutable  $until  when a wait node would wake or time out
     * @param  ?string  $calendar  at a branch on the requested date, what the calendar check found (WishDateCalendar::summary)
     */
    public function __construct(
        public string $nodeId,
        public string $type,
        public CarbonImmutable $at,
        public ?WorkflowStepResult $result = null,
        public ?WorkflowReason $reason = null,
        public ?CarbonImmutable $until = null,
        public ?string $calendar = null,
    ) {}
}

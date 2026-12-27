<?php

namespace App\Automation\Support;

use RuntimeException;

/** Reported by the tick when a run woke well after its due time: the scheduler was down or cannot keep up. */
class WorkflowsBehind extends RuntimeException
{
    public function __construct(public readonly int $seconds)
    {
        parent::__construct('Workflow runs woke late');
    }

    /** @return array{delay_seconds: int} */
    public function context(): array
    {
        return ['delay_seconds' => $this->seconds];
    }
}

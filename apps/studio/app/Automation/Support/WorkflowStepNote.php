<?php

namespace App\Automation\Support;

use App\Integration\Support\DraftImprovement;

/** What a handler reports back for the run log beside its result. */
final class WorkflowStepNote
{
    public ?DraftImprovement $ai = null;

    public function text(): ?string
    {
        return $this->ai === null ? null : ($this->ai->aiUsed ? 'mit KI verbessert' : $this->ai->notice);
    }
}

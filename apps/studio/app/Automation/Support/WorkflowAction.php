<?php

namespace App\Automation\Support;

use App\Automation\Enums\WorkflowStepResult;
use App\Crm\Models\ClientCase;

/**
 * The handler of one action kind from the graph registry. run() is called
 * at most once per effect key; a crash after it leaves the run failed
 * rather than calling it again.
 */
interface WorkflowAction
{
    /**
     * The placeholders this step needs and the case cannot fill. Any of them
     * turns a send into a draft.
     *
     * @param  array<string, mixed>  $params
     * @return list<string>
     */
    public function missingFacts(array $params, ClientCase $case): array;

    /**
     * Throw RetryableStepFailure only when nothing has happened yet.
     *
     * @param  array<string, mixed>  $params
     */
    public function run(array $params, WorkflowStep $step): WorkflowStepResult;
}

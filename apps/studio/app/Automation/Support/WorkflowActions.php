<?php

namespace App\Automation\Support;

/** Which handler runs an action kind of the graph registry (resources/js/lib/workflow/registry.ts). */
class WorkflowActions
{
    /** @var array<string, class-string<WorkflowAction>> */
    private array $handlers = [];

    /** @param  class-string<WorkflowAction>  $handler */
    public function register(string $kind, string $handler): void
    {
        $this->handlers[$kind] = $handler;
    }

    public function for(string $kind): ?WorkflowAction
    {
        return isset($this->handlers[$kind]) ? app($this->handlers[$kind]) : null;
    }
}

<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\WorkflowDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A switched-off workflow of the studio's own: an inquiry starts it and it ends at once, as a draft to build on. */
class CreateBlankWorkflow
{
    public function __construct(private readonly SaveWorkflowDraft $save) {}

    public function __invoke(string $name): WorkflowDefinition
    {
        return DB::transaction(function () use ($name) {
            $definition = WorkflowDefinition::create([
                'key' => 'eigener-'.Str::lower(Str::random(8)),
                'name' => $name,
                'mode' => WorkflowMode::Off,
            ]);

            ($this->save)($definition, ['schema_version' => 1, 'nodes' => [
                ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'ende'],
                ['id' => 'ende', 'type' => 'end', 'params' => []],
            ]]);

            return $definition;
        });
    }
}

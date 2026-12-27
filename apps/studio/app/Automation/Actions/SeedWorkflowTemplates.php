<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Support\WorkflowTemplates;
use Illuminate\Support\Facades\DB;

/**
 * Every standard workflow the studio does not have yet, switched off and
 * published, so turning one on is the only step left. Matched on key: a
 * second pass creates nothing and leaves the studio's changes alone.
 */
class SeedWorkflowTemplates
{
    public function __construct(private readonly WorkflowTemplates $templates) {}

    public function __invoke(): int
    {
        $created = 0;

        foreach ($this->templates->all() as $template) {
            DB::transaction(function () use ($template, &$created) {
                $definition = WorkflowDefinition::query()->firstOrCreate(['key' => $template['key']], [
                    'name' => $template['name'],
                    'mode' => WorkflowMode::Off,
                    'source_template_key' => $template['key'],
                    'source_template_version' => $template['version'],
                ]);

                if (! $definition->wasRecentlyCreated) {
                    return;
                }

                $definition->versions()->create([
                    'version' => 1,
                    'status' => WorkflowVersionStatus::Published,
                    'graph' => $this->templates->graph($template),
                    'source_template_version' => $template['version'],
                    'validated_at' => now(),
                    'published_at' => now(),
                ]);
                $created++;
            });
        }

        return $created;
    }
}

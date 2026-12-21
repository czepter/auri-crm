<?php

use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Crm\Models\ClientCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('turns paused workflows off and stops their open runs, twice without further change', function () {
    $migration = require database_path('migrations/2026_12_21_180000_remove_paused_workflow_mode.php');
    $runOf = function (string $key, WorkflowRunStatus $status = WorkflowRunStatus::Waiting) {
        $definition = WorkflowDefinition::create(['key' => $key, 'name' => $key, 'mode' => WorkflowMode::Draft]);
        $version = $definition->versions()->create([
            'version' => 1,
            'status' => WorkflowVersionStatus::Published,
            'graph' => ['schema_version' => 1, 'nodes' => [['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'end'], ['id' => 'end', 'type' => 'end', 'params' => []]]],
            'published_at' => now(),
        ]);

        return WorkflowRun::create([
            'workflow_definition_id' => $definition->id,
            'workflow_version_id' => $version->id,
            'case_id' => ClientCase::factory()->create()->id,
            'status' => $status,
            'current_node_id' => 'start',
            'wake_at' => now()->addDay(),
            'dedupe_key' => 'test',
        ]);
    };

    $paused = $runOf('pausiert');
    $active = $runOf('aktiv');
    DB::statement('ALTER TABLE workflow_definitions DROP CONSTRAINT workflow_definitions_mode_check');
    DB::table('workflow_definitions')->where('id', $paused->workflow_definition_id)->update(['mode' => 'paused']);

    $migration->up();
    $migration->up();

    expect(DB::table('workflow_definitions')->where('id', $paused->workflow_definition_id)->value('mode'))->toBe('off')
        ->and($paused->refresh()->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($paused->wake_at)->toBeNull()
        ->and($paused->logs()->count())->toBe(1)
        ->and($paused->logs()->sole()->reason_code)->toBe(WorkflowReason::ModeOff->value)
        ->and($active->refresh()->status)->toBe(WorkflowRunStatus::Waiting);
});

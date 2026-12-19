<?php

use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowRunLog;
use App\Automation\Models\WorkflowVersion;
use App\Crm\Models\ClientCase;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function workflowDefinition(string $key = 'anfrage'): WorkflowDefinition
{
    return WorkflowDefinition::create(['key' => $key, 'name' => 'Anfrage']);
}

function publishedVersion(WorkflowDefinition $definition, int $version = 1): WorkflowVersion
{
    return $definition->versions()->create([
        'version' => $version,
        'status' => WorkflowVersionStatus::Published,
        'graph' => ['nodes' => [['id' => 'start', 'type' => 'trigger']]],
        'published_at' => now(),
    ]);
}

function workflowRun(WorkflowVersion $version, ClientCase $case, string $dedupeKey = 'inquiry.received:1'): WorkflowRun
{
    return WorkflowRun::create([
        'workflow_definition_id' => $version->workflow_definition_id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'status' => WorkflowRunStatus::Waiting,
        'current_node_id' => 'start',
        'wake_at' => now()->addDay(),
        'dedupe_key' => $dedupeKey,
    ]);
}

it('starts no second run for the same event on the same case', function () {
    $version = publishedVersion(workflowDefinition());
    $case = ClientCase::factory()->create();
    workflowRun($version, $case);

    expect(fn () => DB::transaction(fn () => workflowRun($version, $case)))
        ->toThrow(UniqueConstraintViolationException::class);

    workflowRun($version, $case, 'inquiry.received:2');
    workflowRun($version, ClientCase::factory()->create());

    expect(WorkflowRun::count())->toBe(3);
});

it('pins a run only to a version of its own definition', function () {
    $foreign = publishedVersion(workflowDefinition('galerie'));
    $case = ClientCase::factory()->create();

    expect(fn () => DB::transaction(fn () => WorkflowRun::create([
        'workflow_definition_id' => workflowDefinition()->id,
        'workflow_version_id' => $foreign->id,
        'case_id' => $case->id,
        'dedupe_key' => 'x',
    ])))->toThrow(QueryException::class);
});

it('allows one draft per definition', function () {
    $definition = workflowDefinition();
    $draft = fn (int $version) => $definition->versions()->create(['version' => $version, 'graph' => []]);
    $draft(1);

    expect(fn () => DB::transaction(fn () => $draft(2)))->toThrow(UniqueConstraintViolationException::class);
});

it('freezes a published version except for archiving it', function () {
    $version = publishedVersion(workflowDefinition());

    expect(fn () => DB::transaction(fn () => DB::table('workflow_versions')->where('id', $version->id)->update(['graph' => '{}'])))
        ->toThrow(QueryException::class, 'immutable')
        ->and(fn () => DB::transaction(fn () => DB::table('workflow_versions')->where('id', $version->id)->update(['status' => 'draft'])))
        ->toThrow(QueryException::class, 'immutable');

    $version->update(['status' => WorkflowVersionStatus::Archived]);

    expect(fn () => DB::transaction(fn () => DB::table('workflow_versions')->where('id', $version->id)->update(['status' => 'published'])))
        ->toThrow(QueryException::class, 'immutable')
        ->and($version->fresh()->status)->toBe(WorkflowVersionStatus::Archived);
});

it('keeps the run log append-only and each effect unique', function () {
    $run = workflowRun(publishedVersion(workflowDefinition()), ClientCase::factory()->create());
    $log = fn () => $run->logs()->create([
        'node_id' => 'mail-1',
        'occurred_at' => now(),
        'result' => WorkflowStepResult::Draft,
        'effect_key' => 'run:1:mail-1',
        'version' => 1,
    ]);
    $entry = $log();

    expect(fn () => DB::transaction($log))->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('workflow_run_logs')->where('id', $entry->id)->update(['result' => 'sent'])))
        ->toThrow(QueryException::class, 'append-only')
        ->and(fn () => $entry->update(['result' => WorkflowStepResult::Sent]))->toThrow(RuntimeException::class);
});

it('scopes every workflow table to the current studio', function () {
    $run = workflowRun(publishedVersion(workflowDefinition()), ClientCase::factory()->create());
    $run->logs()->create(['node_id' => 'start', 'occurred_at' => now(), 'result' => WorkflowStepResult::Skipped, 'version' => 1]);

    expect(WorkflowRunLog::count())->toBe(1);

    config(['tenancy.tenant_id' => '00000000-0000-4000-8000-00000000dead']);

    expect(WorkflowDefinition::count())->toBe(0)
        ->and(WorkflowVersion::count())->toBe(0)
        ->and(WorkflowRun::count())->toBe(0)
        ->and(WorkflowRunLog::count())->toBe(0);
});

it('indexes open runs by wake time and runs by case', function () {
    $indexes = DB::table('pg_indexes')->where('tablename', 'workflow_runs')->pluck('indexdef', 'indexname');

    expect($indexes['workflow_runs_open_wake_at'])->toContain('(wake_at)')->toContain('WHERE')
        ->and($indexes['workflow_runs_tenant_id_case_id_index'])->toContain('(tenant_id, case_id)');
});

<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Actions\PublishWorkflowVersion;
use App\Automation\Actions\SaveWorkflowDraft;
use App\Automation\Actions\WakeWorkflowRun;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowVersion;
use App\Automation\Support\WorkflowAction;
use App\Automation\Support\WorkflowActions;
use App\Automation\Support\WorkflowGraphCheck;
use App\Automation\Support\WorkflowStep;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

class DraftingWorkflowAction implements WorkflowAction
{
    public function missingFacts(array $params, ClientCase $case): array
    {
        return [];
    }

    public function run(array $params, WorkflowStep $step): WorkflowStepResult
    {
        return WorkflowStepResult::Draft;
    }
}

beforeEach(function () {
    foreach (['message', 'task', 'notify_team', 'release_questionnaire'] as $kind) {
        app(WorkflowActions::class)->register($kind, DraftingWorkflowAction::class);
    }
    Notification::fake();
});

/** @param  list<string>  $steps  action node ids between trigger and end, a one-day wait after the first */
function versionGraph(array $steps): array
{
    $nodes = [['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => $steps[0]]];

    foreach ($steps as $i => $id) {
        $next = $steps[$i + 1] ?? 'end';
        $task = ['id' => $id, 'type' => 'action', 'params' => ['kind' => 'task', 'title' => $id, 'due_in_days' => 0]];

        if ($i === 0 && count($steps) > 1) {
            $nodes[] = $task + ['next' => "{$id}_wait"];
            $nodes[] = ['id' => "{$id}_wait", 'type' => 'wait', 'params' => ['kind' => 'duration', 'amount' => 1, 'unit' => 'days'], 'next' => $next];
        } else {
            $nodes[] = $task + ['next' => $next];
        }
    }

    $nodes[] = ['id' => 'end', 'type' => 'end', 'params' => new stdClass];

    return ['schema_version' => 1, 'nodes' => $nodes];
}

function startRun(WorkflowDefinition $definition, ?ClientCase $case = null): WorkflowRun
{
    $case ??= tap(ClientCase::factory()->create(), fn (ClientCase $case) => $case->attachContact(Contact::factory()->create(), CaseContactRole::Primary));

    $version = $definition->published()->sole();

    return WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => collect($version->graph['nodes'])->firstWhere('type', 'trigger')['id'],
        'dedupe_key' => fake()->uuid(),
    ]);
}

function publishGraph(WorkflowDefinition $definition, array $graph): WorkflowVersion
{
    app(SaveWorkflowDraft::class)($definition, $graph);

    return app(PublishWorkflowVersion::class)($definition);
}

it('keeps a running run on its version after a new one is published', function () {
    $definition = WorkflowDefinition::create(['key' => 'anfrage', 'name' => 'Anfrage', 'mode' => WorkflowMode::Draft]);
    $first = publishGraph($definition, versionGraph(['old_a', 'old_b']));

    $old = app(AdvanceWorkflowRun::class)(startRun($definition));
    expect($old->status)->toBe(WorkflowRunStatus::Waiting);

    $second = publishGraph($definition, versionGraph(['new_a', 'new_b']));

    expect($first->refresh()->status)->toBe(WorkflowVersionStatus::Archived)
        ->and($second->version)->toBe(2)
        ->and($definition->published()->sole()->id)->toBe($second->id);

    $this->travel(2)->days();
    app(WakeWorkflowRun::class)($old);
    $new = app(AdvanceWorkflowRun::class)(startRun($definition));

    expect($old->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and($old->logs()->orderBy('id')->get(['node_id', 'version'])->toArray())
        ->toBe([['node_id' => 'old_a', 'version' => 1], ['node_id' => 'old_b', 'version' => 1]])
        ->and($new->workflow_version_id)->toBe($second->id)
        ->and($new->logs()->sole()->only(['node_id', 'version']))->toBe(['node_id' => 'new_a', 'version' => 2]);
});

it('edits one draft until it is published, then opens the next version', function () {
    $definition = WorkflowDefinition::create(['key' => 'anfrage', 'name' => 'Anfrage']);
    $draft = app(SaveWorkflowDraft::class)($definition, versionGraph(['a']));
    $same = app(SaveWorkflowDraft::class)($definition, versionGraph(['b']));

    expect($same->id)->toBe($draft->id)
        ->and($same->graph['nodes'][1]['id'])->toBe('b');

    $published = app(PublishWorkflowVersion::class)($definition);
    $next = app(SaveWorkflowDraft::class)($definition, versionGraph(['c']));

    expect($published->refresh())
        ->status->toBe(WorkflowVersionStatus::Published)
        ->validated_at->not->toBeNull()
        ->graph->toEqual(versionGraph(['b']))
        ->and($next->version)->toBe(2)
        ->and($next->status)->toBe(WorkflowVersionStatus::Draft)
        ->and(fn () => $published->update(['graph' => versionGraph(['c'])]))->toThrow(QueryException::class);
});

it('refuses to publish an invalid graph or a missing draft', function () {
    $definition = WorkflowDefinition::create(['key' => 'anfrage', 'name' => 'Anfrage']);
    $graph = versionGraph(['a']);
    $graph['nodes'][1]['next'] = 'start';
    $draft = app(SaveWorkflowDraft::class)($definition, $graph);

    expect(fn () => app(PublishWorkflowVersion::class)($definition))->toThrow(ValidationException::class, 'Der Ablauf führt im Kreis.')
        ->and($draft->refresh()->status)->toBe(WorkflowVersionStatus::Draft);

    $draft->delete();

    expect(fn () => app(PublishWorkflowVersion::class)($definition))->toThrow(ValidationException::class);
});

it('keeps every archived version, pinned by a run or not', function () {
    $definition = WorkflowDefinition::create(['key' => 'anfrage', 'name' => 'Anfrage']);
    publishGraph($definition, versionGraph(['a', 'b']));
    app(AdvanceWorkflowRun::class)(startRun($definition));

    foreach (['c', 'd', 'e', 'f'] as $node) {
        publishGraph($definition, versionGraph([$node]));
    }

    expect($definition->versions()->pluck('version')->sort()->values()->all())->toBe([1, 2, 3, 4, 5])
        ->and($definition->versions()->where('status', WorkflowVersionStatus::Archived)->count())->toBe(4);
});

it('backfills restored_from from the audit trail, once', function () {
    $definition = WorkflowDefinition::create(['key' => 'angebot', 'name' => 'Angebot']);
    foreach (['a', 'b', 'c'] as $step) {
        publishGraph($definition, versionGraph([$step]));
    }

    $definition->versions()->where('version', 2)->update(['restored_from' => 1]);
    DB::table('audit_logs')->insert([
        'tenant_id' => config('tenancy.tenant_id'),
        'public_id' => 'al_restore_backfill',
        'event' => 'workflow.restored',
        'subject' => $definition->public_id,
        'context' => json_encode(['version' => 3, 'from' => 1]),
        'created_at' => now(),
    ]);

    $backfill = require database_path('migrations/2026_12_21_140000_backfill_workflow_version_restored_from.php');
    $backfill->up();
    $backfill->up();

    expect($definition->versions()->orderBy('version')->pluck('restored_from', 'version')->all())->toBe([1 => null, 2 => 1, 3 => 1]);
});

it('reads every graph shape ever published', function (array $graph) {
    expect(app(WorkflowGraphCheck::class)->errors($graph))->toBe([]);

    $definition = WorkflowDefinition::create(['key' => fake()->unique()->slug(2), 'name' => 'Alt']);
    publishGraph($definition, $graph);
    $run = app(AdvanceWorkflowRun::class)(startRun($definition));

    while ($run->status === WorkflowRunStatus::Waiting) {
        $node = collect($graph['nodes'])->firstWhere('id', $run->current_node_id);
        app(WakeWorkflowRun::class)($run, $node['params']['kind'] === 'event' ? 'on_timeout' : 'next');
        $run->refresh();
    }

    expect($run->status)->toBeIn([WorkflowRunStatus::Done, WorkflowRunStatus::Stopped]);
})->with(fn () => collect(glob(__DIR__.'/../../Fixtures/workflow-graphs/*.json'))
    ->flatMap(fn (string $file) => json_decode(file_get_contents($file), true))
    ->map(fn (array $graph) => [$graph])
    ->all());

it('lets branches merge but not loop', function () {
    $end = ['id' => 'e', 'type' => 'end', 'params' => []];
    $note = fn (string $id, string $next) => ['id' => $id, 'type' => 'action', 'params' => ['kind' => 'note', 'text' => $id], 'next' => $next];
    $graph = fn (array $nodes) => ['schema_version' => 1, 'nodes' => [
        ['id' => 't', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'b'],
        ['id' => 'b', 'type' => 'branch', 'params' => ['match' => 'all', 'rules' => []], 'then' => 'x', 'else' => 'y'],
        ...$nodes,
    ]];

    expect(app(WorkflowGraphCheck::class)->errors($graph([$note('x', 'j'), $note('y', 'j'), $note('j', 'e'), $end])))->toBe([])
        ->and(array_column(app(WorkflowGraphCheck::class)->errors($graph([$note('x', 'y'), $note('y', 'x'), $end])), 'code'))->toContain('cycle');
});

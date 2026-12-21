<?php

use App\Automation\Actions\SeedWorkflowTemplates;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowVersion;
use App\Models\WorkflowEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function bookingTrigger(WorkflowVersion $version): array
{
    return collect($version->graph['nodes'])->firstWhere('type', 'trigger')['params'];
}

function runBookingMove(): void
{
    (require database_path('migrations/2026_12_21_160000_move_booking_workflow_to_case_booked.php'))->up();
}

/** The standard as studios received it before the trigger moved. */
function bookingBeforeMove(array $trigger = ['kind' => 'event', 'event' => 'quote_accepted', 'filters' => []]): WorkflowDefinition
{
    app(SeedWorkflowTemplates::class)();
    $definition = WorkflowDefinition::where('key', 'buchung')->sole();
    $version = $definition->versions()->sole();

    $graph = $version->graph;
    $graph['nodes'][0]['params'] = $trigger;

    DB::statement('ALTER TABLE workflow_versions DISABLE TRIGGER workflow_versions_freeze_published');
    $version->update(['graph' => $graph, 'source_template_version' => 3]);
    DB::statement('ALTER TABLE workflow_versions ENABLE TRIGGER workflow_versions_freeze_published');
    $definition->update(['mode' => WorkflowMode::Automatic, 'source_template_version' => 3]);

    return $definition->fresh();
}

it('publishes the standard trigger as a new version and archives the old one untouched', function () {
    $definition = bookingBeforeMove();
    $old = $definition->versions()->sole();
    $oldGraph = DB::table('workflow_versions')->where('id', $old->id)->value('graph');

    runBookingMove();
    runBookingMove();

    $versions = $definition->versions()->orderBy('version')->get();
    expect($versions)->toHaveCount(2)
        ->and($versions[0]->status)->toBe(WorkflowVersionStatus::Archived)
        ->and(DB::table('workflow_versions')->where('id', $old->id)->value('graph'))->toBe($oldGraph)
        ->and($versions[1]->status)->toBe(WorkflowVersionStatus::Published)
        ->and($versions[1]->published_at)->not->toBeNull()
        ->and($versions[1]->source_template_version)->toBe(4)
        ->and(bookingTrigger($versions[1]))->toBe(['kind' => 'event', 'event' => 'case_booked', 'filters' => []])
        ->and(DB::table('workflow_versions')->where('id', $versions[1]->id)->value('graph'))->toContain('"params": {}')
        ->and($definition->fresh()->mode)->toBe(WorkflowMode::Automatic)
        ->and($definition->fresh()->source_template_version)->toBe(4)
        ->and(WorkflowEvent::count())->toBe(0)
        ->and(WorkflowRun::count())->toBe(0);
});

it('moves an unchanged draft in place', function () {
    $definition = bookingBeforeMove();
    $draft = $definition->versions()->create([
        'version' => 2,
        'status' => WorkflowVersionStatus::Draft,
        'graph' => $definition->versions()->sole()->graph,
        'source_template_version' => 3,
    ]);

    runBookingMove();

    expect(bookingTrigger($draft->fresh())['event'])->toBe('case_booked')
        ->and($definition->versions()->count())->toBe(3)
        ->and($definition->versions()->where('status', WorkflowVersionStatus::Published)->sole()->version)->toBe(3)
        ->and($draft->fresh()->version)->toBe(4);
});

it('leaves a customised trigger alone', function (array $trigger) {
    $definition = bookingBeforeMove($trigger);

    runBookingMove();

    expect($definition->versions()->count())->toBe(1)
        ->and($definition->versions()->sole()->status)->toBe(WorkflowVersionStatus::Published)
        ->and(bookingTrigger($definition->versions()->sole()))->toEqual($trigger)
        ->and($definition->fresh()->source_template_version)->toBe(3);
})->with([
    'filtered' => [['kind' => 'event', 'event' => 'quote_accepted', 'filters' => [['condition' => 'project_type', 'values' => ['Paar']]]]],
    'other event' => [['kind' => 'event', 'event' => 'quote_sent', 'filters' => []]],
]);

<?php

use App\Automation\Actions\DeliverWorkflowEvent;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Jobs\DispatchWorkflowEvents;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Crm\Actions\AdvanceLeadStage;
use App\Crm\Actions\BookCase;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Enums\WorkflowEventType;
use App\Models\WorkflowEvent;
use App\Support\SilentWrite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());

/**
 * A published workflow whose trigger waits for the customer's reply.
 *
 * @param  list<array<string, mixed>>  $filters
 */
function eventWorkflow(string $event = 'inquiry_received', array $filters = [], WorkflowMode $mode = WorkflowMode::Draft): WorkflowDefinition
{
    $definition = WorkflowDefinition::create(['key' => fake()->unique()->slug(2), 'name' => 'Anfrage', 'mode' => $mode]);
    $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'published_at' => now(),
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => $event, 'filters' => $filters], 'next' => 'wait'],
            ['id' => 'wait', 'type' => 'wait', 'params' => ['kind' => 'event', 'event' => 'customer_replied', 'timeout' => ['amount' => 3, 'unit' => 'days']], 'on_event' => 'replied', 'on_timeout' => 'silent'],
            ['id' => 'replied', 'type' => 'end', 'params' => []],
            ['id' => 'silent', 'type' => 'end', 'params' => []],
        ]],
    ]);

    return $definition;
}

it('starts one run per event and definition, however often the event is delivered', function () {
    $definition = eventWorkflow();
    $case = ClientCase::factory()->create();

    WorkflowEvent::record(WorkflowEventType::InquiryReceived, $case->id);
    $event = WorkflowEvent::query()->sole();

    expect($event->dispatched_at)->not->toBeNull()
        ->and($definition->runs()->sole())
        ->status->toBe(WorkflowRunStatus::Waiting)
        ->current_node_id->toBe('wait')
        ->dedupe_key->toBe($event->public_id);

    $event->forceFill(['dispatched_at' => null])->save();
    DispatchWorkflowEvents::dispatchSync();

    expect($definition->runs()->count())->toBe(1);

    WorkflowEvent::record(WorkflowEventType::InquiryReceived, $case->id);

    expect($definition->runs()->count())->toBe(2);
});

it('records nothing for a change that rolls back, or for a backfill', function () {
    eventWorkflow();
    $case = ClientCase::factory()->create();

    rescue(fn () => DB::transaction(function () use ($case) {
        WorkflowEvent::record(WorkflowEventType::InquiryReceived, $case->id);

        throw new RuntimeException('rollback');
    }), report: false);

    SilentWrite::mark();
    WorkflowEvent::record(WorkflowEventType::InquiryReceived, $case->id);

    expect(WorkflowEvent::query()->count())->toBe(0)
        ->and(WorkflowRun::query()->count())->toBe(0);
});

it('starts only workflows whose trigger and filters match and that are not off', function () {
    $case = ClientCase::factory()->create();
    $matching = eventWorkflow(filters: [['condition' => 'project_type', 'values' => [$case->type->key]]]);
    $otherType = eventWorkflow(filters: [['condition' => 'project_type', 'values' => ['nope']]]);
    $off = eventWorkflow(mode: WorkflowMode::Off);
    $otherEvent = eventWorkflow('quote_sent');

    WorkflowEvent::record(WorkflowEventType::InquiryReceived, $case->id);

    expect($matching->runs()->count())->toBe(1)
        ->and($otherType->runs()->count())->toBe(0)
        ->and($off->runs()->count())->toBe(0)
        ->and($otherEvent->runs()->count())->toBe(0);
});

it('wakes a waiting run with an event from after the wait began, not before', function () {
    $definition = eventWorkflow();
    $case = ClientCase::factory()->create();
    WorkflowEvent::record(WorkflowEventType::InquiryReceived, $case->id);
    $run = $definition->runs()->sole();

    $earlier = WorkflowEvent::create(['case_id' => $case->id, 'type' => WorkflowEventType::MessageReceived, 'payload' => [], 'occurred_at' => now()->subMinute()]);
    app(DeliverWorkflowEvent::class)($earlier);

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Waiting);

    $this->travel(1)->minutes();
    WorkflowEvent::record(WorkflowEventType::MessageReceived, $case->id);

    expect($run->refresh())
        ->status->toBe(WorkflowRunStatus::Done)
        ->current_node_id->toBe('replied');
});

it('stops every open run with its reason when the case closes, and drops them with a deleted case', function () {
    $definition = eventWorkflow();
    $lead = Lead::factory()->create();
    WorkflowEvent::record(WorkflowEventType::InquiryReceived, $lead->case_id);

    app(AdvanceLeadStage::class)->markLost($lead, 'Budget');

    $run = $definition->runs()->sole();
    expect($run->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($run->logs()->sole()->reason_code)->toBe(WorkflowReason::CaseClosed->value);

    $other = ClientCase::factory()->create();
    WorkflowEvent::record(WorkflowEventType::InquiryReceived, $other->id);
    $other->delete();

    expect($definition->runs()->whereIn('status', [WorkflowRunStatus::Running, WorkflowRunStatus::Waiting])->count())->toBe(0);
});

it('stops the lead-phase runs of a booked case and starts the booking workflow', function () {
    $lead = eventWorkflow();
    $offer = eventWorkflow('quote_sent');
    $other = eventWorkflow('payment_received');
    $booking = eventWorkflow('case_booked');
    $case = ClientCase::factory()->create();
    WorkflowEvent::record(WorkflowEventType::InquiryReceived, $case->id);
    WorkflowEvent::record(WorkflowEventType::QuoteSent, $case->id);
    WorkflowEvent::record(WorkflowEventType::PaymentReceived, $case->id);

    app(BookCase::class)($case);

    expect($lead->runs()->sole())->status->toBe(WorkflowRunStatus::Stopped)
        ->and($lead->runs()->sole()->logs()->sole()->reason_code)->toBe(WorkflowReason::CaseBooked->value)
        ->and($offer->runs()->sole())->status->toBe(WorkflowRunStatus::Stopped)
        ->and($other->runs()->sole())->status->toBe(WorkflowRunStatus::Waiting)
        ->and($booking->runs()->sole())->status->toBe(WorkflowRunStatus::Waiting);
});

it('records a moved shoot date for the runs anchored on it', function () {
    $shoot = Shoot::factory()->create(['date' => '2027-06-12']);

    $shoot->update(['date' => '2027-07-03']);

    expect(WorkflowEvent::query()->where('type', WorkflowEventType::ShootRescheduled)->sole())
        ->type->toBe(WorkflowEventType::ShootRescheduled)
        ->case_id->toBe($shoot->case_id)
        ->payload->toMatchArray(['from' => '2027-06-12', 'to' => '2027-07-03']);
});

it('keeps an event whose delivery failed for the next pass', function () {
    $case = ClientCase::factory()->create();
    $this->mock(DeliverWorkflowEvent::class)->shouldReceive('__invoke')->andThrow(new RuntimeException('down'));

    WorkflowEvent::record(WorkflowEventType::InquiryReceived, $case->id);

    expect(WorkflowEvent::query()->sole())
        ->dispatched_at->toBeNull()
        ->attempts->toBe(1);
});

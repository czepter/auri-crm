<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Actions\SimulateWorkflow;
use App\Automation\Actions\WakeWorkflowRun;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Support\WorkflowAction;
use App\Automation\Support\WorkflowActions;
use App\Automation\Support\WorkflowConditions;
use App\Automation\Support\WorkflowStep;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Shoot;
use App\Enums\WorkflowEventType;
use App\Models\User;
use App\Models\WorkflowEvent;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

class ReplyStopAction implements WorkflowAction
{
    /** @var list<string> */
    public static array $ran = [];

    public function missingFacts(array $params, ClientCase $case): array
    {
        return [];
    }

    public function run(array $params, WorkflowStep $step): WorkflowStepResult
    {
        self::$ran[] = $step->nodeId;

        return WorkflowStepResult::Draft;
    }
}

beforeEach(function () {
    ReplyStopAction::$ran = [];
    app(WorkflowActions::class)->register('message', ReplyStopAction::class);
    Notification::fake();
});

function replyMail(bool $stopOnReply, string $next): array
{
    return ['type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Hallo', 'body' => 'Hallo', 'stop_on_reply' => $stopOnReply], 'next' => $next];
}

function replyWait(string $next): array
{
    return ['type' => 'wait', 'params' => ['kind' => 'duration', 'amount' => 1, 'unit' => 'days'], 'next' => $next];
}

/** @param  array<string, array<string, mixed>>  $nodes keyed by id, starting at `a`; a trigger `start` and an `end` are added */
function replyGraph(array $nodes): array
{
    return ['schema_version' => 1, 'nodes' => [
        ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'a'],
        ...collect($nodes)->map(fn ($node, $id) => ['id' => $id, ...$node])->values(),
        ['id' => 'end', 'type' => 'end', 'params' => []],
    ]];
}

function replyCase(): ClientCase
{
    $case = ClientCase::factory()->create();
    $case->attachContact(Contact::factory()->create(), CaseContactRole::Primary);

    return $case;
}

/** @param  array<string, array<string, mixed>>  $nodes */
function replyRun(array $nodes, ?ClientCase $case = null): WorkflowRun
{
    $definition = WorkflowDefinition::create(['key' => fake()->unique()->slug(2), 'name' => 'Anfrage', 'mode' => WorkflowMode::Draft]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'graph' => replyGraph($nodes),
        'published_at' => now(),
    ]);

    $run = WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => ($case ?? replyCase())->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => 'start',
        'dedupe_key' => 'inquiry_received:1',
    ]);

    return app(AdvanceWorkflowRun::class)($run);
}

it('ends a run of follow-ups at once when the customer replies', function () {
    $run = replyRun(['a' => replyWait('b'), 'b' => replyMail(true, 'c'), 'c' => replyWait('d'), 'd' => replyMail(true, 'end')]);
    expect($run->status)->toBe(WorkflowRunStatus::Waiting);

    $this->travel(1)->hours();
    WorkflowEvent::record(WorkflowEventType::MessageReceived, $run->case_id);

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($run->logs()->sole())
        ->result->toBe(WorkflowStepResult::Stopped)
        ->reason_text->toBe('Kunde hat geantwortet')
        ->and(ReplyStopAction::$ran)->toBe([]);
});

it('stops only the follow-ups of a run that also carries an information mail', function () {
    $run = replyRun(['a' => replyWait('b'), 'b' => replyMail(true, 'c'), 'c' => replyMail(false, 'end')]);

    $this->travel(1)->hours();
    WorkflowEvent::record(WorkflowEventType::MessageReceived, $run->case_id);
    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Waiting);

    $this->travel(1)->days();
    app(WakeWorkflowRun::class)($run);

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and(ReplyStopAction::$ran)->toBe(['c'])
        ->and($run->logs()->where('node_id', 'b')->sole())
        ->result->toBe(WorkflowStepResult::Stopped)
        ->reason_code->toBe(WorkflowReason::CustomerReplied->value);
});

it('wakes a run waiting for the reply instead of stopping it', function () {
    $run = replyRun([
        'a' => ['type' => 'wait', 'params' => ['kind' => 'event', 'event' => 'customer_replied', 'timeout' => ['amount' => 4, 'unit' => 'days']], 'on_event' => 'b', 'on_timeout' => 'c'],
        'b' => replyMail(false, 'end'),
        'c' => replyMail(true, 'end2'),
        'end2' => ['type' => 'end', 'params' => []],
    ]);

    $this->travel(1)->hours();
    WorkflowEvent::record(WorkflowEventType::MessageReceived, $run->case_id);

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and(ReplyStopAction::$ran)->toBe(['b']);
});

it('ignores a reply from before the run started', function () {
    $case = replyCase();
    WorkflowEvent::record(WorkflowEventType::MessageReceived, $case->id);
    $this->travel(1)->minutes();

    $run = replyRun(['a' => replyMail(true, 'end')], $case);

    expect($run->status)->toBe(WorkflowRunStatus::Done)
        ->and(ReplyStopAction::$ran)->toBe(['a']);
});

it('stops follow-ups on a note that settled the matter', function () {
    $this->actingAs(User::factory()->withMfa()->create(), 'staff');
    $run = replyRun(['a' => replyWait('b'), 'b' => replyMail(true, 'end')]);
    $case = $run->case;

    $this->travel(1)->hours();
    $this->post("/auftraege/{$case->public_id}/notizen", ['body' => 'Telefoniert, kein Bedarf.'])->assertRedirect();
    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Waiting);

    $this->post("/auftraege/{$case->public_id}/notizen", ['body' => 'Angerufen, alles geklärt.', 'settled' => true])->assertRedirect();

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($run->logs()->sole()->reason_text)->toBe('Sache geklärt');
});

it('plays the reply stop through in a dry run', function () {
    $graph = replyGraph(['a' => replyWait('b'), 'b' => replyMail(true, 'end')]);

    $simulation = app(SimulateWorkflow::class)($graph, replyCase(), [['at' => now()->addHours(2), 'event' => 'customer_replied']]);

    expect($simulation->status)->toBe(WorkflowRunStatus::Stopped)
        ->and(collect($simulation->steps)->pluck('nodeId')->all())->not->toContain('b');
});

it('answers each condition from the case when asked, or not at all', function (Closure $arrange, string $condition, ?bool $expected) {
    $case = replyCase();
    $since = now()->subDay();
    $arrange($case);

    expect(app(WorkflowConditions::class)->holds('all', [['condition' => $condition, 'is' => true]], $case, $since))->toBe($expected);
})->with([
    'no reply' => [fn () => null, 'customer_replied', false],
    'reply' => [fn (ClientCase $case) => WorkflowEvent::record(WorkflowEventType::MessageReceived, $case->id), 'customer_replied', true],
    'settled' => [fn (ClientCase $case) => WorkflowEvent::record(WorkflowEventType::CaseSettled, $case->id), 'customer_replied', true],
    'quote sent' => [fn (ClientCase $case) => Quote::factory()->for($case, 'case')->create(['status' => QuoteStatus::Sent]), 'quote_accepted', false],
    'quote accepted' => [fn (ClientCase $case) => Quote::factory()->for($case, 'case')->create(['status' => QuoteStatus::Accepted]), 'quote_accepted', true],
    'no shoot' => [fn () => null, 'appointment_exists', false],
    'shoot booked' => [fn (ClientCase $case) => Shoot::factory()->primary()->for($case, 'case')->create(), 'appointment_exists', true],
    'shoot cancelled' => [fn (ClientCase $case) => Shoot::factory()->primary()->cancelled('Krank')->for($case, 'case')->create(), 'appointment_exists', false],
    'shoot without date' => [fn (ClientCase $case) => Shoot::factory()->primary()->on(null)->for($case, 'case')->create(), 'appointment_exists', null],
    'shoot ahead' => [fn (ClientCase $case) => Shoot::factory()->primary()->for($case, 'case')->create(), 'appointment_past', false],
    'shoot behind' => [fn (ClientCase $case) => Shoot::factory()->primary()->on(now()->subDays(3)->toDateString())->for($case, 'case')->create(), 'appointment_past', true],
    'no gallery' => [fn () => null, 'gallery_published', false],
    'no payment plan' => [fn () => null, 'payment_open', false],
    'care mail without stored consent in an opt-in studio' => [fn () => null, 'care_mail_allowed', false],
]);

it('stops instead of guessing when a branch condition lacks its data', function () {
    $case = replyCase();
    Shoot::factory()->primary()->on(null)->for($case, 'case')->create();

    $run = replyRun(['a' => ['type' => 'branch', 'params' => ['match' => 'all', 'rules' => [['condition' => 'appointment_exists', 'is' => true]]], 'then' => 'b', 'else' => 'end'], 'b' => replyMail(false, 'end2'), 'end2' => ['type' => 'end', 'params' => []]], $case);

    expect($run->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($run->logs()->sole()->reason_code)->toBe(WorkflowReason::ConditionUnknown->value)
        ->and(ReplyStopAction::$ran)->toBe([]);
});

it('checks a condition when the step is due, not when the run starts', function () {
    $run = replyRun([
        'a' => replyWait('b'),
        'b' => ['type' => 'branch', 'params' => ['match' => 'all', 'rules' => [['condition' => 'quote_accepted', 'is' => false]]], 'then' => 'c', 'else' => 'end'],
        'c' => replyMail(false, 'end2'),
        'end2' => ['type' => 'end', 'params' => []],
    ]);

    Quote::factory()->for($run->case, 'case')->create(['status' => QuoteStatus::Accepted]);
    $this->travel(1)->days();
    app(WakeWorkflowRun::class)($run);

    expect($run->refresh())
        ->status->toBe(WorkflowRunStatus::Done)
        ->current_node_id->toBe('end')
        ->and(ReplyStopAction::$ran)->toBe([]);
});

it('sends the follow-up a wait for the reply leads to once the reply came', function () {
    $run = replyRun([
        'a' => ['type' => 'wait', 'params' => ['kind' => 'event', 'event' => 'customer_replied', 'timeout' => ['amount' => 4, 'unit' => 'days']], 'on_event' => 'b', 'on_timeout' => 'end'],
        'b' => replyMail(true, 'end2'),
        'end2' => ['type' => 'end', 'params' => []],
    ]);

    $this->travel(1)->hours();
    WorkflowEvent::record(WorkflowEventType::MessageReceived, $run->case_id);

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and(ReplyStopAction::$ran)->toBe(['b']);
});

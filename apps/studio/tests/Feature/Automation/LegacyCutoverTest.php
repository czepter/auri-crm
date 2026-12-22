<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Actions\CutOverToWorkflows;
use App\Automation\Actions\MigrateAutomationRules;
use App\Automation\Actions\TickWorkflowRuns;
use App\Automation\Enums\AutomationAnchor;
use App\Automation\Enums\AutomationOffsetDirection;
use App\Automation\Enums\AutomationRecipient;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\AutomationRule;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Automation\Support\WorkflowGraphCheck;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadStage;
use App\Crm\Enums\ShootStatus;
use App\Crm\Events\LeadCaptured;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Enums\StaffRole;
use App\Enums\WorkflowEventType;
use App\Models\StudioSettings;
use App\Models\WorkflowEvent;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Mail::fake();
    StudioSettings::current()->forceFill(['timezone' => 'Europe/Berlin'])->save();
    StudioSettings::forgetCurrent();
    $this->travelTo(CarbonImmutable::parse('2027-03-01 08:00', 'UTC'));
    staffMember();
    seedLiveAutomationRules();
    AutomationRule::query()->where('key', 'crew-briefing-day-before')->update(['is_active' => false]);
});

function cutoverCase(array $attributes = []): ClientCase
{
    $case = ClientCase::factory()->booked()->create([...$attributes, 'portal_visible' => true]);
    $case->attachContact(Contact::factory()->create(['email' => fake()->unique()->safeEmail()]), CaseContactRole::Primary);

    return $case;
}

function cutoverShoot(ClientCase $case, string $date): Shoot
{
    return Shoot::factory()->for($case, 'case')->primary()->on($date)->create();
}

function cutoverSentQuote(ClientCase $case, ?CarbonInterface $sent = null, ?string $validUntil = null): Quote
{
    return Quote::factory()->for($case, 'case')->create([
        'status' => QuoteStatus::Sent,
        'sent_at' => $sent ?? now(),
        'valid_until' => $validUntil,
    ]);
}

/** The key the legacy sweep claimed an instance under. */
function legacyKey(AutomationRule $rule, Model $anchor, string $date): string
{
    return hash('sha256', implode('|', [$rule->id, $anchor->getMorphClass(), $anchor->id, $date]));
}

/** Migrates the rules and puts the three standard workflows the tests watch into draft mode. */
function cutoverMigrate(): void
{
    app(MigrateAutomationRules::class)(true);
    WorkflowDefinition::whereIn('key', ['vorbereitung', 'anfrage', 'angebot'])->update(['mode' => WorkflowMode::Draft]);
}

function cutoverRun(string $definition): WorkflowRun
{
    return WorkflowRun::where('workflow_definition_id', WorkflowDefinition::where('key', $definition)->value('id'))->sole();
}

function cutoverDay(string $date): void
{
    foreach (['00:30', '09:30', '18:00'] as $time) {
        test()->travelTo(CarbonImmutable::parse("{$date} {$time}", 'Europe/Berlin'));

        app(TickWorkflowRuns::class)();
    }
}

function cutoverDrafts(string $definition, string $node): int
{
    return WorkflowDraft::where('node_id', $node)
        ->whereHas('run', fn ($runs) => $runs->where('workflow_definition_id', WorkflowDefinition::where('key', $definition)->value('id')))
        ->count();
}

it('sends each message once after the cutover', function () {
    $booked = cutoverCase();
    cutoverShoot($booked, '2027-03-11');
    cutoverSentQuote($booked, now(), '2027-03-11');
    $inquiry = ClientCase::factory()->create();
    $inquiry->attachContact(Contact::factory()->create(['email' => 'anfrage@example.test']), CaseContactRole::Primary);
    Lead::factory()->for($inquiry, 'case')->atStage(LeadStage::New)->create(['captured_at' => now()->subDay()]);
    cutoverMigrate();

    app(CutOverToWorkflows::class)();

    $new = ClientCase::factory()->create();
    $new->attachContact(Contact::factory()->create(['email' => 'neu@example.test']), CaseContactRole::Primary);
    cutoverShoot($new, '2027-09-18');
    event(new LeadCaptured(Lead::factory()->for($new, 'case')->create()));
    WorkflowEvent::record(WorkflowEventType::InquiryReceived, $new->id);

    $start = now()->toImmutable();

    foreach (range(1, 12) as $day) {
        cutoverDay($start->addDays($day)->toDateString());
    }

    expect(cutoverDrafts('vorbereitung', 'woche'))->toBe(1)
        ->and(cutoverDrafts('angebot', 'erinnerung'))->toBe(0)
        ->and(cutoverRun('angebot')->status)->toBe(WorkflowRunStatus::Stopped)
        ->and(cutoverDrafts('anfrage', 'eingang'))->toBe(1)
        ->and(WorkflowDraft::where('case_id', $booked->id)->where('node_id', 'woche')->count())->toBe(1);
});

it('takes over an own rule at the day the sweep would have fired and creates nothing twice', function () {
    $case = cutoverCase();
    $quote = cutoverSentQuote($case, now()->subDays(2));
    cutoverMigrate();

    $report = collect(app(CutOverToWorkflows::class)())->firstWhere('rule', 'Angebot ohne Antwort');
    $run = WorkflowRun::where('dedupe_key', 'like', 'legacy:%')->whereHas('definition', fn ($definition) => $definition->where('name', 'Angebot ohne Antwort'))->sole();
    $key = legacyKey(AutomationRule::where('key', 'quote-no-reply')->sole(), $case, $quote->sent_at->toDateString());

    expect($report)->toMatchArray(['instances' => 1, 'taken_over' => 1])
        ->and($run->dedupe_key)->toBe("legacy:{$key}")
        ->and($run->status)->toBe(WorkflowRunStatus::Waiting)
        ->and($run->current_node_id)->toBe('warten')
        ->and($run->wake_at->setTimezone('Europe/Berlin')->toDateTimeString())->toBe('2027-03-06 09:00:00')
        ->and($run->definition->mode)->toBe(WorkflowMode::Draft);

    $runs = WorkflowRun::count();
    $again = collect(app(CutOverToWorkflows::class)())->firstWhere('rule', 'Angebot ohne Antwort');

    expect(WorkflowRun::count())->toBe($runs)
        ->and($again)->toMatchArray(['taken_over' => 0, 'covered' => 1]);
});

it('places a standard step at the nearest wait before it', function () {
    $case = cutoverCase();
    Shoot::factory()->for($case, 'case')->primary()->atStatus(ShootStatus::Delivered, 5)->on('2027-02-20')->create();
    cutoverMigrate();

    app(CutOverToWorkflows::class)();
    $run = cutoverRun('lieferung');

    expect($run->current_node_id)->toBe('bis_tag_7')
        ->and($run->wake_at->setTimezone('Europe/Berlin')->toDateTimeString())->toBe('2027-03-10 09:00:00');
});

it('records an instance whose day has passed as not sent', function () {
    $case = cutoverCase(['name' => 'Hochzeit Berg']);
    $shoot = cutoverShoot($case, '2027-03-07');
    $rule = AutomationRule::create([
        'name' => 'Eigene Erinnerung',
        'trigger_type' => 'date_offset',
        'anchor' => AutomationAnchor::PerShoot,
        'offset_days' => 7,
        'direction' => AutomationOffsetDirection::Before,
        'recipient_type' => AutomationRecipient::Client,
        'notification_subject' => 'Betreff',
        'notification_body' => "Hallo {{ contact.name }},\n\nam {{ shoot.date }}.",
        'is_active' => true,
    ]);
    cutoverMigrate();

    app(CutOverToWorkflows::class)();

    $overdue = AutomationRun::where('automation_rule_id', $rule->id)->sole();

    expect($overdue->status)->toBe(AutomationRunStatus::Skipped)
        ->and($overdue->error)->toBe('cutover_overdue')
        ->and($overdue->idempotency_key)->toBe(legacyKey($rule, $shoot, '2027-03-07'))
        ->and(WorkflowRun::whereHas('definition', fn ($definition) => $definition->where('name', 'Eigene Erinnerung'))->count())->toBe(0)
        ->and(WorkflowDraft::where('case_id', $case->id)->count())->toBe(0);
});

it('leaves a draft waiting in the Posteingang and starts no run for its instance', function () {
    $case = cutoverCase();
    $shoot = cutoverShoot($case, '2027-03-06');
    $rule = AutomationRule::where('key', 'shoot-reminder-7-days-before')->sole();
    $draft = AutomationRun::query()->forceCreate([
        'automation_rule_id' => $rule->id,
        'anchorable_type' => $shoot->getMorphClass(),
        'anchorable_id' => $shoot->id,
        'idempotency_key' => legacyKey($rule, $shoot, '2027-03-06'),
        'fired_at' => now()->subDays(2),
        'status' => AutomationRunStatus::AwaitingApproval,
    ]);
    cutoverMigrate();

    $report = collect(app(CutOverToWorkflows::class)())->firstWhere('rule', 'Shooting-Erinnerung');

    expect($report['drafts'])->toBe(1)
        ->and($report['covered'])->toBe(1)
        ->and($draft->refresh()->status)->toBe(AutomationRunStatus::AwaitingApproval)
        ->and(WorkflowRun::where('dedupe_key', 'legacy:'.$draft->idempotency_key)->count())->toBe(0);

    foreach (['2027-03-03', '2027-03-04', '2027-03-05'] as $day) {
        cutoverDay($day);
    }

    expect(cutoverDrafts('vorbereitung', 'woche'))->toBe(0);
});

it('keeps every workflow mode and gives an own workflow the mode its rule showed', function () {
    app(MigrateAutomationRules::class)(true);
    WorkflowDefinition::where('key', 'vorbereitung')->update(['mode' => WorkflowMode::Off]);
    WorkflowDefinition::where('key', 'anfrage')->update(['mode' => WorkflowMode::Automatic]);
    $own = fn (string $key) => WorkflowDefinition::where('key', 'regel-'.AutomationRule::where('key', $key)->value('public_id'));
    $standard = WorkflowDefinition::where('key', 'not like', 'regel-%')->pluck('mode', 'key');

    app(CutOverToWorkflows::class)();

    expect(WorkflowDefinition::where('key', 'not like', 'regel-%')->pluck('mode', 'key'))->toEqual($standard)
        ->and($own('quote-no-reply')->value('mode'))->toBe(WorkflowMode::Draft)
        ->and($own('archive-reminder')->value('mode'))->toBe(WorkflowMode::Automatic)
        ->and($own('crew-briefing-day-before')->value('mode'))->toBe(WorkflowMode::Off);
});

it('refuses a cutover while a rule is unmigrated or changed since', function () {
    app(MigrateAutomationRules::class)(true);
    AutomationRule::where('key', 'quote-no-reply')->update(['offset_days' => 9]);

    expect(fn () => app(CutOverToWorkflows::class)())->toThrow(RuntimeException::class, 'Angebot ohne Antwort: changed_since_migration')
        ->and(StudioSettings::current()->scheduling_engine)->toBe('legacy')
        ->and(WorkflowDefinition::whereIn('key', ['vorbereitung'])->value('mode'))->toBe(WorkflowMode::Off);
});

it('creates a switched-off workflow of its own and opens its editor', function () {
    $owner = staffMember(StaffRole::Admin);

    $response = $this->actingAs($owner, 'staff')->post('/workflows', ['name' => 'Nachfassen Hochzeit']);
    $definition = WorkflowDefinition::where('key', 'like', 'eigener-%')->sole();

    $response->assertRedirect("/workflows/{$definition->public_id}");
    expect($definition->name)->toBe('Nachfassen Hochzeit')
        ->and($definition->mode)->toBe(WorkflowMode::Off)
        ->and($definition->versions()->where('status', WorkflowVersionStatus::Draft)->sole()->graph['nodes'][0]['params']['event'])->toBe('inquiry_received')
        ->and(app(WorkflowGraphCheck::class)->errors($definition->versions()->sole()->graph))->toBe([]);

    $this->actingAs($owner, 'staff')->post('/workflows', ['name' => ' '])->assertSessionHasErrors('name');
    $this->actingAs($owner, 'staff')->post('/workflows')->assertSessionHasErrors('name');
    expect(WorkflowDefinition::where('key', 'like', 'eigener-%')->count())->toBe(1);

    $this->actingAs(staffMember(StaffRole::Manager), 'staff')->post('/workflows', ['name' => 'Fremd'])->assertNotFound();
});

function cutoverStepRun(WorkflowMode $mode): WorkflowRun
{
    $definition = WorkflowDefinition::create(['key' => 'intern', 'name' => 'Intern', 'mode' => $mode]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'published_at' => now(),
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'case_booked', 'filters' => []], 'next' => 'aufgabe'],
            ['id' => 'aufgabe', 'type' => 'action', 'params' => ['kind' => 'task', 'title' => 'Anrufen', 'due_in_days' => 0], 'next' => 'mail'],
            ['id' => 'mail', 'type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Hallo', 'body' => 'Hallo', 'stop_on_reply' => false], 'next' => 'ende'],
            ['id' => 'ende', 'type' => 'end', 'params' => []],
        ]],
    ]);

    return WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => cutoverCase()->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => 'aufgabe',
        'dedupe_key' => 'test',
    ]);
}

it('runs an internal step while the studio is paused and holds back the message', function (WorkflowMode $mode, bool $studioPaused, ?WorkflowReason $held) {
    StudioSettings::current()->forceFill(['workflows_paused' => $studioPaused])->save();
    StudioSettings::forgetCurrent();
    $run = cutoverStepRun($mode);

    app(AdvanceWorkflowRun::class)($run);

    expect(Task::where('case_id', $run->case_id)->count())->toBe($mode === WorkflowMode::Off ? 0 : 1)
        ->and($run->logs()->where('node_id', 'mail')->first()?->reason_code)->toBe($held?->value);
})->with([
    'all workflows paused' => [WorkflowMode::Draft, true, WorkflowReason::StudioPaused],
    'draft' => [WorkflowMode::Draft, false, null],
    'off' => [WorkflowMode::Off, false, null],
]);

it('starts a step behind a wait for an event at the timer before it', function () {
    $case = cutoverCase();
    cutoverShoot($case, '2027-05-10');
    cutoverMigrate();

    app(CutOverToWorkflows::class)();
    $run = cutoverRun('fragebogen');

    expect($run->current_node_id)->toBe('freigabe')
        ->and($run->wake_at->setTimezone('Europe/Berlin')->toDateString())->toBe('2027-03-29');
});

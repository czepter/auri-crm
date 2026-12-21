<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Actions\CutOverToWorkflows;
use App\Automation\Actions\FireAutomationRule;
use App\Automation\Actions\MigrateAutomationRules;
use App\Automation\Actions\RollBackCutover;
use App\Automation\Actions\SweepDateOffsetAutomationRules;
use App\Automation\Actions\TickWorkflowRuns;
use App\Automation\Enums\AutomationAnchor;
use App\Automation\Enums\AutomationOffsetDirection;
use App\Automation\Enums\AutomationRecipient;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\AutomationRule;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Automation\Support\CutoverRefused;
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
use App\Enums\SchedulingEngine;
use App\Enums\StaffRole;
use App\Enums\WorkflowEventType;
use App\Models\StudioSettings;
use App\Models\WorkflowEvent;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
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

        if ($time === '00:30') {
            app(SweepDateOffsetAutomationRules::class)();
        }

        app(TickWorkflowRuns::class)();
    }
}

function cutoverDrafts(string $definition, string $node): int
{
    return WorkflowDraft::where('node_id', $node)
        ->whereHas('run', fn ($runs) => $runs->where('workflow_definition_id', WorkflowDefinition::where('key', $definition)->value('id')))
        ->count();
}

it('never produces the same message in both systems across the cutover', function () {
    $booked = cutoverCase();
    cutoverShoot($booked, '2027-03-11');
    cutoverSentQuote($booked, now(), '2027-03-11');
    $inquiry = ClientCase::factory()->create();
    $inquiry->attachContact(Contact::factory()->create(['email' => 'anfrage@example.test']), CaseContactRole::Primary);
    Lead::factory()->for($inquiry, 'case')->atStage(LeadStage::New)->create(['captured_at' => now()->subDay()]);
    cutoverMigrate();

    app(CutOverToWorkflows::class)();
    $legacy = AutomationRun::count();

    $new = ClientCase::factory()->create();
    $new->attachContact(Contact::factory()->create(['email' => 'neu@example.test']), CaseContactRole::Primary);
    cutoverShoot($new, '2027-09-18');
    event(new LeadCaptured(Lead::factory()->for($new, 'case')->create()));
    WorkflowEvent::record(WorkflowEventType::InquiryReceived, $new->id);

    $start = now()->toImmutable();

    foreach (range(1, 12) as $day) {
        cutoverDay($start->addDays($day)->toDateString());
    }

    expect(AutomationRun::count())->toBe($legacy)
        ->and(AutomationRun::where('status', AutomationRunStatus::AwaitingApproval)->count())->toBe(0)
        ->and(cutoverDrafts('vorbereitung', 'woche'))->toBe(1)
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
    $key = AutomationRun::idempotencyKey(AutomationRule::where('key', 'quote-no-reply')->sole(), $case, $quote->sent_at->toDateString());

    expect($report)->toMatchArray(['instances' => 1, 'taken_over' => 1])
        ->and($run->dedupe_key)->toBe("legacy:{$key}")
        ->and($run->status)->toBe(WorkflowRunStatus::Waiting)
        ->and($run->current_node_id)->toBe('warten')
        ->and($run->wake_at->setTimezone('Europe/Berlin')->toDateTimeString())->toBe('2027-03-06 09:00:00')
        ->and($run->definition->mode)->toBe(WorkflowMode::Draft);

    $runs = WorkflowRun::count();
    app(RollBackCutover::class)();
    $again = collect(app(CutOverToWorkflows::class)())->firstWhere('rule', 'Angebot ohne Antwort');

    expect(WorkflowRun::count())->toBe($runs)
        ->and($again)->toMatchArray(['taken_over' => 0, 'stopped_earlier' => 1])
        ->and($run->refresh()->status)->toBe(WorkflowRunStatus::Stopped);
});

it('places a standard step at the nearest wait before it and moves through the stages from the command', function () {
    $case = cutoverCase();
    Shoot::factory()->for($case, 'case')->primary()->atStatus(ShootStatus::Delivered, 5)->on('2027-02-20')->create();
    $this->artisan('automations:migrate-rules --shadow')->assertFailed();
    $this->artisan('automations:migrate-rules --apply')->assertSuccessful();
    $this->artisan('automations:migrate-rules --shadow')->assertSuccessful();

    expect(StudioSettings::current()->scheduling_engine)->toBe(SchedulingEngine::Shadow)
        ->and(WorkflowRun::count())->toBe(0);

    $this->artisan('automations:migrate-rules --cutover')->assertSuccessful();
    $run = cutoverRun('lieferung');

    expect(StudioSettings::current()->scheduling_engine)->toBe(SchedulingEngine::Engine)
        ->and($run->current_node_id)->toBe('bis_tag_7')
        ->and($run->wake_at->setTimezone('Europe/Berlin')->toDateTimeString())->toBe('2027-03-10 09:00:00');

    $this->artisan('automations:migrate-rules --cutover')->assertFailed();
    $this->artisan('automations:migrate-rules --rollback')->assertSuccessful();
    $this->artisan('automations:migrate-rules --rollback')->assertFailed();

    expect(StudioSettings::current()->scheduling_engine)->toBe(SchedulingEngine::Legacy)
        ->and(StudioSettings::current()->scheduling_cutover_at)->toBeNull();
});

it('records an instance whose day has passed as not sent and shows it on the settings page', function () {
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
        ->and($overdue->idempotency_key)->toBe(AutomationRun::idempotencyKey($rule, $shoot, '2027-03-07'))
        ->and(WorkflowRun::whereHas('definition', fn ($definition) => $definition->where('name', 'Eigene Erinnerung'))->count())->toBe(0)
        ->and(WorkflowDraft::where('case_id', $case->id)->count())->toBe(0);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get('/workflows')
        ->assertInertia(fn ($page) => $page
            ->missing('rules')
            ->where('notSent', fn ($items) => collect($items)->contains(fn ($item) => $item['case'] === ['id' => $case->public_id, 'name' => 'Hochzeit Berg'] && $item['rule'] === 'Eigene Erinnerung' && $item['date'] === '28.02.2027')));
});

it('leaves a draft waiting in the Posteingang and starts no run for its instance', function () {
    $case = cutoverCase();
    cutoverShoot($case, '2027-03-06');
    $this->travelTo(CarbonImmutable::parse('2027-02-27 10:00', 'UTC'));
    app(SweepDateOffsetAutomationRules::class)();
    $draft = AutomationRun::where('status', AutomationRunStatus::AwaitingApproval)->sole();
    $this->travelTo(CarbonImmutable::parse('2027-03-01 08:00', 'UTC'));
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

it('lets a legacy claim see the engine flag and write nothing', function () {
    $case = cutoverCase();
    $shoot = cutoverShoot($case, '2027-03-08');
    $rule = AutomationRule::where('key', 'shoot-reminder-7-days-before')->sole();

    StudioSettings::current()->forceFill(['scheduling_engine' => SchedulingEngine::Engine])->save();
    StudioSettings::forgetCurrent();

    expect(app(FireAutomationRule::class)($rule, $shoot, '2027-03-08'))->toBeNull()
        ->and(AutomationRun::count())->toBe(0);

    StudioSettings::current()->forceFill(['scheduling_engine' => SchedulingEngine::Shadow])->save();
    StudioSettings::forgetCurrent();

    expect(app(FireAutomationRule::class)($rule, $shoot, '2027-03-08'))->not->toBeNull();
});

it('locks the key of a run that already drafted when the cutover is rolled back', function () {
    $case = cutoverCase();
    $shoot = cutoverShoot($case, '2027-03-11');
    cutoverMigrate();
    app(CutOverToWorkflows::class)();

    cutoverDay('2027-03-04');
    $run = cutoverRun('vorbereitung');

    expect(cutoverDrafts('vorbereitung', 'woche'))->toBe(1);

    $counts = app(RollBackCutover::class)();
    $locked = AutomationRun::where('error', 'sent_by_workflow')->sole();

    expect($counts)->toBe(['stopped' => 1, 'locked' => 1])
        ->and($run->refresh()->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($run->logs()->where('reason_code', WorkflowReason::Rollback->value)->exists())->toBeTrue()
        ->and($locked->status)->toBe(AutomationRunStatus::Skipped)
        ->and($locked->idempotency_key)->toBe(substr($run->dedupe_key, 7))
        ->and(StudioSettings::current()->scheduling_engine)->toBe(SchedulingEngine::Legacy)
        ->and(app(SweepDateOffsetAutomationRules::class)(CarbonImmutable::parse('2027-03-04', 'Europe/Berlin')))->toBe(0)
        ->and(AutomationRun::where('anchorable_id', $shoot->id)->where('status', AutomationRunStatus::AwaitingApproval)->count())->toBe(0);
});

it('keeps every workflow mode and gives an own workflow the mode its rule showed', function () {
    app(MigrateAutomationRules::class)(true);
    WorkflowDefinition::where('key', 'vorbereitung')->update(['mode' => WorkflowMode::Paused]);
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

    expect(fn () => app(CutOverToWorkflows::class)())->toThrow(CutoverRefused::class, 'Angebot ohne Antwort: changed_since_migration')
        ->and(StudioSettings::current()->scheduling_engine)->toBe(SchedulingEngine::Legacy)
        ->and(WorkflowDefinition::whereIn('key', ['vorbereitung'])->value('mode'))->toBe(WorkflowMode::Off);
});

it('shows only workflows once the engine runs and answers the rule routes with 404', function () {
    $owner = staffMember(StaffRole::Admin);
    $rule = AutomationRule::where('key', 'quote-no-reply')->sole();

    $this->actingAs($owner, 'staff')->get('/workflows')->assertInertia(fn ($page) => $page->has('rules', 17));

    StudioSettings::current()->forceFill(['scheduling_engine' => SchedulingEngine::Engine])->save();
    StudioSettings::forgetCurrent();

    $this->actingAs($owner, 'staff')->get('/workflows')->assertInertia(fn ($page) => $page->component('Settings/Automations')->missing('rules'));
    $this->actingAs($owner, 'staff')->get("/workflows/regeln/{$rule->public_id}")->assertNotFound();
    $this->actingAs($owner, 'staff')->post('/workflows/regeln')->assertNotFound();
    $this->actingAs($owner, 'staff')->patch("/workflows/regeln/{$rule->public_id}", [])->assertNotFound();
    $this->actingAs($owner, 'staff')->delete("/workflows/regeln/{$rule->public_id}")->assertNotFound();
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

it('runs an internal step while the workflow or the studio is paused and holds back the message', function (WorkflowMode $mode, bool $studioPaused, ?WorkflowReason $held) {
    StudioSettings::current()->forceFill(['workflows_paused' => $studioPaused])->save();
    StudioSettings::forgetCurrent();
    $run = cutoverStepRun($mode);

    app(AdvanceWorkflowRun::class)($run);

    expect(Task::where('case_id', $run->case_id)->count())->toBe($mode === WorkflowMode::Off ? 0 : 1)
        ->and($run->logs()->where('node_id', 'mail')->first()?->reason_code)->toBe($held?->value);
})->with([
    'paused workflow' => [WorkflowMode::Paused, false, WorkflowReason::ModePaused],
    'all workflows paused' => [WorkflowMode::Draft, true, WorkflowReason::StudioPaused],
    'draft' => [WorkflowMode::Draft, false, null],
    'off' => [WorkflowMode::Off, false, WorkflowReason::ModeOff],
]);

it('skips a step the legacy system already produced for the instance', function () {
    $run = cutoverStepRun(WorkflowMode::Draft);
    $run->update(['dedupe_key' => 'legacy:abc', 'current_node_id' => 'mail']);
    AutomationRun::create(['idempotency_key' => 'abc', 'anchorable_type' => $run->case->getMorphClass(), 'anchorable_id' => $run->case_id, 'fired_at' => now(), 'status' => AutomationRunStatus::AwaitingApproval]);

    app(AdvanceWorkflowRun::class)($run);

    expect($run->logs()->where('node_id', 'mail')->sole())
        ->result->toBe(WorkflowStepResult::Skipped)
        ->reason_code->toBe(WorkflowReason::LegacySent->value);
});

it('starts a step behind a wait for an event at the timer before it', function () {
    $case = cutoverCase();
    cutoverShoot($case, '2027-05-10');
    cutoverMigrate();

    app(CutOverToWorkflows::class)();
    $run = cutoverRun('fragebogen');

    expect($run->current_node_id)->toBe('freigabe')
        ->and($run->wake_at->setTimezone('Europe/Berlin')->toDateString())->toBe('2027-03-29');
});

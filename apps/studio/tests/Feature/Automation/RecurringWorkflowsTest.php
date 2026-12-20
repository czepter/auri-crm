<?php

use App\Automation\Actions\SeedWorkflowTemplates;
use App\Automation\Actions\StartYearlyWorkflows;
use App\Automation\Actions\TickWorkflowRuns;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\ConsentPurpose;
use App\Crm\Enums\ConsentSource;
use App\Crm\Enums\ConsentStatus;
use App\Crm\Enums\RecurringDateKind;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Task;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Mail::fake();
    StudioSettings::current()->forceFill(['timezone' => 'Europe/Berlin'])->save();
    StudioSettings::forgetCurrent();
    app(SeedWorkflowTemplates::class)();
    $this->travelTo(CarbonImmutable::parse('2027-03-01 10:00', 'Europe/Berlin'));
});

function recurringCase(ConsentPurpose ...$granted): ClientCase
{
    $case = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'Lena Berg', 'email' => fake()->unique()->safeEmail()]);
    $case->attachContact($contact, CaseContactRole::Primary);

    foreach ($granted as $purpose) {
        $contact->consents()->create(['purpose' => $purpose, 'status' => ConsentStatus::Granted, 'source' => ConsentSource::Studio, 'recorded_at' => now()]);
    }

    return $case;
}

function recurringTick(string $berlin): void
{
    test()->travelTo(CarbonImmutable::parse($berlin, 'Europe/Berlin'));
    app(StartYearlyWorkflows::class)();
    app(TickWorkflowRuns::class)();
}

it('starts a run only for a stored date, once per occurrence, and offers only in the first year with opt-in', function () {
    WorkflowDefinition::where('key', 'hochzeitstag')->update(['mode' => WorkflowMode::Draft]);
    $case = recurringCase(ConsentPurpose::Care, ConsentPurpose::Sales);

    expect(app(StartYearlyWorkflows::class)())->toBe(0);

    $case->recurringDates()->create(['kind' => RecurringDateKind::Wedding, 'date' => '2026-06-14']);

    expect(app(StartYearlyWorkflows::class)())->toBe(1)
        ->and(app(StartYearlyWorkflows::class)())->toBe(0);

    $first = WorkflowRun::sole();
    expect($first)
        ->occurrence->toBe(1)
        ->occurs_on->toDateString()->toBe('2027-06-14')
        ->status->toBe(WorkflowRunStatus::Waiting)
        ->and($first->wake_at->equalTo(CarbonImmutable::parse('2027-06-07 09:00', 'Europe/Berlin')))->toBeTrue();

    recurringTick('2027-06-07 09:01');
    recurringTick('2027-06-15 06:00');

    $second = WorkflowRun::where('occurrence', 2)->sole();
    expect($second->occurs_on->toDateString())->toBe('2028-06-14');

    recurringTick('2028-06-07 09:01');

    expect(WorkflowDraft::orderBy('id')->pluck('node_id')->all())->toBe(['angebot', 'glueckwunsch'])
        ->and(WorkflowDraft::where('node_id', 'glueckwunsch')->sole()->body)->not->toContain('Paarshooting');
});

it('writes at most one care mail per contact and quarter across all yearly workflows', function () {
    WorkflowDefinition::where('key', 'hochzeitstag')->update(['mode' => WorkflowMode::Draft]);
    $birthday = WorkflowDefinition::create(['key' => 'geburtstag', 'name' => 'Geburtstag', 'mode' => WorkflowMode::Draft]);
    $birthday->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'yearly', 'anchor' => 'birth_date', 'filters' => []], 'next' => 'vorher'],
            ['id' => 'vorher', 'type' => 'wait', 'params' => ['kind' => 'relative_date', 'amount' => 7, 'unit' => 'days', 'direction' => 'before', 'anchor' => 'recurring_date', 'time' => '09:00'], 'next' => 'mail'],
            ['id' => 'mail', 'type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Alles Gute', 'body' => "alles Gute.\n\n{Abmelde-Link}", 'stop_on_reply' => false], 'next' => 'ende'],
            ['id' => 'ende', 'type' => 'end', 'params' => []],
        ]],
        'published_at' => now(),
    ]);

    $case = recurringCase(ConsentPurpose::Care);
    $case->recurringDates()->create(['kind' => RecurringDateKind::Wedding, 'date' => '2026-06-14']);
    $case->recurringDates()->create(['kind' => RecurringDateKind::Birth, 'date' => '2026-06-20']);

    $unconsented = recurringCase();
    $unconsented->recurringDates()->create(['kind' => RecurringDateKind::Birth, 'date' => '2026-06-20']);

    recurringTick('2027-06-07 09:01');
    recurringTick('2027-06-13 09:01');

    $skipped = $birthday->runs()->get()->map(fn (WorkflowRun $run) => $run->logs()->where('node_id', 'mail')->sole());

    expect(WorkflowDraft::pluck('node_id')->all())->toBe(['glueckwunsch_1'])
        ->and($skipped->pluck('result')->unique()->all())->toBe([WorkflowStepResult::Skipped])
        ->and($skipped->pluck('reason_code')->sort()->values()->all())->toBe([WorkflowReason::CareMailQuota->value, WorkflowReason::NoConsent->value]);
});

it('offers a family shoot on the first birthday and nothing on later ones', function () {
    WorkflowDefinition::where('key', 'kinder-und-familie')->update(['mode' => WorkflowMode::Draft]);
    $case = recurringCase();
    $case->recurringDates()->create(['kind' => RecurringDateKind::Birth, 'date' => '2026-05-10']);

    recurringTick('2027-04-12 09:01');
    recurringTick('2027-05-11 06:00');
    recurringTick('2028-04-10 09:01');

    expect(Task::where('case_id', $case->id)->pluck('title')->all())->toBe(['Familienshooting anbieten'])
        ->and(WorkflowRun::orderBy('id')->pluck('occurrence')->all())->toBe([1, 2]);
});

it('stores a yearly date from the case and stops its runs when it goes', function () {
    WorkflowDefinition::where('key', 'kinder-und-familie')->update(['mode' => WorkflowMode::Draft]);
    $case = recurringCase();
    $this->actingAs(staffMember(), 'staff');

    $this->post("/auftraege/{$case->public_id}/jahrestage", ['kind' => 'birth_date', 'date' => '2026-05-10'])->assertRedirect();

    $date = $case->recurringDates()->sole();
    expect(WorkflowRun::sole()->status)->toBe(WorkflowRunStatus::Waiting);

    $this->delete("/auftraege/{$case->public_id}/jahrestage/{$date->public_id}")->assertRedirect();

    expect(WorkflowRun::sole()->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($case->recurringDates()->exists())->toBeFalse();
});

it('asks the test run for the yearly date, not for the recurring one', function () {
    $workflow = WorkflowDefinition::where('key', 'hochzeitstag')->sole();
    $graph = $workflow->published->graph;
    $dated = recurringCase();
    $dated->recurringDates()->create(['kind' => RecurringDateKind::Wedding, 'date' => '2020-07-01']);
    $undated = recurringCase();
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')
        ->postJson("/einstellungen/workflows/{$workflow->public_id}/testlauf", ['graph' => $graph, 'case' => $dated->public_id])
        ->assertOk()
        ->assertJsonPath('missing', [])
        ->assertJsonPath('unsupported', []);

    $this->actingAs($owner, 'staff')
        ->postJson("/einstellungen/workflows/{$workflow->public_id}/testlauf", ['graph' => $graph, 'case' => $undated->public_id])
        ->assertOk()
        ->assertJsonPath('missing', ['wedding_date'])
        ->assertJsonPath('unsupported', []);
});

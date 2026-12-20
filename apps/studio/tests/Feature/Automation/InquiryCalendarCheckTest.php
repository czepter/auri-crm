<?php

use App\Automation\Actions\SeedWorkflowTemplates;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Enums\StaffRole;
use App\Enums\WorkflowEventType;
use App\Models\StudioClosure;
use App\Models\StudioSettings;
use App\Models\WorkflowEvent;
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
    WorkflowDefinition::where('key', 'anfrage')->update(['mode' => WorkflowMode::Draft]);
    $this->travelTo(CarbonImmutable::parse('2027-03-01 08:00', 'UTC'));
});

function calendarOther(string $date, bool $booked): void
{
    $other = ($booked ? ClientCase::factory()->booked() : ClientCase::factory())->create();
    Lead::factory()->for($other, 'case')->create();
    Shoot::factory()->for($other, 'case')->primary()->on($date)->create();
}

/** @return array{0: list<string>, 1: list<string>, 2: ClientCase} the drafts and tasks of a fresh inquiry for $date */
function calendarInquiry(?string $date): array
{
    $case = ClientCase::factory()->create();
    Lead::factory()->for($case, 'case')->create();
    $case->attachContact(Contact::factory()->create(['name' => 'Lena Berg']), CaseContactRole::Primary);

    if ($date !== null) {
        Shoot::factory()->for($case, 'case')->primary()->on($date)->create();
    }

    WorkflowEvent::record(WorkflowEventType::InquiryReceived, $case->id);

    return [
        WorkflowDraft::where('case_id', $case->id)->orderBy('id')->pluck('node_id')->all(),
        Task::where('case_id', $case->id)->orderBy('id')->pluck('title')->all(),
        $case,
    ];
}

it('says a free date is free', function () {
    [$drafts, $tasks, $case] = calendarInquiry('2027-09-18');

    expect($drafts)->toBe(['eingang'])
        ->and($tasks)->toBe(['Antwort mit Angebot oder Rückruf'])
        ->and(WorkflowDraft::where('case_id', $case->id)->sole()->body)->toContain('Der 18.09.2027 ist bei uns noch frei.');
    Notification::assertNothingSentTo($case->primaryContact());
});

it('calls a free date inside the studio threshold short notice', function () {
    StudioSettings::current()->forceFill(['short_notice_days' => 21])->save();
    StudioSettings::forgetCurrent();

    expect(calendarInquiry('2027-03-15')[0])->toBe(['eingang_kurz'])
        ->and(calendarInquiry('2027-03-29')[0])->toBe(['eingang']);
});

it('says a date taken by a booked shoot or a closure is taken', function () {
    calendarOther('2027-09-18', booked: true);
    StudioClosure::factory()->spanning('2027-12-24', '2027-12-31')->create(['label' => 'Weihnachtspause']);

    [$drafts, $tasks] = calendarInquiry('2027-09-18');

    expect($drafts)->toBe(['eingang_belegt'])
        ->and($tasks)->toBe(['Termin klären', 'Anderen Termin anbieten'])
        ->and(calendarInquiry('2027-12-27')[0])->toBe(['eingang_belegt']);
});

it('shows a date only requested or accepted but not booked as a possible conflict, never as free', function () {
    calendarOther('2027-09-18', booked: false);

    [$drafts, $tasks, $case] = calendarInquiry('2027-09-18');

    expect($drafts)->toBe(['eingang_konflikt'])
        ->and($tasks)->toBe(['Termin klären', 'Möglichen Terminkonflikt prüfen', 'Antwort mit Angebot oder Rückruf'])
        ->and(WorkflowDraft::where('case_id', $case->id)->sole()->body)->not->toContain('frei');
});

it('chooses no text block and asks the studio when the date is missing or past', function () {
    [$drafts, $tasks] = calendarInquiry(null);

    expect($drafts)->toBe(['eingang_offen'])
        ->and($tasks)->toBe(['Wunschtermin klären', 'Antwort mit Angebot oder Rückruf'])
        ->and(calendarInquiry('2027-02-01')[0])->toBe(['eingang_offen']);
});

it('lets the owner set the short notice threshold', function () {
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch('/einstellungen/workflows/kurzfristig', ['days' => 30])
        ->assertRedirect();

    expect(StudioSettings::current()->short_notice_days)->toBe(30);
});

it('writes the calendar check into the test run and the case history', function (string $date, bool $booked, string $line) {
    calendarOther('2027-09-18', $booked);
    $case = ClientCase::factory()->create();
    $case->attachContact(Contact::factory()->create(['name' => 'Lena Berg']), CaseContactRole::Primary);
    Shoot::factory()->for($case, 'case')->primary()->on($date)->create();
    $workflow = WorkflowDefinition::where('key', 'anfrage')->with('published')->sole();
    $admin = staffMember(StaffRole::Admin);

    $steps = collect($this->actingAs($admin, 'staff')
        ->postJson("/einstellungen/workflows/{$workflow->public_id}/testlauf", ['graph' => $workflow->published->graph, 'case' => $case->public_id])
        ->assertOk()
        ->json('steps'));

    expect($steps->firstWhere('nodeId', 'kalender')['calendar'])->toBe($line);

    WorkflowEvent::record(WorkflowEventType::InquiryReceived, $case->id);

    $this->actingAs($admin, 'staff')->get("/auftraege/{$case->public_id}/automationen")
        ->assertInertia(fn ($page) => $page->where('entries', fn ($entries) => collect($entries)->contains(fn ($entry) => $entry['result'] === 'checked' && $entry['reason'] === $line)));
})->with([
    'free' => ['2027-10-02', false, 'Wunschtermin: frei'],
    'short notice' => ['2027-03-05', false, 'Wunschtermin: kurzfristig (in 4 Tagen)'],
    'booked' => ['2027-09-18', true, 'Wunschtermin: belegt (gebuchtes Shooting)'],
    'conflict' => ['2027-09-18', false, 'Wunschtermin: belegt (möglicher Konflikt)'],
]);

it('stops at the calendar block without a requested date', function () {
    $graph = json_decode(file_get_contents(__DIR__.'/../../Fixtures/workflow-graphs/calendar-check.json'), true)['Kalenderprüfung'];
    $case = ClientCase::factory()->create();
    $workflow = WorkflowDefinition::where('key', 'anfrage')->sole();

    $steps = collect($this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->postJson("/einstellungen/workflows/{$workflow->public_id}/testlauf", ['graph' => $graph, 'case' => $case->public_id])
        ->assertOk()
        ->json('steps'));

    expect($steps->firstWhere('nodeId', 'n2'))->toMatchArray(['result' => 'stopped', 'calendar' => 'Kein Wunschtermin']);
});

it('takes the short notice threshold from the block, else from the studio', function () {
    $graph = json_decode(file_get_contents(__DIR__.'/../../Fixtures/workflow-graphs/calendar-short-notice-days.json'), true)['Kalenderprüfung mit Schwelle'];
    $case = ClientCase::factory()->create();
    Shoot::factory()->for($case, 'case')->primary()->on('2027-03-21')->create();
    $workflow = WorkflowDefinition::where('key', 'anfrage')->sole();
    $admin = staffMember(StaffRole::Admin);

    $line = fn (array $graph) => collect($this->actingAs($admin, 'staff')
        ->postJson("/einstellungen/workflows/{$workflow->public_id}/testlauf", ['graph' => $graph, 'case' => $case->public_id])
        ->assertOk()
        ->json('steps'))->firstWhere('nodeId', 'n2')['calendar'];

    expect($line($graph))->toBe('Wunschtermin: kurzfristig (in 20 Tagen)');

    $graph['nodes'][1]['params'] = [];

    expect($line($graph))->toBe('Wunschtermin: frei');
});

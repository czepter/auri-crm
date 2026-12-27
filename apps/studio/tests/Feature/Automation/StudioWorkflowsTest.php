<?php

use App\Automation\Actions\RunStudioWorkflows;
use App\Automation\Actions\SeedWorkflowTemplates;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\ConsentPurpose;
use App\Crm\Enums\ConsentSource;
use App\Crm\Enums\ConsentStatus;
use App\Crm\Enums\TaskAudience;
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
});

function studioRun(string $berlin): void
{
    test()->travelTo(CarbonImmutable::parse($berlin, 'Europe/Berlin'));
    app(RunStudioWorkflows::class)();
}

function studioContact(string $name, string $type, bool $optIn): Contact
{
    $case = ClientCase::factory()->create(['type' => $type]);
    $contact = Contact::factory()->create(['name' => $name, 'email' => fake()->unique()->safeEmail()]);
    $case->attachContact($contact, CaseContactRole::Primary);

    if ($optIn) {
        $contact->consents()->create(['purpose' => ConsentPurpose::Sales, 'status' => ConsentStatus::Granted, 'source' => ConsentSource::Studio, 'recorded_at' => now()]);
    }

    return $contact;
}

it('gives the studio its gallery check once a quarter and its price check once a year, never on a case', function () {
    WorkflowDefinition::whereIn('key', ['studio-intern-galerien', 'studio-intern-preise'])->update(['mode' => WorkflowMode::Draft]);

    // Both workflows are at version 1, so the order within one run is open.
    $titles = fn () => Task::orderBy('title')->pluck('title')->all();

    studioRun('2027-01-02 06:00');
    expect($titles())->toBe(['Alte Galerien prüfen', 'Preise und Angebotsvorlagen prüfen']);

    studioRun('2027-03-30 06:00');
    expect($titles())->toBe(['Alte Galerien prüfen', 'Preise und Angebotsvorlagen prüfen']);

    $before = Task::max('id');
    studioRun('2027-04-01 06:00');
    expect(Task::where('id', '>', $before)->pluck('title')->all())->toBe(['Alte Galerien prüfen']);

    $tasks = Task::all();

    expect($tasks)->toHaveCount(3)
        ->and($tasks->pluck('case_id')->filter()->all())->toBe([])
        ->and($tasks->pluck('audience')->unique()->all())->toBe([TaskAudience::Internal]);
});

it('lists only opted-in contacts of the campaign type on a task before the campaign, and writes to nobody', function () {
    WorkflowDefinition::where('key', 'saison-und-aktionen')->update(['mode' => WorkflowMode::Draft]);
    studioContact('Anna Wedding', 'wedding', true);
    studioContact('Ben Portrait', 'portrait', true);
    studioContact('Clara Portrait', 'portrait', false);

    $this->travelTo(CarbonImmutable::parse('2027-09-01 10:00', 'Europe/Berlin'));
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post('/aktionen', ['name' => 'Weihnachts-Minisessions', 'date' => '2027-12-11', 'project_type_key' => 'portrait'])
        ->assertRedirect();

    expect(Task::count())->toBe(0);

    studioRun('2027-10-30 06:00');
    studioRun('2027-10-31 06:00');

    $task = Task::sole();

    expect($task->title)->toBe('Kundenliste für die Aktion prüfen: Weihnachts-Minisessions')
        ->and($task->case_id)->toBeNull()
        ->and($task->description)->toContain('Ben Portrait')
        ->not->toContain('Anna Wedding')
        ->not->toContain('Clara Portrait')
        ->and(WorkflowDraft::count())->toBe(0);

    Notification::assertNothingSentTo(Contact::all());
});

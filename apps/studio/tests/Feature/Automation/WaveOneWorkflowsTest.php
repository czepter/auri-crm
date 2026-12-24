<?php

use App\Automation\Actions\SaveWorkflowDraft;
use App\Automation\Actions\SeedWorkflowTemplates;
use App\Automation\Actions\TickWorkflowRuns;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Automation\Support\WorkflowTemplates;
use App\Crm\Actions\AdvanceShootStatus;
use App\Crm\Actions\CompleteTask;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\ShootStatus;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Engagement\Actions\StartThread;
use App\Enums\WorkflowEventType;
use App\Models\StudioSettings;
use App\Models\WorkflowEvent;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\UpdatePaymentPlan;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Mail::fake();
    Storage::fake('documents');
    StudioSettings::current()->forceFill(['timezone' => 'Europe/Berlin'])->save();
    StudioSettings::forgetCurrent();
    config(['automation.wave_1_studios' => [config('tenancy.tenant_id')]]);
});

function waveOneActivate(): void
{
    test()->artisan('workflows:activate-wave-1')->assertSuccessful();
}

function waveOneTick(string $utc): void
{
    test()->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    app(TickWorkflowRuns::class)();
}

function waveOneRun(string $key): WorkflowRun
{
    return WorkflowDefinition::where('key', $key)->sole()->runs()->sole();
}

/** @return list<string> */
function waveOneDrafts(ClientCase $case): array
{
    return WorkflowDraft::where('case_id', $case->id)->orderBy('id')->pluck('node_id')->all();
}

/** @return list<string> */
function waveOneTasks(ClientCase $case): array
{
    return Task::where('case_id', $case->id)->orderBy('id')->pluck('title')->all();
}

function waveOneNothingSent(Contact $contact): void
{
    Notification::assertNothingSentTo($contact);
    Mail::assertNothingOutgoing();
}

it('switches the three workflows to draft for a listed studio and leaves the rest off', function () {
    waveOneActivate();

    expect(WorkflowDefinition::pluck('mode', 'key')->map->value->all())->toEqualCanonicalizing([
        ...array_fill_keys(collect(app(WorkflowTemplates::class)->all())->pluck('key')->all(), 'off'),
        'anfrage' => 'draft',
        'nach-dem-shooting' => 'draft',
        'zahlungen' => 'draft',
    ]);

    test()->artisan('workflows:activate-wave-1')
        ->expectsOutput('anfrage: graph unchanged, already draft')
        ->assertSuccessful();
});

it('changes nothing for a studio not listed', function () {
    config(['automation.wave_1_studios' => ['00000000-0000-4000-8000-000000000999']]);

    test()->artisan('workflows:activate-wave-1')->assertFailed();

    expect(WorkflowDefinition::count())->toBe(0);
});

it('turns an automatic copy back to draft and brings only an unedited copy up to the standard', function () {
    app(SeedWorkflowTemplates::class)();
    WorkflowDefinition::query()->update(['source_template_version' => 1]);
    WorkflowDefinition::where('key', 'anfrage')->update(['mode' => WorkflowMode::Automatic]);
    $edited = WorkflowDefinition::where('key', 'zahlungen')->sole();
    app(SaveWorkflowDraft::class)($edited, $edited->published->graph);

    test()->artisan('workflows:activate-wave-1')
        ->expectsOutput('anfrage: updated to the current standard, switched to draft')
        ->expectsOutput('zahlungen: graph unchanged, switched to draft')
        ->assertSuccessful();

    $templates = app(WorkflowTemplates::class);
    $anfrage = WorkflowDefinition::where('key', 'anfrage')->with('published')->sole();

    expect($anfrage->mode)->toBe(WorkflowMode::Draft)
        ->and($anfrage->published->version)->toBe(2)
        ->and($anfrage->published->graph)->toEqual($templates->graph($templates->find('anfrage')))
        ->and($edited->refresh()->source_template_version)->toBe(1)
        ->and($edited->published->version)->toBe(1);
});

it('drafts the inquiry follow-ups, moves with the requested date and stops on the reply', function () {
    waveOneActivate();
    $this->travelTo(CarbonImmutable::parse('2027-03-01 08:00', 'UTC'));
    $case = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'Lena Berg', 'email' => 'lena@example.test']);
    $case->attachContact($contact, CaseContactRole::Primary);
    $shoot = Shoot::factory()->for($case, 'case')->primary()->create(['date' => '2027-09-18']);

    WorkflowEvent::record(WorkflowEventType::InquiryReceived, $case->id);

    expect(waveOneDrafts($case))->toBe(['eingang'])
        ->and(waveOneTasks($case))->toBe(['Antwort mit Angebot oder Rückruf'])
        ->and(WorkflowDraft::where('node_id', 'eingang')->sole()->body)
        ->toBe("Guten Tag Lena Berg,\n\ndanke für Ihre Anfrage. Der 18.09.2027 ist bei uns noch frei. Bis morgen bekommen Sie von uns ein Angebot oder einen Vorschlag für ein Telefonat.\n\nFreundliche Grüße");

    waveOneTick('2027-03-02 08:00');
    expect(waveOneDrafts($case))->toBe(['eingang', 'nachfrage_1']);

    $shoot->update(['date' => '2027-10-09']);
    expect(WorkflowDraft::where('case_id', $case->id)->whereNull('stale_at')->count())->toBe(0);

    waveOneTick('2027-03-05 08:00');
    expect(waveOneDrafts($case))->toBe(['eingang', 'nachfrage_1', 'nachfrage_4'])
        ->and(WorkflowDraft::where('node_id', 'nachfrage_4')->sole()->body)->toContain('ist der 09.10.2027 für Sie noch aktuell?');

    $this->travelTo(CarbonImmutable::parse('2027-03-06 10:00', 'UTC'));
    app(StartThread::class)($case, $contact, 'Re: Dein Wunschtermin', 'Ja, passt.');

    waveOneTick('2027-03-15 08:00');
    waveOneTick('2027-04-04 07:00');

    $run = waveOneRun('anfrage');
    expect($run->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($run->logs()->where('reason_code', WorkflowReason::CustomerReplied->value)->exists())->toBeTrue()
        ->and(waveOneDrafts($case))->toBe(['eingang', 'nachfrage_1', 'nachfrage_4']);
    waveOneNothingSent($contact);
});

/** A shoot marked Fotografiert on 10 May 2027, 18:00 in Berlin. */
function waveOneShot(): array
{
    test()->travelTo(CarbonImmutable::parse('2027-05-10 16:00', 'UTC'));
    $case = ClientCase::factory()->booked()->create();
    $contact = Contact::factory()->create(['name' => 'Lena Berg', 'email' => 'lena@example.test']);
    $case->attachContact($contact, CaseContactRole::Primary);
    $shoot = Shoot::factory()->for($case, 'case')->primary()->atStatus(ShootStatus::Booked)->on('2027-05-10')->create();

    app(AdvanceShootStatus::class)($shoot, stage(ShootStatus::Shot));

    waveOneTick('2027-05-11 07:00');
    waveOneTick('2027-05-13 07:00');
    waveOneTick('2027-05-31 07:00');
    waveOneTick('2027-06-18 07:00');
    waveOneTick('2027-06-21 07:00');

    return [$case, $contact];
}

it('thanks, reports progress and escalates the gallery after the shoot', function () {
    waveOneActivate();
    [$case, $contact] = waveOneShot();

    expect(waveOneDrafts($case))->toBe(['danke', 'zwischenstand', 'fast_fertig'])
        ->and(waveOneTasks($case))->toBe(['Vorschau liefern', 'Vorschau an Dienstleister', 'Galerie liefern']);

    waveOneTick('2027-06-24 07:00');

    expect(waveOneTasks($case))->toBe(['Vorschau liefern', 'Vorschau an Dienstleister', 'Galerie liefern', 'Galerie überfällig'])
        ->and(waveOneRun('nach-dem-shooting')->status)->toBe(WorkflowRunStatus::Done);
    waveOneNothingSent($contact);
});

it('ends without escalation once the gallery task is done', function () {
    waveOneActivate();
    [$case, $contact] = waveOneShot();

    $this->travelTo(CarbonImmutable::parse('2027-06-22 12:00', 'UTC'));
    app(CompleteTask::class)(Task::where('title', 'Galerie liefern')->sole(), staffMember());
    waveOneTick('2027-06-24 07:00');

    expect(waveOneRun('nach-dem-shooting')->status)->toBe(WorkflowRunStatus::Done)
        ->and(waveOneTasks($case))->not->toContain('Galerie überfällig');
    waveOneNothingSent($contact);
});

/** A booked case with one rate of 1.000 € due on 20 June 2027. */
function waveOnePlan(): array
{
    test()->travelTo(CarbonImmutable::parse('2027-06-01 10:00', 'UTC'));
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    $case = bookedContactProject();
    Quote::factory()->for($case, 'case')->create(['status' => QuoteStatus::Accepted, 'accepted_at' => now(), ...Quote::computeVat(0)]);

    return [$case, app(CreatePaymentPlan::class)($case, 100_000, ['2027-06-20'])];
}

it('reminds of a rate on its moved due date and confirms the payment', function () {
    waveOneActivate();
    /** @var PaymentPlan $plan */
    [$case, $plan] = waveOnePlan();
    $installment = $plan->installments()->sole();

    app(UpdatePaymentPlan::class)($plan, 100_000, [['public_id' => $installment->public_id, 'amount' => 100_000, 'due_on' => '2027-07-10']]);
    invoiced($installment->fresh());

    waveOneTick('2027-06-17 07:00');
    expect(waveOneDrafts($case))->toBe([]);

    waveOneTick('2027-07-07 07:00');
    expect(waveOneDrafts($case))->toBe(['erinnerung'])
        ->and(WorkflowDraft::where('node_id', 'erinnerung')->sole()->subject)->toBe('Rate fällig am 10.07.2027');

    $this->travelTo(CarbonImmutable::parse('2027-07-08 09:00', 'UTC'));
    app(MarkInstallmentPaid::class)($installment->fresh(), SettledVia::Transfer, '2027-07-08', null);

    expect(waveOneDrafts($case))->toBe(['erinnerung', 'bestaetigung'])
        ->and(waveOneRun('zahlungen')->status)->toBe(WorkflowRunStatus::Done);
    waveOneNothingSent($case->primaryContact());
});

it('opens a task for an overdue rate, then drafts the reminder', function () {
    waveOneActivate();
    [$case, $plan] = waveOnePlan();
    invoiced($plan->installments()->sole());

    waveOneTick('2027-06-17 07:00');
    waveOneTick('2027-06-21 07:00');
    expect(waveOneTasks($case))->toBe(['Überfällige Rate klären']);

    waveOneTick('2027-06-24 07:00');
    expect(waveOneDrafts($case))->toBe(['erinnerung', 'ueberfaellig'])
        ->and(waveOneRun('zahlungen')->status)->toBe(WorkflowRunStatus::Done);
    waveOneNothingSent($case->primaryContact());
});

it('reads the share of drafts sent unchanged per workflow', function () {
    waveOneActivate();
    $this->travelTo(CarbonImmutable::parse('2027-03-01 08:00', 'UTC'));
    $case = ClientCase::factory()->create();
    $case->attachContact(Contact::factory()->create(['email' => 'lena@example.test']), CaseContactRole::Primary);
    WorkflowEvent::record(WorkflowEventType::InquiryReceived, $case->id);
    waveOneTick('2027-03-02 08:00');

    WorkflowDraft::where('node_id', 'eingang_offen')->update(['status' => 'sent', 'sent_unchanged' => true, 'decided_at' => now()]);
    WorkflowDraft::where('node_id', 'nachfrage_1')->update(['status' => 'sent', 'sent_unchanged' => false, 'decided_at' => now()]);

    test()->artisan('workflows:draft-stats')
        ->expectsTable(['Workflow', 'Sent', 'Unchanged', 'Share'], [['anfrage', 2, 1, '50 %']])
        ->assertSuccessful();
});

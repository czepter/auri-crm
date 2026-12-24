<?php

use App\Automation\Actions\SeedWorkflowTemplates;
use App\Automation\Actions\TickWorkflowRuns;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Crm\Actions\CompleteTask;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Engagement\Actions\StartThread;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
use App\Enums\StaffRole;
use App\Enums\WorkflowEventType;
use App\Models\StudioSettings;
use App\Models\User;
use App\Models\WorkflowEvent;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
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
    app(SeedWorkflowTemplates::class)();
});

/** Only the workflow under test runs, in draft mode like every studio's first switch-on. */
function waveTwoOn(string $key, WorkflowMode $mode = WorkflowMode::Draft): void
{
    WorkflowDefinition::where('key', $key)->update(['mode' => $mode]);
}

function waveTwoTick(string $utc): void
{
    test()->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    app(TickWorkflowRuns::class)();
}

function waveTwoRun(string $key): WorkflowRun
{
    return WorkflowDefinition::where('key', $key)->sole()->runs()->sole();
}

/** @return array{0: ClientCase, 1: Contact} */
function waveTwoCase(string $utc): array
{
    test()->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    $case = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'Lena Berg', 'email' => fake()->unique()->safeEmail()]);
    $case->attachContact($contact, CaseContactRole::Primary);

    return [$case, $contact];
}

/** @return list<string> */
function waveTwoDrafts(ClientCase $case): array
{
    return WorkflowDraft::where('case_id', $case->id)->orderBy('id')->pluck('node_id')->all();
}

/** @return list<string> */
function waveTwoTasks(ClientCase $case): array
{
    return Task::where('case_id', $case->id)->orderBy('id')->pluck('title')->all();
}

function waveTwoReply(ClientCase $case, Contact $contact, string $utc): void
{
    test()->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    app(StartThread::class)($case, $contact, 'Rückfrage', 'Eine Frage noch.');
}

function waveTwoStoppedBy(WorkflowRun $run, WorkflowReason $reason): bool
{
    return $run->status === WorkflowRunStatus::Stopped && $run->logs()->where('reason_code', $reason->value)->exists();
}

function waveTwoNothingSent(Contact $contact): void
{
    Notification::assertNothingSentTo($contact);
    Mail::assertNothingOutgoing();
}

it('reminds of an open quote before it expires and asks to follow up after', function () {
    waveTwoOn('angebot');
    [$case, $contact] = waveTwoCase('2027-06-01 10:00');
    Quote::factory()->for($case, 'case')->create(['status' => QuoteStatus::Sent, 'valid_until' => '2027-06-20', ...Quote::computeVat(0)]);
    WorkflowEvent::record(WorkflowEventType::QuoteSent, $case->id);

    waveTwoTick('2027-06-17 07:00');
    expect(waveTwoDrafts($case))->toBe(['erinnerung'])
        ->and(WorkflowDraft::sole()->body)->toStartWith("Guten Tag Lena Berg,\n\nIhr Angebot gilt");

    waveTwoTick('2027-06-20 07:00');
    expect(waveTwoTasks($case))->toBe(['Angebot nachfassen oder schließen'])
        ->and(waveTwoRun('angebot')->status)->toBe(WorkflowRunStatus::Done);
    waveTwoNothingSent($contact);
});

it('drops the quote reminder once the customer replied', function () {
    waveTwoOn('angebot');
    [$case, $contact] = waveTwoCase('2027-06-01 10:00');
    Quote::factory()->for($case, 'case')->create(['status' => QuoteStatus::Sent, 'valid_until' => '2027-06-20', ...Quote::computeVat(0)]);
    WorkflowEvent::record(WorkflowEventType::QuoteSent, $case->id);

    waveTwoReply($case, $contact, '2027-06-10 12:00');
    waveTwoTick('2027-06-17 07:00');

    expect(waveTwoStoppedBy(waveTwoRun('angebot'), WorkflowReason::CustomerReplied))->toBeTrue()
        ->and(waveTwoDrafts($case))->toBe([]);
    waveTwoNothingSent($contact);
});

it('thanks for the booking and sends a sign of life half a year ahead', function () {
    waveTwoOn('buchung');
    [$case, $contact] = waveTwoCase('2027-03-01 10:00');
    Shoot::factory()->for($case, 'case')->primary()->on('2027-10-02')->create();
    WorkflowEvent::record(WorkflowEventType::CaseBooked, $case->id);

    expect(waveTwoDrafts($case))->toBe(['danke'])
        ->and(waveTwoTasks($case))->toBe(['Buchung im Projekt bestätigen', 'Vertrag prüfen'])
        ->and($case->fresh()->isBooked())->toBeFalse();

    waveTwoTick('2027-04-02 07:00');
    expect(waveTwoDrafts($case))->toBe(['danke', 'lebenszeichen'])
        ->and(waveTwoRun('buchung')->status)->toBe(WorkflowRunStatus::Done);
    waveTwoNothingSent($contact);
});

it('opens a task instead of the sign of life after recent contact, and stops it on a reply', function () {
    waveTwoOn('buchung');
    [$case, $contact] = waveTwoCase('2027-03-01 10:00');
    Shoot::factory()->for($case, 'case')->primary()->on('2027-10-02')->create();
    WorkflowEvent::record(WorkflowEventType::CaseBooked, $case->id);

    $this->travelTo(CarbonImmutable::parse('2027-03-20 10:00', 'UTC'));
    Message::create(['thread_id' => Thread::factory()->create(['case_id' => $case->id])->id, 'author_id' => staffMember()->id, 'body' => 'Bis bald.']);

    waveTwoTick('2027-04-02 07:00');
    expect(waveTwoTasks($case))->toContain('Kurz melden, falls nötig')
        ->and(waveTwoDrafts($case))->toBe(['danke']);

    [$other, $partner] = waveTwoCase('2027-03-01 10:00');
    Shoot::factory()->for($other, 'case')->primary()->on('2027-10-02')->create();
    WorkflowEvent::record(WorkflowEventType::CaseBooked, $other->id);
    waveTwoReply($other, $partner, '2027-03-10 10:00');

    expect(waveTwoStoppedBy(WorkflowRun::where('case_id', $other->id)->sole(), WorkflowReason::CustomerReplied))->toBeTrue();
    waveTwoNothingSent($contact);
    waveTwoNothingSent($partner);
});

it('starts the booking workflow only on booking, once, however many triggers fire', function () {
    waveTwoOn('buchung');
    [$case] = waveTwoCase('2027-03-01 10:00');
    $quote = Quote::factory()->for($case, 'case')->create(['status' => QuoteStatus::Sent]);
    $accept = fn (StaffRole $role) => $this->actingAs(User::factory()->withMfa()->create(['role' => $role]), 'staff')
        ->post("/angebote/{$quote->public_id}/angenommen")->assertRedirect();
    $runs = fn () => WorkflowDefinition::where('key', 'buchung')->sole()->runs()->count();

    $accept(StaffRole::Manager);
    expect($quote->fresh()->status)->toBe(QuoteStatus::Accepted)
        ->and($runs())->toBe(0);

    $accept(StaffRole::Admin);
    $accept(StaffRole::Admin);
    expect($case->fresh()->isBooked())->toBeTrue()
        ->and($runs())->toBe(1);
});

it('starts the booking workflow when a project is booked without a quote', function () {
    waveTwoOn('buchung');
    [$case] = waveTwoCase('2027-03-01 10:00');

    $this->actingAs(User::factory()->withMfa()->create(), 'staff')->post("/auftraege/{$case->public_id}/buchung")->assertRedirect();

    expect(waveTwoDrafts($case))->toBe(['danke']);
});

it('asks the studio to release the questionnaire, reminds after a week and opens the review', function () {
    waveTwoOn('fragebogen');
    [$case, $contact] = waveTwoCase('2027-03-01 10:00');
    Shoot::factory()->for($case, 'case')->primary()->on('2027-08-14')->create();
    $questionnaire = FormInstance::factory()->for($case, 'case')->create();
    WorkflowEvent::record(WorkflowEventType::CaseBooked, $case->id);

    waveTwoTick('2027-07-03 07:00');
    expect(waveTwoTasks($case))->toBe(['Fragebogen freigeben'])
        ->and($questionnaire->fresh()->shared_at)->toBeNull();

    waveTwoReply($case, $contact, '2027-07-05 10:00');
    waveTwoTick('2027-07-10 07:00');
    expect(waveTwoDrafts($case))->toBe(['erinnerung']);

    $this->travelTo(CarbonImmutable::parse('2027-07-12 10:00', 'UTC'));
    WorkflowEvent::record(WorkflowEventType::QuestionnaireSubmitted, $case->id);

    expect(waveTwoTasks($case))->toBe(['Fragebogen freigeben', 'Fragebogen prüfen'])
        ->and(waveTwoRun('fragebogen')->status)->toBe(WorkflowRunStatus::Done);
    waveTwoNothingSent($contact);
});

it('keeps the questionnaire closed in automatic mode while automatic sending is locked', function () {
    config(['automation.workflow_auto_send' => false]);
    waveTwoOn('fragebogen', WorkflowMode::Automatic);
    [$case, $contact] = waveTwoCase('2027-03-01 10:00');
    Shoot::factory()->for($case, 'case')->primary()->on('2027-08-14')->create();
    $questionnaire = FormInstance::factory()->for($case, 'case')->create();
    WorkflowEvent::record(WorkflowEventType::CaseBooked, $case->id);

    waveTwoTick('2027-07-03 07:00');

    expect(waveTwoTasks($case))->toBe(['Fragebogen freigeben'])
        ->and($questionnaire->fresh()->shared_at)->toBeNull();
    waveTwoNothingSent($contact);
});

it('starts the questionnaire workflow only on booking, once, however many triggers fire', function () {
    waveTwoOn('fragebogen');
    [$case] = waveTwoCase('2027-03-01 10:00');
    Shoot::factory()->for($case, 'case')->primary()->on('2027-08-14')->create();
    $quote = Quote::factory()->for($case, 'case')->create(['status' => QuoteStatus::Sent]);
    $accept = fn (StaffRole $role) => $this->actingAs(User::factory()->withMfa()->create(['role' => $role]), 'staff')
        ->post("/angebote/{$quote->public_id}/angenommen")->assertRedirect();
    $runs = fn () => WorkflowDefinition::where('key', 'fragebogen')->sole()->runs()->count();

    $accept(StaffRole::Manager);
    expect($quote->fresh()->status)->toBe(QuoteStatus::Accepted)
        ->and($runs())->toBe(0);

    $accept(StaffRole::Admin);
    $accept(StaffRole::Admin);
    expect($case->fresh()->isBooked())->toBeTrue()
        ->and($runs())->toBe(1);
});

it('starts the questionnaire workflow when a project is booked without a quote', function () {
    waveTwoOn('fragebogen');
    [$case] = waveTwoCase('2027-03-01 10:00');
    Shoot::factory()->for($case, 'case')->primary()->on('2027-08-14')->create();
    FormInstance::factory()->for($case, 'case')->create();

    $this->actingAs(User::factory()->withMfa()->create(), 'staff')->post("/auftraege/{$case->public_id}/buchung")->assertRedirect();
    waveTwoTick('2027-07-03 07:00');

    expect(waveTwoTasks($case))->toBe(['Fragebogen freigeben']);
});

it('prepares the shoot and sends the eve reminder only while the shoot stands', function () {
    waveTwoOn('vorbereitung');
    [$case, $contact] = waveTwoCase('2027-08-01 10:00');
    Shoot::factory()->for($case, 'case')->primary()->on('2027-09-18')->create();
    WorkflowEvent::record(WorkflowEventType::ShootScheduled, $case->id);

    waveTwoTick('2027-09-04 07:00');
    waveTwoTick('2027-09-11 07:00');
    waveTwoReply($case, $contact, '2027-09-12 10:00');
    waveTwoTick('2027-09-15 07:00');
    waveTwoTick('2027-09-17 07:00');

    expect(waveTwoTasks($case))->toBe(['Location und Ablauf klären', 'Finale Details an Paar und Beteiligte', 'Ausrüstung packen'])
        ->and(waveTwoDrafts($case))->toBe(['woche', 'morgen']);

    [$other, $partner] = waveTwoCase('2027-08-01 10:00');
    $shoot = Shoot::factory()->for($other, 'case')->primary()->on('2027-09-18')->create();
    WorkflowEvent::record(WorkflowEventType::ShootScheduled, $other->id);
    waveTwoTick('2027-09-15 07:00');
    $shoot->forceFill(['cancelled_at' => now()])->save();
    waveTwoTick('2027-09-17 07:00');

    expect(waveTwoDrafts($other))->not->toContain('morgen');
    waveTwoNothingSent($contact);
    waveTwoNothingSent($partner);
});

it('delivers the gallery and asks for a review only on a marked case', function (bool $marked, array $drafts) {
    waveTwoOn('lieferung');
    [$case, $contact] = waveTwoCase('2027-10-01 08:00');
    WorkflowEvent::record(WorkflowEventType::GalleryPublished, $case->id);

    $this->travelTo(CarbonImmutable::parse('2027-10-03 10:00', 'UTC'));
    app(CompleteTask::class)(Task::where('title', 'Blogartikel')->sole(), staffMember());
    $case->forceFill(['review_marked_at' => $marked ? now() : null])->save();
    waveTwoReply($case, $contact, '2027-10-04 10:00');

    waveTwoTick('2027-10-05 07:00');
    waveTwoTick('2027-10-10 07:00');

    expect(waveTwoDrafts($case))->toBe($drafts)
        ->and(waveTwoTasks($case))->toBe(['Blogartikel', 'Blogartikel an Dienstleister'])
        ->and(waveTwoRun('lieferung')->status)->toBe(WorkflowRunStatus::Done);
    waveTwoNothingSent($contact);
})->with([
    'marked' => [true, ['galerie', 'bitte']],
    'not marked' => [false, ['galerie']],
]);

it('chains the album tasks so each waits on the one before', function () {
    waveTwoOn('album');
    [$case, $contact] = waveTwoCase('2027-11-01 10:00');
    WorkflowEvent::record(WorkflowEventType::AlbumOrdered, $case->id);

    [$design, $order, $deliver] = Task::where('case_id', $case->id)->orderBy('id')->get()->all();

    expect([$design->title, $order->title, $deliver->title])->toBe(['Album gestalten', 'Album bestellen', 'Album ausliefern'])
        ->and($design->depends_on_task_id)->toBeNull()
        ->and($order->depends_on_task_id)->toBe($design->id)
        ->and($deliver->depends_on_task_id)->toBe($order->id)
        ->and($order->isBlocked())->toBeTrue();
    waveTwoNothingSent($contact);
});

it('opens a task with a reply draft for a message left unanswered', function () {
    waveTwoOn('offene-kundennachrichten');
    [$case, $contact] = waveTwoCase('2027-05-03 08:00');
    waveTwoReply($case, $contact, '2027-05-03 10:00');

    waveTwoTick('2027-05-04 10:00');

    expect(waveTwoTasks($case))->toBe(['Nachricht beantworten'])
        ->and(waveTwoDrafts($case))->toBe(['entwurf'])
        ->and(waveTwoRun('offene-kundennachrichten')->status)->toBe(WorkflowRunStatus::Done);
    waveTwoNothingSent($contact);
});

it('files the conversation as settled and stops on a note „Sache geklärt“', function () {
    waveTwoOn('offene-kundennachrichten');
    [$case, $contact] = waveTwoCase('2027-05-03 08:00');
    waveTwoReply($case, $contact, '2027-05-03 10:00');

    $this->travelTo(CarbonImmutable::parse('2027-05-03 12:00', 'UTC'));
    $this->actingAs(staffMember(), 'staff')
        ->post("/auftraege/{$case->public_id}/notizen", ['body' => 'Telefoniert.', 'settled' => true]);

    waveTwoTick('2027-05-04 10:00');

    expect(waveTwoStoppedBy(waveTwoRun('offene-kundennachrichten'), WorkflowReason::CaseSettled))->toBeTrue()
        ->and(Thread::where('case_id', $case->id)->sole()->workState())->toBe('erledigt')
        ->and(waveTwoTasks($case))->toBe([]);
    waveTwoNothingSent($contact);
});

it('lets the studio mark a case for a review request', function () {
    $case = bookedContactProject();
    $staff = staffMember();

    $this->actingAs($staff, 'staff')->post("/auftraege/{$case->public_id}/bewertung")->assertRedirect();
    expect($case->fresh()->review_marked_at)->not->toBeNull();

    $this->actingAs($staff, 'staff')->post("/auftraege/{$case->public_id}/bewertung");
    expect($case->fresh()->review_marked_at)->toBeNull();
});

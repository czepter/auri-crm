<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Actions\TickWorkflowRuns;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Automation\Notifications\AutomationReminder;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Crm\Models\Task;
use App\Models\StudioSettings;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    config(['automation.workflow_auto_send' => false]);
    wfaSettings(['client_register' => 'informal']);
});

function wfaSettings(array $values): void
{
    StudioSettings::current()->forceFill($values)->save();
    StudioSettings::forgetCurrent();
}

function wfaCase(): array
{
    $case = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'Lena Berger', 'email' => 'lena@example.com']);
    $case->attachContact($contact, CaseContactRole::Primary);

    return [$case, $contact];
}

/** @param  list<array<string, mixed>>  $steps action params, chained from `a` */
function wfaRun(array $steps, WorkflowMode $mode, ClientCase $case, array $wait = []): WorkflowRun
{
    $definition = WorkflowDefinition::create(['key' => fake()->unique()->slug(2), 'name' => 'Anfrage', 'mode' => $mode]);
    $nodes = [['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => $wait === [] ? 'a' : 'w']];

    if ($wait !== []) {
        $nodes[] = ['id' => 'w', 'type' => 'wait', 'params' => $wait, 'next' => 'a'];
    }

    foreach ($steps as $i => $params) {
        $id = chr(ord('a') + $i);
        $nodes[] = ['id' => $id, 'type' => 'action', 'params' => $params, 'next' => $i + 1 < count($steps) ? chr(ord($id) + 1) : 'end'];
    }

    $nodes[] = ['id' => 'end', 'type' => 'end', 'params' => []];

    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'graph' => ['schema_version' => 1, 'nodes' => $nodes],
        'published_at' => now(),
    ]);

    return WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => 'start',
        'dedupe_key' => 'inquiry_received:1',
    ]);
}

function wfaMail(string $body = 'Dein {Projekttyp} steht an.', string $subject = 'Hallo'): array
{
    return ['kind' => 'message', 'channel' => 'mail', 'subject' => $subject, 'body' => $body, 'stop_on_reply' => false];
}

function wfaAdvance(WorkflowRun $run): WorkflowRun
{
    return app(AdvanceWorkflowRun::class)($run);
}

it('keeps a mail in draft mode as a draft with greeting and closing', function () {
    [$case] = wfaCase();

    $run = wfaAdvance(wfaRun([wfaMail()], WorkflowMode::Draft, $case));

    $draft = WorkflowDraft::query()->sole();
    expect($draft->body)->toStartWith('Hallo Lena,')->toContain($case->type->name)->toEndWith('Viele Grüße')
        ->and($draft->missing)->toBe([])
        ->and($draft->status)->toBe('open')
        ->and($run->logs()->sole()->result)->toBe(WorkflowStepResult::Draft);
    Notification::assertNothingSent();
});

it('puts the closing where {Signatur} stands, once', function () {
    [$case] = wfaCase();

    wfaAdvance(wfaRun([wfaMail("Danke.\n\n{Signatur}")], WorkflowMode::Draft, $case));

    expect(WorkflowDraft::query()->sole()->body)->toBe("Hallo Lena,\n\nDanke.\n\nViele Grüße");
});

it('drops the greeting that copies seeded before #851 typed into the body', function (string $register, string $typed, string $greeting, string $closing) {
    wfaSettings(['client_register' => $register]);
    [$case] = wfaCase();

    wfaAdvance(wfaRun([wfaMail($typed."Danke.\n\n{Signatur}")], WorkflowMode::Draft, $case));

    expect(WorkflowDraft::query()->sole()->body)->toBe($greeting."\n\nDanke.\n\n".$closing);
})->with([
    'informal' => ['informal', "Hallo {Vorname},\n\n", 'Hallo Lena,', 'Viele Grüße'],
    'formal' => ['formal', "Guten Tag {Vorname} {Nachname},\n\n", 'Guten Tag Lena Berger,', 'Freundliche Grüße'],
]);

it('keeps a greeting the studio wrote itself', function () {
    [$case] = wfaCase();

    wfaAdvance(wfaRun([wfaMail("Liebe {Vorname},\n\nDanke.\n\n{Signatur}")], WorkflowMode::Draft, $case));

    expect(WorkflowDraft::query()->sole()->body)->toBe("Hallo Lena,\n\nLiebe Lena,\n\nDanke.\n\nViele Grüße");
});

it('sends an automatic mail with the studio register once auto send is on', function (string $register, string $greeting) {
    config(['automation.workflow_auto_send' => true]);
    wfaSettings(['client_register' => $register]);
    [$case, $contact] = wfaCase();

    $run = wfaAdvance(wfaRun([wfaMail()], WorkflowMode::Automatic, $case));

    expect($run->logs()->sole()->result)->toBe(WorkflowStepResult::Sent)
        ->and(WorkflowDraft::query()->count())->toBe(0);
    Notification::assertSentTo($contact, AutomationReminder::class, fn (AutomationReminder $mail) => str_starts_with($mail->body(), $greeting));
})->with([
    'informal' => ['informal', 'Hallo Lena,'],
    'formal' => ['formal', 'Guten Tag Lena Berger,'],
]);

it('drafts an automatic mail while auto send is locked', function () {
    [$case] = wfaCase();

    $run = wfaAdvance(wfaRun([wfaMail()], WorkflowMode::Automatic, $case));

    expect($run->logs()->sole())
        ->result->toBe(WorkflowStepResult::Draft)
        ->reason_code->toBe(WorkflowReason::AutoSendLocked->value)
        ->and(WorkflowDraft::query()->count())->toBe(1);
    Notification::assertNothingSent();
});

it('drafts an automatic mail whose placeholder has no value', function () {
    config(['automation.workflow_auto_send' => true]);
    [$case] = wfaCase();

    $run = wfaAdvance(wfaRun([wfaMail('Die Rate über {Betrag} ist offen.')], WorkflowMode::Automatic, $case));

    expect($run->logs()->sole())
        ->result->toBe(WorkflowStepResult::Draft)
        ->reason_code->toBe(WorkflowReason::MissingFacts->value)
        ->and(WorkflowDraft::query()->sole()->missing)->toBe(['Betrag']);
    Notification::assertNothingSent();
});

// AURIC-359: no workflow mail carries a quote link yet; once {Angebot-Link} gets a value, a revoked contact must still get none.
it('drafts a quote follow-up to a revoked contact instead of sending a link', function () {
    config(['automation.workflow_auto_send' => true]);
    [$case, $contact] = wfaCase();
    $contact->revokePortalAccess();

    $run = wfaAdvance(wfaRun([wfaMail('Dein Angebot gilt noch drei Tage: {Angebot-Link}')], WorkflowMode::Automatic, $case));

    expect($run->logs()->sole())
        ->result->toBe(WorkflowStepResult::Draft)
        ->reason_code->toBe(WorkflowReason::MissingFacts->value)
        ->and(WorkflowDraft::query()->sole()->missing)->toBe(['Angebot-Link']);
    Notification::assertNothingSent();
});

it('creates a task with due date and assignee', function () {
    [$case] = wfaCase();
    $assignee = User::factory()->create();

    wfaAdvance(wfaRun([['kind' => 'task', 'title' => 'Rückruf {Vorname}', 'due_in_days' => 2, 'assignee' => $assignee->public_id]], WorkflowMode::Draft, $case));

    $task = Task::query()->sole();
    expect($task->title)->toBe('Rückruf Lena')
        ->and($task->assignee_id)->toBe($assignee->id)
        ->and($task->due_on->toDateString())->toBe(now(StudioSettings::current()->localTimezone())->addDays(2)->toDateString());
});

it('moves the lead to the stage', function () {
    [$case] = wfaCase();
    $lead = Lead::factory()->atStage('new')->create(['case_id' => $case->id]);

    $run = wfaAdvance(wfaRun([['kind' => 'set_status', 'stage' => 'quote_sent']], WorkflowMode::Draft, $case));

    expect($lead->refresh()->stage->key)->toBe('quote_sent')
        ->and($run->logs()->sole()->result)->toBe(WorkflowStepResult::Sent);
});

it('never books a case', function () {
    [$case] = wfaCase();
    $lead = Lead::factory()->atStage('quote_accepted')->create(['case_id' => $case->id]);

    $run = wfaAdvance(wfaRun([['kind' => 'set_status', 'stage' => 'booked']], WorkflowMode::Automatic, $case));

    expect($lead->refresh()->stage->key)->toBe('quote_accepted')
        ->and($case->refresh()->isBooked())->toBeFalse()
        ->and($run->logs()->sole()->result)->toBe(WorkflowStepResult::Skipped);
});

it('writes a note without an author', function () {
    [$case] = wfaCase();

    wfaAdvance(wfaRun([['kind' => 'note', 'text' => 'Anfrage von {Vorname} {Nachname}']], WorkflowMode::Draft, $case));

    expect($case->notes()->sole())
        ->body->toBe('Anfrage von Lena Berger')
        ->author_id->toBeNull();
});

it('notifies the team with the case link', function () {
    [$case] = wfaCase();
    $user = User::factory()->create();

    wfaAdvance(wfaRun([['kind' => 'notify_team', 'text' => 'Neue Anfrage: {Fall-Link}']], WorkflowMode::Draft, $case));

    Notification::assertSentTo($user, AutomationReminder::class, fn (AutomationReminder $notice) => $notice->subject() === 'Anfrage' && str_contains($notice->body(), "/auftraege/{$case->public_id}"));
});

it('puts the team notice on Telegram as an escalation with the case name', function () {
    config(['services.telegram' => ['bot_token' => 'T0KEN', 'bot_username' => 'auri_bot']]);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    [$case] = wfaCase();
    User::factory()->create(['telegram_chat_id' => 4711]);

    wfaAdvance(wfaRun([['kind' => 'notify_team', 'text' => 'Rückruf: Lena Berger, lena@example.com']], WorkflowMode::Draft, $case));

    Http::assertSent(fn ($request) => $request['chat_id'] === 4711
        && str_contains($request['text'], '<b>Anfrage</b>')
        && str_contains($request['text'], e($case->name))
        && ! str_contains($request['text'], 'lena@example.com'));
});

it('skips what falls due during the studio pause and catches nothing up afterwards', function () {
    config(['automation.workflow_auto_send' => true]);
    [$case] = wfaCase();
    $run = wfaAdvance(wfaRun([wfaMail()], WorkflowMode::Automatic, $case, ['kind' => 'duration', 'amount' => 1, 'unit' => 'hours']));
    wfaSettings(['workflows_paused' => true]);

    $this->travelTo(now()->addHours(2));
    app(TickWorkflowRuns::class)();
    wfaSettings(['workflows_paused' => false]);
    app(TickWorkflowRuns::class)();

    expect($run->refresh()->status)->toBe(WorkflowRunStatus::Done)
        ->and($run->logs()->where('node_id', 'a')->sole())
        ->result->toBe(WorkflowStepResult::Skipped)
        ->reason_code->toBe(WorkflowReason::StudioPaused->value)
        ->and(WorkflowDraft::query()->count())->toBe(0);
    Notification::assertNothingSent();
});

it('starts a new workflow off', function () {
    expect(WorkflowDefinition::create(['key' => 'neu', 'name' => 'Neu'])->refresh()->mode)->toBe(WorkflowMode::Off);
});

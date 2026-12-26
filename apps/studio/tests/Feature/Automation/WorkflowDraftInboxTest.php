<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Actions\DeliverWorkflowEvent;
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
use App\Enums\StaffRole;
use App\Enums\WorkflowEventType;
use App\Models\StudioSettings;
use App\Models\WorkflowEvent;
use App\Notifications\Models\TelegramPending;
use App\Notifications\Support\NotificationPreferences;
use App\Support\LiveUpdate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    StudioSettings::current()->forceFill(['client_register' => 'informal'])->save();
    StudioSettings::forgetCurrent();

    $this->owner = staffMember(StaffRole::Admin);
    $this->contact = Contact::factory()->create(['name' => 'Anna Meier', 'email' => 'anna@example.de']);
    $this->case = ClientCase::factory()->create(['name' => 'Hochzeit Anna Meier']);
    $this->case->attachContact($this->contact, CaseContactRole::Primary);

    $definition = WorkflowDefinition::create(['key' => 'anfrage', 'name' => 'Anfrage', 'mode' => WorkflowMode::Draft]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'a'],
            ['id' => 'a', 'type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Dein Termin', 'body' => 'Der Termin ist frei.', 'stop_on_reply' => false], 'next' => 'end'],
            ['id' => 'end', 'type' => 'end', 'params' => []],
        ]],
        'published_at' => now(),
    ]);

    app(AdvanceWorkflowRun::class)(WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $this->case->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => 'start',
        'dedupe_key' => 'inquiry_received:1',
    ]));

    $this->draft = WorkflowDraft::query()->sole();
});

it('queues a new draft for the owner on Telegram without its text', function () {
    config(['services.telegram' => ['bot_token' => 'T0KEN', 'bot_username' => 'auri_bot']]);
    $this->owner->forceFill(['telegram_chat_id' => 4711])->save();
    staffMember(StaffRole::Manager)->forceFill(['telegram_chat_id' => 4712])->save();

    $this->draft->replicate(['public_id'])->fill(['effect_key' => 'zweiter'])->save();

    expect(TelegramPending::query()->sole())
        ->user_id->toBe($this->owner->id)
        ->event->toBe('drafts')
        ->title->toBe('Entwurf wartet')
        ->line->toBe('Hochzeit Anna Meier')
        ->url->toEndWith('/posteingang/entwuerfe');
});

it('lists the draft under Entwürfe and counts it on the Posteingang', function () {
    $this->actingAs($this->owner, 'staff')
        ->get('/posteingang/entwuerfe')
        ->assertInertia(fn ($page) => $page
            ->component('Automation/Drafts')
            ->where('drafts.0.workflow', 'Anfrage')
            ->where('drafts.0.addresses', 'Anna Meier <anna@example.de>')
            ->where('drafts.0.stale', null)
            ->where('workflowsOn', true));

    $this->actingAs($this->owner, 'staff')
        ->get('/posteingang')
        ->assertInertia(fn ($page) => $page->where('workflowDrafts', 1));
});

it('keeps a workflow mail from a contact who unsubscribed', function () {
    app(NotificationPreferences::class)->set($this->contact, '*', 'mail', false);

    $this->actingAs($this->owner, 'staff')
        ->post("/posteingang/workflow-entwuerfe/{$this->draft->public_id}/senden", ['subject' => 'Dein Termin', 'body' => 'Neu.'])
        ->assertSessionHasErrors(['body' => WorkflowReason::NoRecipient->label()]);

    Notification::assertNotSentTo($this->contact, AutomationReminder::class);
});

it('sends the draft once, records who approved it and whether the text changed', function () {
    $this->actingAs($this->owner, 'staff')
        ->post("/posteingang/workflow-entwuerfe/{$this->draft->public_id}/senden", ['subject' => 'Dein Termin', 'body' => 'Neu geschrieben.'])
        ->assertRedirect('/posteingang/entwuerfe');

    Notification::assertSentTo($this->contact, AutomationReminder::class, fn ($mail) => $mail->body() === 'Neu geschrieben.');
    expect($this->draft->fresh())
        ->status->toBe('sent')
        ->sent_unchanged->toBeFalse()
        ->decided_by->toBe($this->owner->id);

    $log = $this->draft->run->logs()->latest('id')->first();
    expect($log->result)->toBe(WorkflowStepResult::Sent)->and($log->reason_text)->toBe("Freigegeben von {$this->owner->name}");

    $this->actingAs($this->owner, 'staff')
        ->post("/posteingang/workflow-entwuerfe/{$this->draft->public_id}/senden", ['subject' => 'Dein Termin', 'body' => 'Neu geschrieben.'])
        ->assertSessionHasErrors('draft');

    Notification::assertSentToTimes($this->contact, AutomationReminder::class, 1);
});

it('counts a draft sent as written as unchanged', function () {
    $this->actingAs($this->owner, 'staff')
        ->post("/posteingang/workflow-entwuerfe/{$this->draft->public_id}/senden", ['subject' => $this->draft->subject, 'body' => $this->draft->body]);

    expect($this->draft->fresh()->sent_unchanged)->toBeTrue();
});

it('discards the draft and logs it as skipped with the person', function () {
    $this->actingAs($this->owner, 'staff')
        ->post("/posteingang/workflow-entwuerfe/{$this->draft->public_id}/verwerfen")
        ->assertRedirect('/posteingang/entwuerfe');

    Notification::assertNothingSent();
    expect($this->draft->fresh()->status)->toBe('discarded');

    $log = $this->draft->run->logs()->latest('id')->first();
    expect($log->result)->toBe(WorkflowStepResult::Skipped)
        ->and($log->reason_code)->toBe(WorkflowReason::Discarded->value)
        ->and($log->reason_text)->toBe("Verworfen von {$this->owner->name}");
});

it('marks the draft stale on a reply and refuses to send it unreviewed', function () {
    $this->travel(1)->minutes();
    WorkflowEvent::record(WorkflowEventType::MessageReceived, $this->case->id);
    app(DeliverWorkflowEvent::class)(WorkflowEvent::query()->latest('id')->first());

    expect($this->draft->fresh()->stale_reason)->toBe(WorkflowReason::CustomerReplied);

    $this->actingAs($this->owner, 'staff')
        ->post("/posteingang/workflow-entwuerfe/{$this->draft->public_id}/senden", ['subject' => $this->draft->subject, 'body' => $this->draft->body])
        ->assertSessionHasErrors('body');

    Notification::assertNothingSent();

    $this->actingAs($this->owner, 'staff')
        ->post("/posteingang/workflow-entwuerfe/{$this->draft->public_id}/senden", ['subject' => $this->draft->subject, 'body' => $this->draft->body, 'reviewed' => true])
        ->assertRedirect('/posteingang/entwuerfe');

    Notification::assertSentTo($this->contact, AutomationReminder::class);
});

it('writes a stale draft anew from its template and lifts the mark', function () {
    $this->draft->update(['body' => 'Alt', 'stale_at' => now(), 'stale_reason' => WorkflowReason::Rescheduled]);

    $this->actingAs($this->owner, 'staff')
        ->post("/posteingang/workflow-entwuerfe/{$this->draft->public_id}/erneuern")
        ->assertRedirect("/posteingang/entwuerfe?entwurf={$this->draft->public_id}");

    expect($this->draft->fresh())
        ->body->toStartWith('Hallo Anna,')->toContain('Der Termin ist frei.')
        ->stale_at->toBeNull()
        ->stale_reason->toBeNull();
});

it('keeps drafts of a case from staff who cannot see it', function () {
    $this->actingAs(staffMember(StaffRole::Contributor), 'staff')
        ->post("/posteingang/workflow-entwuerfe/{$this->draft->public_id}/senden", ['subject' => 'x', 'body' => 'y'])
        ->assertForbidden();
});

it('tells the open tabs when a draft is sent, discarded or written anew', function (string $action) {
    config(['services.mercure.url' => 'http://hub/.well-known/mercure', 'services.mercure.publisher_key' => 'publisher-key']);
    Http::fake();

    $this->actingAs($this->owner, 'staff')
        ->post("/posteingang/workflow-entwuerfe/{$this->draft->public_id}/{$action}", ['subject' => 'Dein Termin', 'body' => 'Neu geschrieben.'])
        ->assertSessionHasNoErrors();

    Http::assertSent(fn (Request $request) => $request['topic'] === LiveUpdate::topic());
})->with(['senden', 'verwerfen', 'erneuern']);

it('answers an action on a draft decided in another tab with the list', function (string $decided, string $action) {
    $other = $this->draft->replicate(['public_id'])->fill(['effect_key' => 'zweiter']);
    $other->save();
    match ($decided) {
        'sent', 'discarded' => $this->draft->update(['status' => $decided, 'body' => 'Wie entschieden.']),
        'deleted' => $this->draft->delete(),
    };

    $this->actingAs($this->owner, 'staff')
        ->from('/posteingang/entwuerfe')
        ->post("/posteingang/workflow-entwuerfe/{$this->draft->public_id}/{$action}", ['subject' => 'Dein Termin', 'body' => 'Aus dem alten Tab.', 'reviewed' => true])
        ->assertRedirect('/posteingang/entwuerfe')
        ->assertSessionHasErrors(['draft' => 'Diesen Entwurf gibt es nicht mehr']);

    Notification::assertNothingSent();
    expect($this->draft->fresh()?->only(['status', 'body']))->toBe($decided === 'deleted' ? null : ['status' => $decided, 'body' => 'Wie entschieden.'])
        ->and($other->fresh()->only(['status', 'subject', 'body']))->toBe($other->only(['status', 'subject', 'body']));
})->with(['sent', 'discarded', 'deleted'])->with(['senden', 'verwerfen', 'erneuern', 'ki']);

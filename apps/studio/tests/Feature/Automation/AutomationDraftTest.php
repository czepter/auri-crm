<?php

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Notifications\AutomationReminder;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();

    $this->owner = staffMember(StaffRole::Admin);
    $this->contact = Contact::factory()->create();
    $project = ClientCase::factory()->create(['name' => 'Hochzeit Meier', 'portal_visible' => true]);
    $project->attachContact($this->contact, CaseContactRole::Primary);

    $this->draft = AutomationRun::create([
        'anchorable_type' => $project->getMorphClass(),
        'anchorable_id' => $project->id,
        'idempotency_key' => 'draft',
        'fired_at' => now(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Ihre Buchung',
        'body' => 'Wir freuen uns auf Hochzeit Meier.',
        'contact_ids' => [$this->contact->id],
    ]);
});

it('lists the draft under Entwürfe, bound to its case, and nowhere in the Eingang', function () {
    $this->actingAs($this->owner, 'staff')
        ->get('/posteingang/entwuerfe')
        ->assertInertia(fn ($page) => $page
            ->component('Automation/Drafts')
            ->where('drafts.0.source', 'reminder')
            ->where('drafts.0.subject', 'Ihre Buchung')
            ->where('drafts.0.caseName', 'Hochzeit Meier')
            ->where('workflowsOn', false));

    $this->actingAs($this->owner, 'staff')
        ->get('/posteingang')
        ->assertInertia(fn ($page) => $page->missing('drafts')->where('workflowDrafts', 1)->where('nav.drafts', 1));
});

it('shows the draft as a step in the case Verlauf', function () {
    $case = ClientCase::query()->where('name', 'Hochzeit Meier')->sole();

    $this->actingAs($this->owner, 'staff')
        ->get("/auftraege/{$case->public_id}/automationen")
        ->assertInertia(fn ($page) => $page
            ->where('entries.0.result', 'draft')
            ->where('entries.0.channel', 'mail')
            ->where('entries.0.draftId', $this->draft->public_id));
});

it('opens the draft on a compose screen', function () {
    $this->actingAs($this->owner, 'staff')
        ->get("/posteingang/entwuerfe/{$this->draft->public_id}/senden")
        ->assertInertia(fn ($page) => $page
            ->component('Automation/SendDraft')
            ->where('body', 'Wir freuen uns auf Hochzeit Meier.')
            ->where('recipients.0.email', $this->contact->email));
});

it('sends the edited text and records it', function () {
    $this->actingAs($this->owner, 'staff')
        ->post("/posteingang/entwuerfe/{$this->draft->public_id}/versenden", [
            'subject' => 'Eure Buchung',
            'message' => 'Bis bald.',
        ])
        ->assertRedirect('/posteingang/entwuerfe');

    Notification::assertSentTo($this->contact, AutomationReminder::class, fn ($mail) => $mail->subject() === 'Eure Buchung' && $mail->body() === 'Bis bald.');

    expect($this->draft->fresh())->status->toBe(AutomationRunStatus::Sent)->subject->toBe('Eure Buchung');

    $this->actingAs($this->owner, 'staff')
        ->post("/posteingang/entwuerfe/{$this->draft->public_id}/versenden", ['subject' => 'Eure Buchung', 'message' => 'Bis bald.'])
        ->assertSessionHasErrors('draft');

    Notification::assertSentToTimes($this->contact, AutomationReminder::class, 1);
});

it('discards a draft without sending', function () {
    $this->actingAs($this->owner, 'staff')
        ->post("/posteingang/entwuerfe/{$this->draft->public_id}/verwerfen")
        ->assertRedirect('/posteingang/entwuerfe')
        ->assertSessionHas('status', 'Entwurf verworfen');

    expect(AutomationRun::sole()->status)->toBe(AutomationRunStatus::Skipped);
    Notification::assertNothingSent();
});

it('keeps single line breaks in the mail, for a sent draft as for any other', function () {
    $this->actingAs($this->owner, 'staff')
        ->post("/posteingang/entwuerfe/{$this->draft->public_id}/versenden", ['subject' => 'Eure Buchung', 'message' => "Hallo\nbis bald\n\nStudio <b>"]);

    Notification::assertSentTo($this->contact, AutomationReminder::class, function (AutomationReminder $mail) {
        $html = (string) $mail->toMail($this->contact)->render();

        return str_contains($html, "Hallo<br>\nbis bald") && str_contains($html, 'Studio &lt;b&gt;');
    });
});

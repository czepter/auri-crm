<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Actions\DeliverWorkflowEvent;
use App\Automation\Actions\SeedWorkflowTemplates;
use App\Automation\Actions\TickWorkflowRuns;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Automation\Notifications\AutomationReminder;
use App\Automation\Support\WorkflowConditions;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\ConsentPurpose;
use App\Crm\Enums\ConsentSource;
use App\Crm\Enums\ConsentStatus;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Voucher;
use App\Enums\StaffRole;
use App\Enums\WorkflowEventType;
use App\Models\StudioSettings;
use App\Models\WorkflowEvent;
use App\Notifications\Support\NotificationPreferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    config(['automation.workflow_auto_send' => true]);
    StudioSettings::current()->forceFill(['client_register' => 'informal', 'care_mail_basis' => 'opt_out'])->save();
    StudioSettings::forgetCurrent();

    $this->buyer = Contact::factory()->create(['name' => 'Lena Berg', 'email' => 'lena@example.test']);
    $this->recipient = Contact::factory()->create(['name' => 'Max Berg', 'email' => 'max@example.test']);
    $this->case = ClientCase::factory()->create();
    $this->case->attachContact($this->recipient, Voucher::RECIPIENT_ROLE);
    $this->case->attachContact($this->buyer, CaseContactRole::Primary);
});

function recipientMailRun(ClientCase $case, WorkflowMode $mode, ?string $occursOn = null): WorkflowRun
{
    $definition = WorkflowDefinition::create(['key' => "mail-{$case->id}-{$mode->value}", 'name' => 'Mail', 'mode' => $mode]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'a'],
            ['id' => 'a', 'type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Hallo', 'body' => 'Für {Vorname}.', 'stop_on_reply' => false], 'next' => 'end'],
            ['id' => 'end', 'type' => 'end', 'params' => []],
        ]],
        'published_at' => now(),
    ]);

    $run = WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => 'start',
        'occurs_on' => $occursOn,
        'dedupe_key' => "mail:{$case->id}:{$mode->value}",
    ]);
    app(AdvanceWorkflowRun::class)($run);

    return $run;
}

function voucherReminderDue(Contact $buyer, WorkflowMode $mode, ?Closure $beforeDue = null): ClientCase
{
    test()->travelTo('2027-01-04 10:00');
    app(SeedWorkflowTemplates::class)();
    WorkflowDefinition::where('key', 'gutscheine')->update(['mode' => $mode]);
    $case = ClientCase::factory()->create();
    $case->attachContact($buyer, CaseContactRole::Primary);
    test()->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/auftraege/{$case->public_id}/gutschein", [
        'code' => 'WEIHNACHT-7',
        'value_cents' => 15000,
        'recipient_name' => 'Max Berg',
        'recipient_email' => 'max@example.test',
        'issued_on' => '2027-01-04',
        'expires_on' => '2027-06-30',
    ])->assertRedirect();
    app(DeliverWorkflowEvent::class)(WorkflowEvent::query()->where('type', WorkflowEventType::VoucherIssued)->latest('id')->firstOrFail());

    $beforeDue && $beforeDue();
    test()->travelTo('2027-05-05 12:00');
    app(TickWorkflowRuns::class)();

    return $case;
}

function careConsent(Contact $contact, ConsentStatus $status): void
{
    $contact->consents()->create(['purpose' => ConsentPurpose::Care, 'status' => $status, 'source' => ConsentSource::Studio, 'recorded_at' => now()]);
}

it('sends no workflow mail to a person on the case only as voucher recipient, and does not greet them', function () {
    recipientMailRun($this->case, WorkflowMode::Automatic);

    Notification::assertNotSentTo($this->recipient, AutomationReminder::class);
    Notification::assertSentTo($this->buyer, AutomationReminder::class, fn (AutomationReminder $mail) => str_contains($mail->body(), 'Hallo Lena,')
        && str_contains($mail->body(), 'Für Lena.')
        && ! str_contains($mail->body(), 'Max'));
});

it('drafts the voucher expiry reminder for the buyer, not the recipient', function () {
    voucherReminderDue($this->buyer, WorkflowMode::Draft);

    $draft = WorkflowDraft::sole();
    expect($draft->contact_ids)->toBe([$this->buyer->id])
        ->and($draft->body)->not->toContain('Max');
});

it('sends the voucher expiry reminder to nobody, not the recipient alone, once the buyer unsubscribed', function () {
    $case = voucherReminderDue($this->buyer, WorkflowMode::Automatic, function () {
        app(NotificationPreferences::class)->set($this->buyer, '*', 'mail', false);
        careConsent($this->buyer, ConsentStatus::Objected);
    });

    Notification::assertNothingSent();
    expect(WorkflowDraft::count())->toBe(0)
        ->and(WorkflowRun::where('case_id', $case->id)->sole()->current_node_id)->toBe('ende_1');

    // The template's branch logs nothing; a mail step without one has to name the reason.
    $reason = recipientMailRun($case, WorkflowMode::Automatic)->logs()->sole()->reason_code;

    expect($reason)->toBe(WorkflowReason::Unsubscribed->value);
    Notification::assertNothingSent();
});

it('keeps a waiting draft from the voucher recipient whose id it carries', function () {
    recipientMailRun($this->case, WorkflowMode::Draft);
    $draft = WorkflowDraft::sole();
    $draft->update(['contact_ids' => [$this->buyer->id, $this->recipient->id]]);
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');

    $this->get('/posteingang/entwuerfe')
        ->assertInertia(fn ($page) => $page->where('drafts.0.addresses', 'Lena Berg <lena@example.test>'));
    $this->post("/posteingang/workflow-entwuerfe/{$draft->public_id}/senden", ['subject' => 'Hallo', 'body' => 'Text'])->assertSessionHasNoErrors();

    Notification::assertSentTo($this->buyer, AutomationReminder::class);
    Notification::assertNotSentTo($this->recipient, AutomationReminder::class);
});

it('keeps sending to every other contact on a case with a voucher recipient', function () {
    $partner = Contact::factory()->create(['email' => 'partner@example.test']);
    $this->case->attachContact($partner, CaseContactRole::Payer);

    recipientMailRun($this->case, WorkflowMode::Automatic);

    Notification::assertSentTo($this->buyer, AutomationReminder::class);
    Notification::assertSentTo($partner, AutomationReminder::class);
    Notification::assertNotSentTo($this->recipient, AutomationReminder::class);
});

it('mails a voucher recipient who also has another role on the case exactly once', function () {
    $this->case->attachContact($this->recipient, 'Trauzeuge');
    $this->case->attachContact($this->recipient, CaseContactRole::Payer);

    recipientMailRun($this->case, WorkflowMode::Automatic);

    Notification::assertSentToTimes($this->recipient, AutomationReminder::class, 1);
});

it('decides care consent without the voucher recipient', function () {
    careConsent($this->recipient, ConsentStatus::Objected);
    expect(app(WorkflowConditions::class)->careMailAllowed($this->case))->toBeTrue();

    StudioSettings::current()->forceFill(['care_mail_basis' => 'opt_in'])->save();
    StudioSettings::forgetCurrent();
    careConsent($this->recipient, ConsentStatus::Granted);
    expect(app(WorkflowConditions::class)->careMailAllowed($this->case))->toBeFalse();

    careConsent($this->buyer, ConsentStatus::Granted);
    $this->recipient->consents()->delete();
    expect(app(WorkflowConditions::class)->careMailAllowed($this->case))->toBeTrue();
});

it('does not let the buyer\'s care mail use up the voucher recipient\'s quarter', function () {
    $own = ClientCase::factory()->create();
    $own->attachContact($this->recipient, CaseContactRole::Primary);
    recipientMailRun($this->case, WorkflowMode::Draft, now()->toDateString());

    $run = recipientMailRun($own, WorkflowMode::Draft, now()->toDateString());

    expect($run->logs()->where('node_id', 'a')->sole()->reason_code)->not->toBe(WorkflowReason::CareMailQuota->value)
        ->and(WorkflowDraft::where('case_id', $own->id)->count())->toBe(1);
});

it('sends the care mail to the buyer alone when the voucher recipient unsubscribed', function () {
    app(NotificationPreferences::class)->set($this->recipient, '*', 'mail', false);

    recipientMailRun($this->case, WorkflowMode::Automatic, now()->toDateString());

    Notification::assertSentTo($this->buyer, AutomationReminder::class);
    Notification::assertNotSentTo($this->recipient, AutomationReminder::class);
});

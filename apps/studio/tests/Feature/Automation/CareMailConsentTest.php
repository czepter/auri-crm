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
use App\Automation\Support\WorkflowConditions;
use App\Automation\Support\WorkflowPlaceholders;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\ConsentPurpose;
use App\Crm\Enums\ConsentSource;
use App\Crm\Enums\ConsentStatus;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Mail::fake();
});

function consentCase(): ClientCase
{
    $case = ClientCase::factory()->create();
    $case->attachContact(Contact::factory()->create(['name' => 'Lena Berg', 'email' => 'lena@example.test']), CaseContactRole::Primary);

    return $case;
}

function consentGive(ClientCase $case, ConsentPurpose $purpose, ConsentStatus $status): void
{
    $case->primaryContact()->consents()->create(['purpose' => $purpose, 'status' => $status, 'source' => ConsentSource::Studio, 'recorded_at' => now()]);
}

/** @param  array<string, mixed>  $trigger */
function consentRun(ClientCase $case, array $mailParams, array $trigger = ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], bool $advance = true): WorkflowRun
{
    $definition = WorkflowDefinition::create(['key' => fake()->unique()->slug(2), 'name' => 'Hochzeitstag', 'mode' => WorkflowMode::Draft]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => $trigger, 'next' => 'warten'],
            ['id' => 'warten', 'type' => 'wait', 'params' => ['kind' => 'duration', 'amount' => 1, 'unit' => 'days'], 'next' => 'mail'],
            ['id' => 'mail', 'type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Alles Liebe', 'body' => "alles Liebe.\n\n{Abmelde-Link}", 'stop_on_reply' => false, ...$mailParams], 'next' => 'ende'],
            ['id' => 'ende', 'type' => 'end', 'params' => []],
        ]],
        'published_at' => now(),
    ]);

    $run = WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => 'start',
        'dedupe_key' => fake()->uuid(),
    ]);

    return $advance ? app(AdvanceWorkflowRun::class)($run) : $run;
}

it('answers care mails by the studio basis and selling only by opt-in', function () {
    $conditions = app(WorkflowConditions::class);
    $case = consentCase();

    expect(StudioSettings::current()->care_mail_basis)->toBe('opt_in')
        ->and($conditions->careMailAllowed($case))->toBeFalse();

    app(UpdateStudioSetting::class)('care_mail_basis', 'opt_out');

    expect($conditions->careMailAllowed($case))->toBeTrue()
        ->and($conditions->salesAllowed($case))->toBeFalse()
        ->and($conditions->holds('all', [['condition' => 'sales_opt_in', 'is' => false]], $case))->toBeTrue();

    consentGive($case, ConsentPurpose::Care, ConsentStatus::Objected);
    consentGive($case, ConsentPurpose::Sales, ConsentStatus::Granted);

    expect($conditions->careMailAllowed($case))->toBeFalse()
        ->and($conditions->salesAllowed($case))->toBeTrue();

    app(UpdateStudioSetting::class)('care_mail_basis', 'opt_in');
    consentGive($case, ConsentPurpose::Care, ConsentStatus::Granted);

    expect($conditions->careMailAllowed($case))->toBeTrue();
});

it('never drafts a selling mail without opt-in, even in an opt-out studio', function () {
    app(UpdateStudioSetting::class)('care_mail_basis', 'opt_out');
    $case = consentCase();

    $run = consentRun($case, ['sales' => true]);
    $this->travel(1441)->minutes();
    app(TickWorkflowRuns::class)();

    expect(WorkflowDraft::count())->toBe(0)
        ->and($run->logs()->where('node_id', 'mail')->sole())
        ->result->toBe(WorkflowStepResult::Skipped)
        ->reason_code->toBe(WorkflowReason::NoConsent->value);

    consentGive($case, ConsentPurpose::Sales, ConsentStatus::Granted);
    $second = consentRun($case, ['sales' => true]);
    $this->travel(1441)->minutes();
    app(TickWorkflowRuns::class)();

    expect(WorkflowDraft::where('workflow_run_id', $second->id)->count())->toBe(1);
    Notification::assertNothingSentTo($case->primaryContact());
});

it('unsubscribes in one post, stores the objection and stops the yearly runs at once', function () {
    $case = consentCase();
    $contact = $case->primaryContact();
    $yearly = consentRun($case, [], ['kind' => 'yearly', 'anchor' => 'wedding_date', 'filters' => []]);
    $other = consentRun($case, []);

    useSurface('portal');
    $this->post("/abmelden/{$contact->public_id}")->assertRedirect("/abmelden/{$contact->public_id}");
    $this->post("/abmelden/{$contact->public_id}")->assertRedirect();

    expect($contact->consents()->count())->toBe(2)
        ->and($contact->consent(ConsentPurpose::Care))
        ->status->toBe(ConsentStatus::Objected)
        ->source->toBe(ConsentSource::UnsubscribeLink)
        ->recorded_at->not->toBeNull()
        ->and($yearly->refresh()->status)->toBe(WorkflowRunStatus::Stopped)
        ->and($yearly->logs()->sole())
        ->result->toBe(WorkflowStepResult::Stopped)
        ->reason_text->toBe('Abgemeldet')
        ->and($other->refresh()->status)->toBe(WorkflowRunStatus::Waiting);
});

it('puts each recipient their own unsubscribe link where the text asks for it, else at the end', function () {
    $contact = Contact::factory()->create();
    $link = config('portal.url')."/abmelden/{$contact->public_id}";

    $inline = (new AutomationReminder('Alles Liebe', "alles Liebe.\n\n{Abmelde-Link}\n\nViele Grüße"))->toMail($contact)->render();
    $appended = (new AutomationReminder('Dein Angebot', 'gilt noch drei Tage.'))->toMail($contact)->render();

    expect((string) $inline)->toContain($link)->not->toContain('{Abmelde-Link}')
        ->and((string) $appended)->toContain($link);
});

it('fills the objection notice and keeps the unsubscribe token for the mail', function () {
    $case = consentCase();
    app(UpdateStudioSetting::class)('care_mail_notice', 'Eigener Hinweis.');

    [$text, $missing] = app(WorkflowPlaceholders::class)->fill("{Widerspruchshinweis}\n\n{Abmelde-Link}", $case, $case->primaryContact());

    expect($text)->toBe("Eigener Hinweis.\n\n{Abmelde-Link}")->and($missing)->toBe([]);
});

it('lets the owner choose the basis and word the notice', function () {
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')
        ->patch('/einstellungen/workflows/pflege-mails', ['basis' => 'opt_out', 'notice' => 'Eigener Hinweis.'])
        ->assertRedirect();

    expect(StudioSettings::current())
        ->care_mail_basis->toBe('opt_out')
        ->careMailNotice()->toBe('Eigener Hinweis.');

    $this->actingAs(staffMember(StaffRole::Manager), 'staff')
        ->patch('/einstellungen/workflows/pflege-mails', ['basis' => 'opt_in'])
        ->assertNotFound();
});

it('keeps the unchanged standard notice unset so it follows the register', function () {
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch('/einstellungen/workflows/pflege-mails', ['basis' => 'opt_in', 'notice' => StudioSettings::current()->careMailNotice()]);

    expect(StudioSettings::current()->care_mail_notice)->toBeNull();
});

it('drops the cached settings row once migrations ran', function () {
    StudioSettings::current();
    StudioSettings::query()->update(['short_notice_days' => 30]);

    event(new MigrationsEnded('up'));

    expect(StudioSettings::current()->short_notice_days)->toBe(30);
});

it('records a consent the studio enters on the contact', function () {
    $contact = Contact::factory()->create();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post("/kontakte/{$contact->public_id}/einwilligungen", ['purpose' => 'sales', 'status' => 'granted'])
        ->assertRedirect();

    expect($contact->consent(ConsentPurpose::Sales))
        ->status->toBe(ConsentStatus::Granted)
        ->source->toBe(ConsentSource::Studio);
});

it('serves the notice to the inquiry form and stores the opt-in it collects', function () {
    useSurface(Surface::API);
    RateLimiter::clear('inquiry:email:'.sha1('lena@example.test'));
    RateLimiter::clear('inquiry:ip:'.sha1('127.0.0.1'));

    $this->getJson('/api/anfragen/hinweis')->assertOk()->assertExactJson([
        'hinweis' => StudioSettings::defaultCareMailNotice(StudioSettings::current()->client_register),
        'einwilligung' => true,
    ]);

    $this->postJson('/api/anfragen', [
        'contact_name' => 'Lena Meier',
        'contact_email' => 'lena@example.test',
        'type' => 'wedding',
        'consent' => true,
        'care_mails' => true,
        'elapsed' => 30,
    ])->assertStatus(202);

    expect(Contact::where('email', 'lena@example.test')->sole()->consent(ConsentPurpose::Care))
        ->status->toBe(ConsentStatus::Granted)
        ->source->toBe(ConsentSource::InquiryForm);
});

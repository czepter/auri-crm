<?php

use App\Automation\Enums\WorkflowReason;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowVersion;
use App\Automation\Notifications\AutomationReminder;
use App\Crm\Actions\RemoveCaseContact;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadOutcome;
use App\Crm\Enums\LeadStage;
use App\Crm\Enums\StagePipeline;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Crm\Models\Stage;
use App\Crm\Support\CrmVocabulary;
use App\Documents\Actions\SeedStarterTemplates;
use App\Engagement\Actions\StartThread;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
use App\Engagement\Notifications\StaffReplyPosted;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Enums\WorkflowEventType;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\WorkflowEvent;
use App\Notifications\NotificationService;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Mcp\Request as McpRequest;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Cache::store('redis')->flush();
    $this->staff = staffMember(StaffRole::Admin);
});

/** @return array{0: ClientCase, 1: Lead, 2: Contact} */
function openInquiry(LeadStage $stage = LeadStage::New, ?string $email = null, ?string $date = '2027-06-12'): array
{
    $case = ClientCase::factory()->create(['name' => 'Hochzeit Charlotte & Paul']);
    $contact = Contact::factory()->create(['name' => 'Charlotte Vehse', 'email' => $email ?? fake()->unique()->safeEmail()]);
    $case->attachContact($contact, CaseContactRole::Primary);
    $lead = Lead::factory()->for($case, 'case')->atStage($stage, daysAgo: 10)->create([
        'inquiry_text' => 'Wir heiraten am 12.06.2027 auf Gut Basthorst.',
    ]);
    if ($date !== null) {
        Shoot::factory()->primary()->for($case, 'case')->on($date)->create();
    }

    return [$case, $lead, $contact];
}

it('opens a thread, sends the reply with custom subject, and advances a new inquiry', function () {
    [$case, $lead, $contact] = openInquiry();

    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Euer 12.06. ist noch frei',
            'body' => 'Liebe Charlotte, euer Tag ist noch frei.',
            'send_token' => 'tok-1',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect("/anfragen/{$case->public_id}");

    $thread = Thread::query()->where('case_id', $case->id)->sole();
    $message = Message::query()->where('thread_id', $thread->id)->sole();

    expect($thread->subject)->toBe('Euer 12.06. ist noch frei')
        ->and($message->author_id)->toBe($this->staff->id)
        ->and($message->subject)->toBe('Euer 12.06. ist noch frei')
        ->and($message->body)->toBe('Liebe Charlotte, euer Tag ist noch frei.')
        ->and($message->delivery_state)->toBe('sent')
        ->and($message->email_message_id)->not->toBeNull()
        ->and($lead->fresh()->stage->key)->toBe(LeadStage::Contacted->value)
        ->and(WorkflowEvent::query()->where('case_id', $case->id)->where('type', WorkflowEventType::StudioReplied)->exists())->toBeTrue()
        ->and(AuditLog::query()->where('event', 'lead.stage_changed')->where('subject', $case->public_id)->exists())->toBeTrue();

    Notification::assertSentTo($contact, StaffReplyPosted::class, function (StaffReplyPosted $notification) use ($contact) {
        return $notification->toMail($contact)->subject === 'Euer 12.06. ist noch frei';
    });
});

it('appends to an existing thread instead of creating a second one and keeps the custom subject', function () {
    [$case, $lead, $contact] = openInquiry();
    $existing = app(StartThread::class)($case, $contact, 'Erste Frage', 'Habt ihr am 12.06. Zeit?');
    $existing->messages()->first()->forceFill(['email_message_id' => '<client-1@example.test>'])->save();

    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Rückmeldung zu eurem Termin',
            'body' => 'Ja, der 12.06. ist frei.',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect("/anfragen/{$case->public_id}");

    expect(Thread::query()->where('case_id', $case->id)->count())->toBe(1);

    $reply = $existing->messages()->whereNotNull('author_id')->sole();
    expect($reply->subject)->toBe('Rückmeldung zu eurem Termin')
        ->and($reply->delivery_state)->toBe('sent')
        ->and($lead->fresh()->stage->key)->toBe(LeadStage::Contacted->value);

    Notification::assertSentTo($contact, StaffReplyPosted::class, function (StaffReplyPosted $notification) use ($contact) {
        return $notification->toMail($contact)->subject === 'Rückmeldung zu eurem Termin';
    });
});

it('leaves lead stage unchanged, writes nothing, keeps form input, and releases send_token when delivery fails', function () {
    [$case, $lead, $contact] = openInquiry();
    $enteredAt = $lead->stage_entered_at;

    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->once()
        ->andThrow(new RuntimeException('SMTP connection refused'));

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Euer Termin',
            'body' => 'Wichtiger Antworttext der bleiben muss.',
            'send_token' => 'retry-tok-1',
        ])
        ->assertRedirect("/anfragen/{$case->public_id}")
        ->assertSessionHasErrors('mail')
        ->assertSessionHasInput('subject', 'Euer Termin')
        ->assertSessionHasInput('body', 'Wichtiger Antworttext der bleiben muss.');

    expect(Thread::query()->where('case_id', $case->id)->count())->toBe(0)
        ->and(Message::count())->toBe(0)
        ->and($lead->fresh()->stage->key)->toBe(LeadStage::New->value)
        ->and($lead->fresh()->stage_entered_at->equalTo($enteredAt))->toBeTrue()
        ->and(WorkflowEvent::query()->where('case_id', $case->id)->where('type', WorkflowEventType::StudioReplied)->exists())->toBeFalse();

    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->once();

    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Euer Termin',
            'body' => 'Wichtiger Antworttext der bleiben muss.',
            'send_token' => 'retry-tok-1',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect("/anfragen/{$case->public_id}");

    expect(Message::count())->toBe(1)
        ->and($lead->fresh()->stage->key)->toBe(LeadStage::Contacted->value);
});

it('redirects to quote creation when then=create_quote is requested', function () {
    [$case, $lead, $contact] = openInquiry();

    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Euer Termin',
            'body' => 'Ich schicke euch gleich ein Angebot.',
            'then' => 'create_quote',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect("/angebote/neu?projekt={$case->public_id}");

    Notification::assertSentToTimes($contact, StaffReplyPosted::class, 1);
    expect($lead->fresh()->stage->key)->toBe(LeadStage::Contacted->value);
});

it('sends only one mail when the same send_token is submitted twice (double-click)', function () {
    [$case, , $contact] = openInquiry();

    $payload = [
        'subject' => 'Euer Termin',
        'body' => 'Einmal senden reicht.',
        'send_token' => 'double-click-uuid',
    ];

    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect("/anfragen/{$case->public_id}");

    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect("/anfragen/{$case->public_id}");

    Notification::assertSentToTimes($contact, StaffReplyPosted::class, 1);
    expect(Thread::query()->where('case_id', $case->id)->count())->toBe(1)
        ->and(Message::count())->toBe(1);
});

it('rejects a stale second tab whose expected_latest_message_id no longer matches', function () {
    [$case, , $contact] = openInquiry();

    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Antwort aus Tab 1',
            'body' => 'Erste Antwort.',
            'send_token' => 'tab-1-token',
            'expected_latest_message_id' => null,
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Antwort aus Tab 2',
            'body' => 'Zweite Antwort darf nicht raus.',
            'send_token' => 'tab-2-token',
            'expected_latest_message_id' => null,
        ])
        ->assertRedirect("/anfragen/{$case->public_id}")
        ->assertSessionHasErrors('reply')
        ->assertSessionHasInput('body', 'Zweite Antwort darf nicht raus.');

    Notification::assertSentToTimes($contact, StaffReplyPosted::class, 1);
    expect(Message::count())->toBe(1);
});

it('refuses replying from a stale tab once another tab closed or booked the inquiry', function (string $state) {
    [$case, $lead, $contact] = openInquiry();

    if ($state === 'closed') {
        $case->forceFill(['closed_at' => now(), 'close_outcome' => LeadOutcome::Declined, 'close_reason' => 'Belegt'])->save();
    } else {
        markBooked($case);
    }

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Zu spät',
            'body' => 'Text bleibt erhalten.',
            'send_token' => 'stale-tab-token',
        ])
        ->assertRedirect("/anfragen/{$case->public_id}")
        ->assertSessionHasErrors('reply')
        ->assertSessionHasInput('body', 'Text bleibt erhalten.');

    Notification::assertNothingSent();
    expect(Message::count())->toBe(0)
        ->and($lead->fresh()->stage->key)->toBe(LeadStage::New->value);
})->with(['closed', 'booked']);

it('refuses replying when there is no mailable recipient, client mail is disabled, or merge fields remain unresolved', function (Closure $arrange, array $override, string $errorKey) {
    [$case, $lead, $contact] = openInquiry();
    $arrange($case, $contact);

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Euer Termin',
            'body' => 'Hallo Charlotte.',
            ...$override,
        ])
        ->assertSessionHasErrors($errorKey);

    Notification::assertNothingSent();
    expect(Thread::count())->toBe(0)
        ->and(Message::count())->toBe(0)
        ->and($lead->fresh()->stage->key)->toBe(LeadStage::New->value);
})->with([
    'missing email' => [fn ($case, $contact) => $contact->update(['email' => null]), [], 'recipient'],
    'client mail off' => [fn () => app(UpdateStudioSetting::class)('mail_clients_enabled', false), [], 'recipient'],
    'unresolved body placeholder' => [fn () => null, ['body' => 'Hallo {{ contact.name }}'], 'body'],
    'unresolved subject placeholder' => [fn () => null, ['subject' => 'Termin {{ shoot.date }}'], 'subject'],
]);

it('does not jump past quote_sent when a studio removed every intermediate stage between entry and quote_sent', function () {
    [$case, $lead, $contact] = openInquiry();
    Stage::query()->pipeline(StagePipeline::Lead)
        ->where('key', LeadStage::Contacted->value)
        ->update(['is_active' => false]);
    app(CrmVocabulary::class)->forget();

    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Euer Termin',
            'body' => 'Hallo Charlotte.',
        ])
        ->assertSessionHasNoErrors();

    Notification::assertSentToTimes($contact, StaffReplyPosted::class, 1);
    expect($lead->fresh()->stage->key)->toBe(LeadStage::New->value);
});

it('enforces authorization and tenant isolation on admin inquiry replies', function () {
    [$case, , $contact] = openInquiry();

    $reader = staffMember(StaffRole::Reader);
    $this->actingAs($reader, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", ['subject' => 'Hi', 'body' => 'Text'])
        ->assertForbidden();

    $uncrewed = staffMember(StaffRole::Contributor);
    $this->actingAs($uncrewed, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", ['subject' => 'Hi', 'body' => 'Text'])
        ->assertForbidden();

    [$foreignCase] = openInquiry();
    DB::table('cases')->where('id', $foreignCase->id)->update(['tenant_id' => '00000000-0000-4000-8000-00000000dead']);

    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$foreignCase->public_id}/antworten", ['subject' => 'Hi', 'body' => 'Text'])
        ->assertNotFound();

    // Same authorization and tenant isolation on then=decline.
    $this->actingAs($reader, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", ['subject' => 'Hi', 'body' => 'Text', 'then' => 'decline'])
        ->assertForbidden();

    $this->actingAs($uncrewed, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", ['subject' => 'Hi', 'body' => 'Text', 'then' => 'decline'])
        ->assertForbidden();

    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$foreignCase->public_id}/antworten", ['subject' => 'Hi', 'body' => 'Text', 'then' => 'decline'])
        ->assertNotFound();

    Notification::assertNothingSent();
    expect(Message::count())->toBe(0)
        ->and($case->fresh()->isClosed())->toBeFalse()
        ->and($foreignCase->fresh()->isClosed())->toBeFalse();
});

it('exposes resolved inquiry mail templates, replyToken, and replyBlocker on LeadCaseController::show', function () {
    StudioSettings::current()->update(['client_register' => 'informal']);
    app(SeedStarterTemplates::class)(['mail-inquiry-available', 'mail-inquiry-pricing', 'mail-inquiry-booked'], $this->staff, 'informal');
    [$case, , $contact] = openInquiry();

    $props = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    $names = collect($props['mailTemplates'])->pluck('name')->all();

    expect($props['replyToken'])->toBeString()->not->toBeEmpty()
        ->and($props['replyBlocker'])->toBeNull()
        ->and($props['lead']['waitingDays'])->toBe(10)
        ->and($names)->toContain('Zusage mit Kennenlernen', 'Preisrahmen', 'Termin vergeben');

    $available = collect($props['mailTemplates'])->firstWhere('name', 'Zusage mit Kennenlernen');
    expect($available['subject'])->toContain('12.06.2027')
        ->and($available['body'])->toContain('Charlotte Vehse')
        ->and($available['body'])->not->toContain('{{');

    $contact->update(['email' => null]);
    $blocked = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($blocked['replyBlocker'])->toBe(__('crm.noEmail', ['name' => 'Charlotte Vehse']));
});

it('supports inquiry replies over API and MCP with idempotency, staff-actor guard, failure rollback, and tenant isolation', function () {
    [$case, $lead, $contact] = openInquiry();
    useSurface(Surface::API);

    // Bare machine ApiToken has no staff actor -> 422.
    $machine = ApiToken::factory()->withScopes(Capability::ManageMessages, Capability::ManageLeads)->create();
    $this->withHeader('Authorization', 'Bearer '.bearerToken($machine))
        ->withHeader('Idempotency-Key', 'machine-reply-1')
        ->postJson("/api/cases/{$case->public_id}/lead/reply", [
            'subject' => 'Euer Termin',
            'body' => 'Antworttext',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('actor');

    // Missing scope -> 403.
    Auth::forgetGuards();
    $wrongScope = 'Bearer '.$this->staff->createToken('mcp', [Capability::ManageLeads->value])->plainTextToken;
    $this->withHeader('Authorization', $wrongScope)
        ->withHeader('Idempotency-Key', 'scope-reply-1')
        ->postJson("/api/cases/{$case->public_id}/lead/reply", [
            'subject' => 'Euer Termin',
            'body' => 'Antworttext',
        ])
        ->assertForbidden();

    // Uncrewed contributor OAuth token -> 403.
    Auth::forgetGuards();
    $contributor = staffMember(StaffRole::Contributor);
    $contributorBearer = 'Bearer '.$contributor->createToken('mcp', [Capability::ManageMessages->value, Capability::ManageLeads->value])->plainTextToken;
    $this->withHeader('Authorization', $contributorBearer)
        ->withHeader('Idempotency-Key', 'crew-reply-1')
        ->postJson("/api/cases/{$case->public_id}/lead/reply", [
            'subject' => 'Euer Termin',
            'body' => 'Antworttext',
        ])
        ->assertForbidden();

    // Foreign tenant -> 404.
    Auth::forgetGuards();
    [$foreignCase] = openInquiry();
    DB::table('cases')->where('id', $foreignCase->id)->update(['tenant_id' => '00000000-0000-4000-8000-00000000dead']);
    $staffBearer = 'Bearer '.$this->staff->createToken('mcp', [Capability::ManageMessages->value, Capability::ManageLeads->value])->plainTextToken;
    $this->withHeader('Authorization', $staffBearer)
        ->withHeader('Idempotency-Key', 'foreign-reply-1')
        ->postJson("/api/cases/{$foreignCase->public_id}/lead/reply", [
            'subject' => 'Euer Termin',
            'body' => 'Antworttext',
        ])
        ->assertNotFound();

    // Transport failure returns 502, rolls back DB, and frees Idempotency-Key for retry.
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->once()
        ->andThrow(new RuntimeException('SMTP down'));

    $this->withHeader('Authorization', $staffBearer)
        ->withHeader('Idempotency-Key', 'api-reply-1')
        ->postJson("/api/cases/{$case->public_id}/lead/reply", [
            'subject' => 'Euer Termin',
            'body' => 'Hallo Charlotte.',
        ])
        ->assertStatus(502);

    expect(Message::count())->toBe(0)
        ->and($lead->fresh()->stage->key)->toBe(LeadStage::New->value);

    // Retry with same Idempotency-Key succeeds and replays cleanly on a duplicate call.
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->once();

    $first = $this->withHeader('Authorization', $staffBearer)
        ->withHeader('Idempotency-Key', 'api-reply-1')
        ->postJson("/api/cases/{$case->public_id}/lead/reply", [
            'subject' => 'Euer Termin',
            'body' => 'Hallo Charlotte.',
        ])
        ->assertCreated();

    $replay = $this->withHeader('Authorization', $staffBearer)
        ->withHeader('Idempotency-Key', 'api-reply-1')
        ->postJson("/api/cases/{$case->public_id}/lead/reply", [
            'subject' => 'Euer Termin',
            'body' => 'Hallo Charlotte.',
        ])
        ->assertCreated();

    expect($replay->json())->toEqual($first->json())
        ->and($first->json('stage'))->toBe(LeadStage::Contacted->value)
        ->and(integerIdPaths($first->json()))->toBe([])
        ->and(Message::count())->toBe(1);

    // MCP tool reply_inquiry works via staff OAuth bearer without leaking integer IDs.
    [$mcpCase, $mcpLead] = openInquiry();
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->once();
    request()->headers->set('Authorization', $staffBearer);

    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'reply_inquiry'));
    $result = app()->call([$tool, 'handle'], ['request' => new McpRequest([
        'case' => $mcpCase->public_id,
        'subject' => 'MCP Betreff',
        'body' => 'Hallo per MCP.',
    ])]);

    $payload = json_decode((string) $result->content(), true);
    expect($payload['stage'])->toBe(LeadStage::Contacted->value)
        ->and(integerIdPaths($payload))->toBe([])
        ->and($mcpLead->fresh()->stage->key)->toBe(LeadStage::Contacted->value);
});

it('closes the inquiry as declined only when then=decline is explicitly sent, keeping stage for funnel metrics and cancelling shoots', function () {
    [$case, $lead, $contact] = openInquiry();

    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Euer Wunschtermin am 12.06.2027',
            'body' => 'Am 12.06.2027 sind wir leider schon vergeben.',
            'send_token' => 'decline-tok-1',
            'then' => 'decline',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect("/anfragen/{$case->public_id}");

    $case->refresh();
    $lead->refresh();

    expect($case->isClosed())->toBeTrue()
        ->and($case->close_outcome)->toBe(LeadOutcome::Declined)
        ->and($case->close_reason)->toBe('Termin vergeben')
        ->and($lead->stage->key)->toBe(LeadStage::New->value)
        ->and($case->shoots()->uncancelled()->count())->toBe(0)
        ->and(Message::count())->toBe(1);

    Notification::assertSentToTimes($contact, StaffReplyPosted::class, 1);
});

it('does not silently close an inquiry when sending decline wording without then=decline', function () {
    [$case, $lead, $contact] = openInquiry();

    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Termin vergeben',
            'body' => 'Am 12.06.2027 sind wir leider schon vergeben.',
            'send_token' => 'no-silent-close-tok',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect("/anfragen/{$case->public_id}");

    expect($case->fresh()->isClosed())->toBeFalse()
        ->and($lead->fresh()->stage->key)->toBe(LeadStage::Contacted->value);
    Notification::assertSentToTimes($contact, StaffReplyPosted::class, 1);
});

it('keeps the inquiry open and preserves text when delivery fails on then=decline, and deduplicates double-click on then=decline', function () {
    [$case, $lead, $contact] = openInquiry();

    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->once()
        ->andThrow(new RuntimeException('SMTP unavailable'));

    $payload = [
        'subject' => 'Euer Wunschtermin am 12.06.2027',
        'body' => 'Absagetext bleibt erhalten.',
        'send_token' => 'decline-retry-tok',
        'then' => 'decline',
    ];

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", $payload)
        ->assertRedirect("/anfragen/{$case->public_id}")
        ->assertSessionHasErrors('mail')
        ->assertSessionHasInput('subject', $payload['subject'])
        ->assertSessionHasInput('body', $payload['body']);

    expect($case->fresh()->isClosed())->toBeFalse()
        ->and($case->shoots()->uncancelled()->count())->toBe(1)
        ->and(Message::count())->toBe(0);

    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->once();

    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect("/anfragen/{$case->public_id}");

    // Double-click with same send_token must not error or send twice.
    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect("/anfragen/{$case->public_id}");

    expect($case->fresh()->isClosed())->toBeTrue()
        ->and(Message::count())->toBe(1);
});

function makeOpenWorkflowDraft(ClientCase $case, Contact $contact, string $suffix): WorkflowDraft
{
    $definition = WorkflowDefinition::query()->create([
        'key' => 'anfrage-test-'.$suffix,
        'name' => 'Anfrage',
        'mode' => 'draft',
    ]);
    $version = WorkflowVersion::query()->create([
        'workflow_definition_id' => $definition->id,
        'version' => 1,
        'status' => 'published',
        'published_at' => now(),
        'graph' => [
            'schema_version' => 1,
            'nodes' => [
                [
                    'id' => 'eingang',
                    'type' => 'action',
                    'params' => [
                        'kind' => 'message',
                        'channel' => 'mail',
                        'subject' => 'Deine Anfrage',
                        'body' => 'Danke für deine Anfrage.',
                        'stop_on_reply' => false,
                    ],
                ],
            ],
        ],
    ]);
    $run = WorkflowRun::query()->create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'dedupe_key' => 'ev-'.$suffix,
        'status' => 'waiting',
        'current_node_id' => 'eingang',
    ]);

    return WorkflowDraft::query()->create([
        'workflow_run_id' => $run->id,
        'case_id' => $case->id,
        'node_id' => 'eingang',
        'effect_key' => 'eff-'.$suffix,
        'channel' => 'mail',
        'subject' => 'Deine Anfrage',
        'body' => 'Danke für deine Anfrage.',
        'contact_ids' => [$contact->id],
        'missing' => [],
        'status' => 'open',
    ]);
}

it('marks open workflow drafts of the same case stale on reply, decline, or close without deleting them, leaves other cases untouched, and blocks send until consciously reactivated', function (string $mode) {
    [$case, , $contact] = openInquiry();
    [$otherCase, , $otherContact] = openInquiry();

    $draft = makeOpenWorkflowDraft($case, $contact, $mode.'-a');
    $otherDraft = makeOpenWorkflowDraft($otherCase, $otherContact, $mode.'-b');

    if ($mode === 'close') {
        $this->actingAs($this->staff, 'staff')
            ->post("/anfragen/{$case->public_id}/schliessen", [
                'outcome' => LeadOutcome::Declined->value,
                'reason' => 'Termin vergeben',
            ])
            ->assertSessionHasNoErrors();
    } else {
        $this->actingAs($this->staff, 'staff')
            ->post("/anfragen/{$case->public_id}/antworten", [
                'subject' => 'Antwort',
                'body' => 'Hallo Charlotte.',
                ...($mode === 'decline' ? ['then' => 'decline'] : []),
            ])
            ->assertSessionHasNoErrors();
    }

    $fresh = WorkflowDraft::query()->find($draft->id);
    $otherFresh = WorkflowDraft::query()->find($otherDraft->id);
    $expectedReason = $mode === 'reply' ? WorkflowReason::StudioReplied : WorkflowReason::CaseClosed;

    expect($fresh)->not->toBeNull()
        ->and($fresh->status)->toBe('open')
        ->and($fresh->stale_at)->not->toBeNull()
        ->and($fresh->stale_reason)->toBe($expectedReason)
        ->and($otherFresh)->not->toBeNull()
        ->and($otherFresh->status)->toBe('open')
        ->and($otherFresh->stale_at)->toBeNull()
        ->and($otherFresh->stale_reason)->toBeNull();

    // Accidental send without conscious reactivation is blocked.
    $this->actingAs($this->staff, 'staff')
        ->post("/posteingang/workflow-entwuerfe/{$fresh->public_id}/senden", [
            'subject' => $fresh->subject,
            'body' => $fresh->body,
        ])
        ->assertSessionHasErrors('body');

    Notification::assertNotSentTo($contact, AutomationReminder::class);
    expect($fresh->fresh()->status)->toBe('open');

    // Conscious reactivation via renew clears stale_at and lets the user send deliberately.
    $this->actingAs($this->staff, 'staff')
        ->post("/posteingang/workflow-entwuerfe/{$fresh->public_id}/erneuern")
        ->assertSessionHasNoErrors();

    expect($fresh->fresh()->stale_at)->toBeNull()
        ->and($fresh->fresh()->stale_reason)->toBeNull();

    $this->actingAs($this->staff, 'staff')
        ->post("/posteingang/workflow-entwuerfe/{$fresh->public_id}/senden", [
            'subject' => $fresh->fresh()->subject,
            'body' => $fresh->fresh()->body,
        ])
        ->assertSessionHasNoErrors();

    Notification::assertSentToTimes($contact, AutomationReminder::class, 1);
    expect($fresh->fresh()->status)->toBe('sent');
})->with(['reply', 'decline', 'close']);

it('does not mark workflow drafts stale when inquiry reply mail delivery fails', function (string $mode) {
    [$case, , $contact] = openInquiry();
    $draft = makeOpenWorkflowDraft($case, $contact, 'fail-'.$mode);

    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->once()
        ->andThrow(new RuntimeException('SMTP refused'));

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Antwort',
            'body' => 'Hallo Charlotte.',
            ...($mode === 'decline' ? ['then' => 'decline'] : []),
        ])
        ->assertSessionHasErrors('mail');

    $fresh = $draft->fresh();
    expect($fresh->status)->toBe('open')
        ->and($fresh->stale_at)->toBeNull()
        ->and($fresh->stale_reason)->toBeNull();
})->with(['reply', 'decline']);

it('marks open workflow drafts of the same case stale when replying via API while leaving other cases untouched', function () {
    [$case, , $contact] = openInquiry();
    [$otherCase, , $otherContact] = openInquiry();

    $draft = makeOpenWorkflowDraft($case, $contact, 'api-a');
    $otherDraft = makeOpenWorkflowDraft($otherCase, $otherContact, 'api-b');

    useSurface(Surface::API);
    $staffBearer = 'Bearer '.$this->staff->createToken('mcp', [Capability::ManageMessages->value, Capability::ManageLeads->value])->plainTextToken;

    $this->withHeader('Authorization', $staffBearer)
        ->withHeader('Idempotency-Key', 'api-stale-draft-1')
        ->postJson("/api/cases/{$case->public_id}/lead/reply", [
            'subject' => 'API Antwort',
            'body' => 'Hallo Charlotte.',
        ])
        ->assertCreated();

    expect($draft->fresh()->status)->toBe('open')
        ->and($draft->fresh()->stale_at)->not->toBeNull()
        ->and($draft->fresh()->stale_reason)->toBe(WorkflowReason::StudioReplied)
        ->and($otherDraft->fresh()->stale_at)->toBeNull();
});

it('N-1: excludes removed contacts with open participant gaps and falls back to the new active primary contact', function () {
    [$case, , $oldPrimary] = openInquiry(email: 'old@example.test');
    $partner = Contact::factory()->create(['name' => 'Paul Vehse', 'email' => 'paul@example.test']);
    $case->attachContact($partner, CaseContactRole::Partner);

    // Start thread with both contacts, then remove $partner -> only $oldPrimary receives reply.
    $thread = app(StartThread::class)($case, $oldPrimary, 'Erste Frage', 'Hallo');
    $thread->participants()->firstOrCreate(['contact_id' => $partner->id]);
    app(RemoveCaseContact::class)($case, $partner);

    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Antwort 1',
            'body' => 'Nur für aktive Kontakte.',
        ])
        ->assertSessionHasNoErrors();

    Notification::assertSentTo($oldPrimary, StaffReplyPosted::class);
    Notification::assertNotSentTo($partner, StaffReplyPosted::class);

    // Now attach a new primary and remove $oldPrimary -> thread has ONLY inactive participants.
    Notification::fake();
    $newPrimary = Contact::factory()->create(['name' => 'Neue Hauptperson', 'email' => 'neu@example.test']);
    $case->attachContact($newPrimary, CaseContactRole::Partner);
    app(RemoveCaseContact::class)($case, $oldPrimary);
    $case->setContactRole($newPrimary, CaseContactRole::Primary->value);

    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Antwort 2',
            'body' => 'Muss an neue Hauptperson gehen.',
        ])
        ->assertSessionHasNoErrors();

    Notification::assertSentTo($newPrimary, StaffReplyPosted::class);
    Notification::assertNotSentTo($oldPrimary, StaffReplyPosted::class);
    Notification::assertNotSentTo($partner, StaffReplyPosted::class);
});

it('N-1: delivers outside the database transaction so partial failure keeps the message and already-sent deep link intact', function () {
    [$case, , $first] = openInquiry(email: 'first@example.test');
    $second = Contact::factory()->create(['name' => 'Paul Vehse', 'email' => 'second@example.test']);
    $case->attachContact($second, CaseContactRole::Partner);

    $calls = 0;
    $txLevelsDuringSend = [];

    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->twice()
        ->andReturnUsing(function () use (&$calls, &$txLevelsDuringSend) {
            $calls++;
            $txLevelsDuringSend[] = DB::transactionLevel();
            if ($calls === 2) {
                throw new RuntimeException('SMTP refused second recipient');
            }
        });

    $txBefore = DB::transactionLevel();

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Teilversand',
            'body' => 'Antwort an beide.',
            'send_token' => 'partial-tok-1',
        ])
        ->assertRedirect("/anfragen/{$case->public_id}")
        ->assertSessionHasErrors('mail');

    // sendNow ran outside ReplyToInquiry's own DB::transaction (same transaction level as test harness).
    expect($txLevelsDuringSend)->toBe([$txBefore, $txBefore]);

    // First recipient received the mail, so message and their deep link must survive (not rolled back).
    $message = Message::query()->sole();
    expect($message->delivery_state)->toBe('failed')
        ->and(ClientDeepLink::query()->where('contact_id', $first->id)->exists())->toBeTrue();
});

it('N-1: retries partial delivery only to failed recipients without double-sending to already-delivered contacts', function () {
    [$case, , $first] = openInquiry(email: 'first@example.test');
    $second = Contact::factory()->create(['name' => 'Paul Vehse', 'email' => 'second@example.test']);
    $case->attachContact($second, CaseContactRole::Partner);

    $sentIds = [];
    $failedOnce = false;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$sentIds, &$failedOnce, $second) {
            if ($contact->id === $second->id && ! $failedOnce) {
                $failedOnce = true;
                throw new RuntimeException('SMTP refused second recipient');
            }
            $sentIds[] = $contact->id;
        });

    // Attempt 1: first succeeds, second fails.
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Teilversand',
            'body' => 'Antwort an beide.',
            'send_token' => 'partial-retry-1',
            'expected_latest_message_id' => '',
        ])
        ->assertRedirect("/anfragen/{$case->public_id}")
        ->assertSessionHasErrors('mail');

    $message = Message::query()->sole();
    expect($sentIds)->toBe([$first->id])
        ->and($message->delivery_state)->toBe('failed');

    // Attempt 2 (Web retry after reload with new replyToken and updated latestMessageId): must only deliver to $second.
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Teilversand',
            'body' => 'Antwort an beide.',
            'send_token' => 'partial-retry-2',
            'expected_latest_message_id' => $message->public_id,
        ])
        ->assertRedirect("/anfragen/{$case->public_id}")
        ->assertSessionHasNoErrors();

    expect($sentIds)->toBe([$first->id, $second->id])
        ->and(Message::count())->toBe(1)
        ->and($message->fresh()->delivery_state)->toBe('sent');
});

it('N-1: keeps inquiry open on partial decline failure so retry reaches the failed recipient and then closes the inquiry', function () {
    [$case, , $first] = openInquiry(email: 'first@example.test');
    $second = Contact::factory()->create(['name' => 'Paul Vehse', 'email' => 'second@example.test']);
    $case->attachContact($second, CaseContactRole::Partner);

    $sentIds = [];
    $failedOnce = false;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$sentIds, &$failedOnce, $second) {
            if ($contact->id === $second->id && ! $failedOnce) {
                $failedOnce = true;
                throw new RuntimeException('SMTP refused second recipient');
            }
            $sentIds[] = $contact->id;
        });

    $payload = [
        'subject' => 'Absage Wunschtermin',
        'body' => 'Leider sind wir an eurem Datum schon gebucht.',
        'send_token' => 'decline-partial-tok',
        'expected_latest_message_id' => '',
        'then' => 'decline',
    ];

    // Attempt 1: first receives decline, second fails -> inquiry MUST remain open for retry.
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", $payload)
        ->assertRedirect("/anfragen/{$case->public_id}")
        ->assertSessionHasErrors('mail');

    expect($case->fresh()->isClosed())->toBeFalse()
        ->and($sentIds)->toBe([$first->id]);

    // Attempt 2 (same send_token + original expected_latest_message_id as in Uebersicht/API retry): delivers only to second and closes case.
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", $payload)
        ->assertRedirect("/anfragen/{$case->public_id}")
        ->assertSessionHasNoErrors();

    expect($case->fresh()->isClosed())->toBeTrue()
        ->and($sentIds)->toBe([$first->id, $second->id])
        ->and(Message::count())->toBe(1)
        ->and(Message::query()->sole()->delivery_state)->toBe('sent');
});

it('N-1 (#6): keeps message invisible during SMTP delivery and preserves newly created thread if a concurrent message arrives before total failure', function () {
    [$case, , $contact] = openInquiry(email: 'client@example.test');
    $visibleDuringSend = null;

    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->once()
        ->andReturnUsing(function () use ($case, $contact, &$visibleDuringSend) {
            $thread = $case->latestThread()->firstOrFail();
            $participant = $thread->participants()->where('contact_id', $contact->id)->firstOrFail();
            $visibleDuringSend = Message::query()->visibleToParticipant($participant)->count();
            Message::factory()->for($thread)->for($contact)->create(['body' => 'Gleichzeitige Antwort']);
            throw new RuntimeException('SMTP down');
        });

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Antwort',
            'body' => 'Geht nicht raus.',
            'send_token' => 'concurrent-fail-tok',
        ])
        ->assertRedirect("/anfragen/{$case->public_id}")
        ->assertSessionHasErrors('mail');

    expect($visibleDuringSend)->toBe(0)
        ->and($case->latestThread()->exists())->toBeTrue()
        ->and(Message::query()->pluck('body')->all())->toBe(['Gleichzeitige Antwort']);
});

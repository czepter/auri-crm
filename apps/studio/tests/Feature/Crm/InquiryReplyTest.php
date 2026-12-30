<?php

use App\Automation\Enums\WorkflowReason;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowVersion;
use App\Automation\Notifications\AutomationReminder;
use App\Crm\Actions\RemoveCaseContact;
use App\Crm\Actions\SetPrimaryContact;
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
use App\Engagement\Actions\AttachThreadToCase;
use App\Engagement\Actions\IngestInboundMessage;
use App\Engagement\Actions\PostMessage;
use App\Engagement\Actions\ReplyToInquiry;
use App\Engagement\Actions\StartThread;
use App\Engagement\Data\MessageData;
use App\Engagement\Enums\InboundMessageState;
use App\Engagement\Models\InboundMessage;
use App\Engagement\Models\Message;
use App\Engagement\Models\MessageDelivery;
use App\Engagement\Models\Thread;
use App\Engagement\Notifications\StaffReplyPosted;
use App\Engagement\Support\InboundAddress;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Enums\WorkflowEventType;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Media\Enums\ZipBuildStatus;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\WorkflowEvent;
use App\Notifications\NotificationService;
use App\Privacy\Actions\ExportContactDsgvoData;
use App\Privacy\Actions\PackStudioExport;
use App\Privacy\Models\StudioExport;
use App\Settings\Actions\UpdateStudioSetting;
use App\Settings\Enums\StudioExportKind;
use App\Support\Surface;
use Aws\S3\S3Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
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

    // Redirect back to Leads/Show after mail error preserves replyToken for retry; a fresh GET gets a new UUID.
    $retryProps = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    expect($retryProps['replyToken'])->toBe('partial-retry-1');

    $freshProps = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    expect($freshProps['replyToken'])->not->toBe('partial-retry-1');

    // Attempt 2 (Web retry with the preserved send_token): must only deliver to $second.
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Teilversand',
            'body' => 'Antwort an beide.',
            'send_token' => 'partial-retry-1',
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

it('N-1 (crash before any delivery): keeps unsent message invisible in portal and DSGVO even after 10 min, never marks it scheduled, and does not swallow retry with same send_token', function () {
    [$case, , $first] = openInquiry(email: 'first@example.test');
    $second = Contact::factory()->create(['name' => 'Paul Vehse', 'email' => 'second@example.test']);
    $case->attachContact($second, CaseContactRole::Partner);
    $thread = app(StartThread::class)($case, $first, 'Hochzeit', 'Kundenfrage');
    $thread->participants()->firstOrCreate(['contact_id' => $second->id]);

    $sentIds = [];
    $crashed = false;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$sentIds, &$crashed) {
            if (! $crashed) {
                $crashed = true;
                Fiber::suspend();
            }
            $sentIds[] = $contact->id;
        });

    $crashedWorker = new Fiber(fn () => app(ReplyToInquiry::class)(
        $case,
        $this->staff,
        'Re: Hochzeit',
        'Unversendeter Text nach Absturz',
        'crash-same-tok',
    ));
    $crashedWorker->start();

    // 10 minutes pass after worker died between Tx1 and Tx2: unsent message must NEVER surface in portal, DSGVO, workState, or as scheduled.
    $this->travel(10)->minutes();

    $inFlight = Message::query()->whereNotNull('author_id')->sole();
    $participant = $thread->participants()->where('contact_id', $first->id)->sole();
    $visibleBodies = Message::query()->visibleToParticipant($participant)->pluck('body')->all();
    $dsgvoJson = json_encode((new ExportContactDsgvoData)($first), JSON_UNESCAPED_UNICODE);

    expect($visibleBodies)->toBe(['Kundenfrage'])
        ->and($dsgvoJson)->not->toContain('Unversendeter Text nach Absturz')
        ->and(MessageData::fromModel($inFlight->load('author'))->scheduledFor)->toBeNull()
        ->and($thread->fresh()->workState())->toBe('unbeantwortet');

    // Retry with the exact same send_token must NOT be swallowed; it must resume and deliver to both recipients.
    $delivered = app(ReplyToInquiry::class)(
        $case->fresh(),
        $this->staff,
        'Re: Hochzeit',
        'Unversendeter Text nach Absturz',
        'crash-same-tok',
    );

    expect($delivered)->not->toBeNull()
        ->and($delivered->id)->toBe($inFlight->id)
        ->and($delivered->fresh()->delivery_state)->toBe('sent')
        ->and($sentIds)->toBe([$first->id, $second->id])
        ->and(Message::query()->whereNotNull('author_id')->count())->toBe(1);
});

it('N-1 (crash mid-delivery & pre-Tx2): persists per-recipient delivery immediately so retry never double-sends after crash', function () {
    [$case, , $first] = openInquiry(email: 'first@example.test');
    $second = Contact::factory()->create(['name' => 'Paul Vehse', 'email' => 'second@example.test']);
    $case->attachContact($second, CaseContactRole::Partner);

    // Part A: worker delivers to $first, then crashes before $second is reached.
    $sentIds = [];
    $crashedOnSecond = false;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$sentIds, &$crashedOnSecond, $second) {
            if ($contact->id === $second->id && ! $crashedOnSecond) {
                $crashedOnSecond = true;
                Fiber::suspend();
            }
            $sentIds[] = $contact->id;
        });

    $crashedWorker = new Fiber(fn () => app(ReplyToInquiry::class)(
        $case,
        $this->staff,
        'Teil-Absturz',
        'Antwort an beide.',
        'mid-crash-tok',
    ));
    $crashedWorker->start();

    expect($sentIds)->toBe([$first->id]);

    // Even after Cache flush, retry with the same send_token must only deliver to $second.
    Cache::flush();

    $result = app(ReplyToInquiry::class)(
        $case->fresh(),
        $this->staff,
        'Teil-Absturz',
        'Antwort an beide.',
        'mid-crash-tok',
    );

    expect($result)->not->toBeNull()
        ->and($sentIds)->toBe([$first->id, $second->id])
        ->and(Message::count())->toBe(1)
        ->and($result->fresh()->delivery_state)->toBe('sent')
        ->and(WorkflowEvent::query()->where('case_id', $case->id)->where('type', WorkflowEventType::StudioReplied)->count())->toBe(1);

    // Part B: all recipients delivered, then Tx2 aborts before committing -> retry sends ZERO duplicate mails and finishes decline.
    [$case2, , $c1] = openInquiry(email: 'c1@example.test');
    $c2 = Contact::factory()->create(['name' => 'Klara', 'email' => 'c2@example.test']);
    $case2->attachContact($c2, CaseContactRole::Partner);

    $sentIds2 = [];
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$sentIds2) {
            $sentIds2[] = $contact->id;
        });

    $failTx2Once = true;
    WorkflowEvent::creating(function () use (&$failTx2Once) {
        if ($failTx2Once) {
            $failTx2Once = false;
            throw new RuntimeException('DB connection lost before Tx2');
        }
    });

    expect(fn () => app(ReplyToInquiry::class)(
        $case2,
        $this->staff,
        'Absage',
        'Leider vergeben.',
        'pre-tx2-tok',
        decline: true,
    ))->toThrow(RuntimeException::class, 'DB connection lost before Tx2');

    expect($sentIds2)->toBe([$c1->id, $c2->id])
        ->and($case2->fresh()->isClosed())->toBeFalse();

    Cache::flush();

    $finished = app(ReplyToInquiry::class)(
        $case2->fresh(),
        $this->staff,
        'Absage',
        'Leider vergeben.',
        'pre-tx2-tok',
        decline: true,
    );

    expect($finished)->not->toBeNull()
        ->and($sentIds2)->toBe([$c1->id, $c2->id])
        ->and(Message::query()->where('thread_id', $finished->thread_id)->count())->toBe(1)
        ->and($finished->fresh()->delivery_state)->toBe('sent')
        ->and($case2->fresh()->isClosed())->toBeTrue();
});

it('N-1 (partial failure retries): never double-sends after text edit, reload, client reply, or cache flush, and persists send_token deduplication without cache', function () {
    // 1. Retry after text edit + Cache flush + new send_token (reload): resumes same message, no duplicate to $first.
    [$case1, , $first1] = openInquiry(email: 'edit1@example.test');
    $second1 = Contact::factory()->create(['name' => 'Paul', 'email' => 'edit2@example.test']);
    $case1->attachContact($second1, CaseContactRole::Partner);

    $sent1 = [];
    $fail1 = true;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$sent1, &$fail1, $second1) {
            if ($contact->id === $second1->id && $fail1) {
                $fail1 = false;
                throw new RuntimeException('SMTP refused second');
            }
            $sent1[] = $contact->id;
        });

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case1->public_id}")
        ->post("/anfragen/{$case1->public_id}/antworten", [
            'subject' => 'Ursprünglicher Betreff',
            'body' => 'Ursprünglicher Text.',
            'send_token' => 'edit-tok-1',
        ])
        ->assertSessionHasErrors('mail');

    $failed1 = Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $case1->id))->sole();
    Cache::flush();

    // Editing text while reusing the partial-failure send_token must NOT silently discard the edit.
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case1->public_id}")
        ->post("/anfragen/{$case1->public_id}/antworten", [
            'subject' => 'Geänderter Betreff nach Korrektur',
            'body' => 'Geänderter Text im Editor.',
            'send_token' => 'edit-tok-1',
            'expected_latest_message_id' => $failed1->public_id,
        ])
        ->assertSessionHasErrors('reply');

    expect($sent1)->toBe([$first1->id])
        ->and($failed1->fresh()->delivery_state)->toBe('failed');

    // Retrying with the original text and same send_token finishes delivery to $second1 only.
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case1->public_id}")
        ->post("/anfragen/{$case1->public_id}/antworten", [
            'subject' => 'Ursprünglicher Betreff',
            'body' => 'Ursprünglicher Text.',
            'send_token' => 'edit-tok-1',
            'expected_latest_message_id' => $failed1->public_id,
        ])
        ->assertSessionHasNoErrors();

    expect($sent1)->toBe([$first1->id, $second1->id])
        ->and(Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $case1->id))->count())->toBe(1)
        ->and($failed1->fresh()->delivery_state)->toBe('sent');

    // Completed send_token deduplication must survive Cache::flush().
    Cache::flush();
    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case1->public_id}/antworten", [
            'subject' => 'Ursprünglicher Betreff',
            'body' => 'Ursprünglicher Text.',
            'send_token' => 'edit-tok-1',
        ])
        ->assertSessionHasNoErrors();
    expect($sent1)->toBe([$first1->id, $second1->id]);

    // 2. Retry after recipient 1 already replied in the meantime: stale tab rejected, reloaded tab resumes same failed message only to $second2.
    [$case2, , $first2] = openInquiry(email: 'reply1@example.test');
    $second2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'reply2@example.test']);
    $case2->attachContact($second2, CaseContactRole::Partner);

    $sent2 = [];
    $fail2 = true;
    $mock2 = $this->mock(NotificationService::class);
    $mock2->shouldReceive('send')->zeroOrMoreTimes();
    $mock2->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$sent2, &$fail2, $second2) {
            if ($contact->id === $second2->id && $fail2) {
                $fail2 = false;
                throw new RuntimeException('SMTP refused second');
            }
            $sent2[] = $contact->id;
        });

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case2->public_id}")
        ->post("/anfragen/{$case2->public_id}/antworten", [
            'subject' => 'Antwort vor Kundenrückmeldung',
            'body' => 'Hallo ihr zwei.',
            'send_token' => 'client-reply-tok-1',
        ])
        ->assertSessionHasErrors('mail');

    $thread2 = $case2->latestThread()->firstOrFail();
    $failed2 = Message::query()->where('thread_id', $thread2->id)->sole();
    $clientReply = app(PostMessage::class)($thread2, $first2, 'Danke, ich habe deine Mail schon bekommen!');

    Cache::flush();

    // Stale tab (still holding $failed2 as latest) is refused.
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case2->public_id}")
        ->post("/anfragen/{$case2->public_id}/antworten", [
            'subject' => 'Antwort vor Kundenrückmeldung',
            'body' => 'Hallo ihr zwei.',
            'send_token' => 'client-reply-tok-stale',
            'expected_latest_message_id' => $failed2->public_id,
        ])
        ->assertSessionHasErrors('reply');

    // Retry holding $clientReply as latest with the same send_token resumes $failed2 only for $second2.
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case2->public_id}")
        ->post("/anfragen/{$case2->public_id}/antworten", [
            'subject' => 'Antwort vor Kundenrückmeldung',
            'body' => 'Hallo ihr zwei.',
            'send_token' => 'client-reply-tok-1',
            'expected_latest_message_id' => $clientReply->public_id,
        ])
        ->assertSessionHasNoErrors();

    expect($sent2)->toBe([$first2->id, $second2->id])
        ->and(Message::query()->where('thread_id', $thread2->id)->whereNotNull('author_id')->count())->toBe(1)
        ->and($failed2->fresh()->delivery_state)->toBe('sent');
});

it('H1: treats a reply with a new send_token as a new message instead of resuming an earlier partial failure and never overwrites legacy failed messages without send_tokens', function () {
    // Part A: Day 1 partial failure -> Day 3 client reply -> Day 3 brand-new staff reply with a new send_token.
    [$case, , $c1] = openInquiry(email: 'h1-c1@example.test');
    $c2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'h1-c2@example.test']);
    $case->attachContact($c2, CaseContactRole::Partner);

    $deliveredPayloads = [];
    $failC2Once = true;
    $mock = $this->mock(NotificationService::class);
    $mock->shouldReceive('send')->zeroOrMoreTimes();
    $mock->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact, StaffReplyPosted $notification) use (&$deliveredPayloads, &$failC2Once, $c2) {
            if ($contact->id === $c2->id && $failC2Once) {
                $failC2Once = false;
                throw new RuntimeException('SMTP refused c2 on Day 1');
            }
            $mail = $notification->toMail($contact);
            $deliveredPayloads[] = [
                'contact_id' => $contact->id,
                'subject' => $mail->subject,
                'body' => $mail->introLines[0] ?? null,
            ];
        });

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Tag 1 Betreff',
            'body' => 'Tag 1 Text',
            'send_token' => 'h1-day1-tok',
        ])
        ->assertSessionHasErrors('mail');

    $thread = $case->latestThread()->firstOrFail();
    $day1Message = Message::query()->where('thread_id', $thread->id)->sole();
    $clientReply = app(PostMessage::class)($thread, $c1, 'Danke, wann ist das Album fertig?');

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Tag 3 Album-Update',
            'body' => 'NEUER WICHTIGER ALBUM-TEXT',
            'send_token' => 'h1-day3-tok',
            'expected_latest_message_id' => $clientReply->public_id,
        ])
        ->assertSessionHasNoErrors();

    expect($day1Message->fresh()->delivery_state)->toBe('failed')
        ->and($day1Message->fresh()->body)->toBe('Tag 1 Text')
        ->and(Message::query()->where('thread_id', $thread->id)->whereNotNull('author_id')->count())->toBe(2)
        ->and($deliveredPayloads)->toBe([
            ['contact_id' => $c1->id, 'subject' => 'Tag 1 Betreff', 'body' => 'Tag 1 Text'],
            ['contact_id' => $c1->id, 'subject' => 'Tag 3 Album-Update', 'body' => 'NEUER WICHTIGER ALBUM-TEXT'],
            ['contact_id' => $c2->id, 'subject' => 'Tag 3 Album-Update', 'body' => 'NEUER WICHTIGER ALBUM-TEXT'],
        ]);

    // Part B: Legacy failed message without send_tokens (e.g. pre-migration or SendStaffReply) is never overwritten.
    [$legacyCase, , $legacyContact] = openInquiry(email: 'h1-legacy@example.test');
    $legacyThread = app(StartThread::class)($legacyCase, $legacyContact, 'Alt', 'Hallo');
    $legacyFailed = $legacyThread->messages()->create([
        'author_id' => $this->staff->id,
        'subject' => 'Alter Betreff',
        'body' => 'Alte fehlgeschlagene Nachricht',
    ]);
    $legacyFailed->forceFill(['delivery_state' => 'failed', 'send_tokens' => null])->save();

    $deliveredPayloads = [];
    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$legacyCase->public_id}/antworten", [
            'subject' => 'Neue Antwort',
            'body' => 'Neuer Text nach Alt-Fehler',
            'send_token' => 'h1-after-legacy-tok',
        ])
        ->assertSessionHasNoErrors();

    expect($legacyFailed->fresh()->body)->toBe('Alte fehlgeschlagene Nachricht')
        ->and($legacyFailed->fresh()->delivery_state)->toBe('failed')
        ->and($legacyFailed->fresh()->send_tokens)->toBeNull()
        ->and(Message::query()->where('thread_id', $legacyThread->id)->whereNotNull('author_id')->count())->toBe(2)
        ->and($deliveredPayloads)->toBe([
            ['contact_id' => $legacyContact->id, 'subject' => 'Neue Antwort', 'body' => 'Neuer Text nach Alt-Fehler'],
        ]);
});

it('H2: enforces mail_clients_enabled, primary fallback, and never marks zero-delivery messages sent or closes on decline', function () {
    // Part A: crash before any delivery -> mail_clients_enabled turned off -> retry with same send_token must fail, not mark sent or close.
    [$case1, , $c1] = openInquiry(email: 'h2-c1@example.test');
    $crashed1 = false;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function () use (&$crashed1) {
            if (! $crashed1) {
                $crashed1 = true;
                Fiber::suspend();
            }
        });

    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case1,
        $this->staff,
        'Absage',
        'Leider vergeben.',
        'h2-mailoff-tok',
        decline: true,
    )))->start();

    $inFlight1 = Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $case1->id))->sole();
    app(UpdateStudioSetting::class)('mail_clients_enabled', false);

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case1->public_id}")
        ->post("/anfragen/{$case1->public_id}/antworten", [
            'subject' => 'Absage',
            'body' => 'Leider vergeben.',
            'send_token' => 'h2-mailoff-tok',
            'then' => 'decline',
        ])
        ->assertSessionHasErrors('recipient');

    expect($inFlight1->fresh()->delivery_state)->toBe('sending')
        ->and($case1->fresh()->isClosed())->toBeFalse();

    // Part B: crash before any delivery -> email cleared -> retry with same send_token must fail, never mark sent or close.
    app(UpdateStudioSetting::class)('mail_clients_enabled', true);
    [$case2, , $c2] = openInquiry(email: 'h2-c2@example.test');
    $crashed2 = false;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function () use (&$crashed2) {
            if (! $crashed2) {
                $crashed2 = true;
                Fiber::suspend();
            }
        });

    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case2,
        $this->staff,
        'Absage',
        'Leider vergeben.',
        'h2-noemail-tok',
        decline: true,
    )))->start();

    $inFlight2 = Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $case2->id))->sole();
    $c2->update(['email' => null]);

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case2->public_id}")
        ->post("/anfragen/{$case2->public_id}/antworten", [
            'subject' => 'Absage',
            'body' => 'Leider vergeben.',
            'send_token' => 'h2-noemail-tok',
            'then' => 'decline',
        ])
        ->assertSessionHasErrors('recipient');

    expect($inFlight2->fresh()->delivery_state)->toBe('sending')
        ->and($case2->fresh()->isClosed())->toBeFalse();

    // Part C: crash before any delivery -> old primary removed & new primary attached -> retry delivers to new primary.
    [$case3, , $oldPrimary] = openInquiry(email: 'h2-old@example.test');
    $sent3 = [];
    $crashed3 = false;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$sent3, &$crashed3) {
            if (! $crashed3) {
                $crashed3 = true;
                Fiber::suspend();
            }
            $sent3[] = $contact->id;
        });

    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case3,
        $this->staff,
        'Absage',
        'Leider vergeben.',
        'h2-swap-tok',
        decline: true,
    )))->start();

    $newPrimary = Contact::factory()->create(['name' => 'Neue Hauptperson', 'email' => 'h2-new@example.test']);
    $case3->attachContact($newPrimary, CaseContactRole::Partner);
    app(RemoveCaseContact::class)($case3, $oldPrimary);
    $case3->setContactRole($newPrimary, CaseContactRole::Primary->value);

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case3->public_id}")
        ->post("/anfragen/{$case3->public_id}/antworten", [
            'subject' => 'Absage',
            'body' => 'Leider vergeben.',
            'send_token' => 'h2-swap-tok',
            'then' => 'decline',
        ])
        ->assertSessionHasNoErrors();

    expect($sent3)->toBe([$newPrimary->id])
        ->and($case3->fresh()->isClosed())->toBeTrue();
});

it('H3: rejects a stale second tab with a different send_token when tab 1 left a partial failure', function () {
    [$case, , $c1] = openInquiry(email: 'h3-c1@example.test');
    $c2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'h3-c2@example.test']);
    $case->attachContact($c2, CaseContactRole::Partner);

    $sentIds = [];
    $failC2Once = true;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$sentIds, &$failC2Once, $c2) {
            if ($contact->id === $c2->id && $failC2Once) {
                $failC2Once = false;
                throw new RuntimeException('SMTP refused c2');
            }
            $sentIds[] = $contact->id;
        });

    // Tab 1: Zusage (decline = false), hits partial failure (c1 delivered, c2 failed).
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Zusage',
            'body' => 'Euer Termin ist frei.',
            'send_token' => 'h3-tab-1-tok',
            'expected_latest_message_id' => '',
        ])
        ->assertSessionHasErrors('mail');

    // Stale Tab 2: different send_token, stale expected_latest_message_id = '', decline = true -> MUST be rejected.
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Absage',
            'body' => 'Leider vergeben.',
            'send_token' => 'h3-tab-2-tok',
            'expected_latest_message_id' => '',
            'then' => 'decline',
        ])
        ->assertSessionHasErrors('reply');

    expect($sentIds)->toBe([$c1->id])
        ->and($case->fresh()->isClosed())->toBeFalse()
        ->and(Message::query()->sole()->delivery_state)->toBe('failed');
});

it('M6: hides unsent sending-only threads and sending messages across portal, admin inbox, DSGVO export, and studio export', function () {
    Storage::fake('documents');
    Storage::fake('media');

    // Scenario A: brand-new thread created in Tx1, worker crashes before sendNow().
    [$case1, , $contact1] = openInquiry(email: 'm6-c1@example.test');
    $m6Mock = $this->mock(NotificationService::class);
    $m6Mock->shouldReceive('send')->zeroOrMoreTimes();
    $m6Mock->shouldReceive('sendNow')->andReturnUsing(fn () => Fiber::suspend());

    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case1,
        $this->staff,
        'GEHEIMER UNVERSENDETER BETREFF',
        'GEHEIMER UNVERSENDETER TEXT',
        'm6-crash-tok-1',
    )))->start();

    // Scenario B: existing thread with a client message, then staff reply crashes in 'sending'.
    [$case2, , $contact2] = openInquiry(email: 'm6-c2@example.test');
    $existingThread = app(StartThread::class)($case2, $contact2, 'Bestehende Frage', 'Kundenfrage bleibt sichtbar');

    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case2,
        $this->staff,
        'Antwort im Absturz',
        'UNVERSENDETE ANTWORT IM BESTEHENDEN THREAD',
        'm6-crash-tok-2',
    )))->start();

    // 1. Admin Posteingang: must not list the sending-only thread (e.g. under erledigt) and must not expose sending body in existing thread.
    $inbox = $this->actingAs($this->staff, 'staff')
        ->get("/posteingang?unterhaltung={$existingThread->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    $inboxJson = json_encode($inbox, JSON_UNESCAPED_UNICODE);
    expect($inboxJson)->not->toContain('GEHEIMER UNVERSENDETER BETREFF')
        ->and($inboxJson)->not->toContain('GEHEIMER UNVERSENDETER TEXT')
        ->and($inboxJson)->not->toContain('UNVERSENDETE ANTWORT IM BESTEHENDEN THREAD')
        ->and($inboxJson)->toContain('Kundenfrage bleibt sichtbar');

    // 2. DSGVO Export: must not expose the sending-only thread subject or sending body.
    $dsgvo1 = json_encode((new ExportContactDsgvoData)($contact1), JSON_UNESCAPED_UNICODE);
    $dsgvo2 = json_encode((new ExportContactDsgvoData)($contact2), JSON_UNESCAPED_UNICODE);
    expect($dsgvo1)->not->toContain('GEHEIMER UNVERSENDETER BETREFF')
        ->and($dsgvo1)->not->toContain('GEHEIMER UNVERSENDETER TEXT')
        ->and($dsgvo2)->not->toContain('UNVERSENDETE ANTWORT IM BESTEHENDEN THREAD');

    // 3. Studio Data Export (PackStudioExport): nachrichten.json must not expose sending-only thread or sending message.
    $export = StudioExport::query()->create([
        'kind' => StudioExportKind::Daten,
        'status' => ZipBuildStatus::Building,
        'requested_by_id' => $this->staff->id,
    ]);
    $captured = [];
    $aborted = [];
    app()->instance(S3Client::class, zipMultipartMock($captured, $aborted));
    app(PackStudioExport::class)($export);
    $zipPath = tempnam(sys_get_temp_dir(), 'm6-export-');
    file_put_contents($zipPath, assembledUpload($captured, array_key_first($captured)));
    $zip = new ZipArchive;
    $zip->open($zipPath);
    $nachrichtenJson = (string) $zip->getFromName('nachrichten.json');
    $zip->close();
    @unlink($zipPath);

    expect($nachrichtenJson)->not->toContain('GEHEIMER UNVERSENDETER BETREFF')
        ->and($nachrichtenJson)->not->toContain('GEHEIMER UNVERSENDETER TEXT')
        ->and($nachrichtenJson)->not->toContain('UNVERSENDETE ANTWORT IM BESTEHENDEN THREAD')
        ->and($nachrichtenJson)->toContain('Kundenfrage bleibt sichtbar');

    // 4. Portal /nachrichten: must not list the sending-only thread or leak its subject.
    StudioSettings::query()->update(['portal_messaging_mode' => 'any']);
    StudioSettings::forgetCurrent();
    useSurface(Surface::PORTAL);
    $portal = $this->actingAs($contact1, 'portal')
        ->get('/nachrichten')
        ->assertOk()
        ->viewData('page')['props'];

    $portalJson = json_encode($portal, JSON_UNESCAPED_UNICODE);
    expect($portal['threads'])->toBe([])
        ->and($portal['openThread'])->toBeNull()
        ->and($portalJson)->not->toContain('GEHEIMER UNVERSENDETER BETREFF')
        ->and($portalJson)->not->toContain('GEHEIMER UNVERSENDETER TEXT');
});

it('N7: preserves emitted ClientDeepLink and Message when MessageDelivery persistence fails after sendNow succeeded', function () {
    [$case, , $contact] = openInquiry(email: 'n7@example.test');

    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->once();

    $failDeliveryOnce = true;
    MessageDelivery::creating(function () use (&$failDeliveryOnce) {
        if ($failDeliveryOnce) {
            $failDeliveryOnce = false;
            throw new RuntimeException('DB write failed after SMTP');
        }
    });

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'N7 Betreff',
            'body' => 'Mail ging raus, DB danach tot.',
            'send_token' => 'n7-tok',
        ])
        ->assertRedirect("/anfragen/{$case->public_id}")
        ->assertSessionHasErrors('mail');

    $message = Message::query()->sole();
    expect($message->delivery_state)->toBe('failed')
        ->and(ClientDeepLink::query()->where('contact_id', $contact->id)->exists())->toBeTrue();
});

it('F1: resumes partial API inquiry reply with the same Idempotency-Key without double-sending, with or without expected_latest_message_id', function (string $mode) {
    [$case, , $c1] = openInquiry(email: "f1-api-{$mode}-1@example.test");
    $c2 = Contact::factory()->create(['name' => 'Paul', 'email' => "f1-api-{$mode}-2@example.test"]);
    $case->attachContact($c2, CaseContactRole::Partner);

    $sentIds = [];
    $failC2Once = true;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$sentIds, &$failC2Once, $c2) {
            if ($contact->id === $c2->id && $failC2Once) {
                $failC2Once = false;
                throw new RuntimeException('SMTP refused c2');
            }
            $sentIds[] = $contact->id;
        });

    useSurface(Surface::API);
    $bearer = 'Bearer '.$this->staff->createToken('mcp', [Capability::ManageMessages->value, Capability::ManageLeads->value])->plainTextToken;

    $firstPayload = [
        'subject' => 'API Teilversand',
        'body' => 'Hallo ihr beiden.',
        ...($mode !== 'without_expected' ? ['expected_latest_message_id' => null] : []),
    ];

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', "f1-key-{$mode}")
        ->postJson("/api/cases/{$case->public_id}/lead/reply", $firstPayload)
        ->assertStatus(502);

    $failed = Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $case->id))->sole();
    expect($sentIds)->toBe([$c1->id])
        ->and($failed->delivery_state)->toBe('failed');

    $retryPayload = [
        'subject' => 'API Teilversand',
        'body' => 'Hallo ihr beiden.',
        ...match ($mode) {
            'without_expected' => [],
            'original_expected' => ['expected_latest_message_id' => null],
            'updated_expected' => ['expected_latest_message_id' => $failed->public_id],
        },
    ];

    $retry = $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', "f1-key-{$mode}")
        ->postJson("/api/cases/{$case->public_id}/lead/reply", $retryPayload)
        ->assertCreated();

    expect($sentIds)->toBe([$c1->id, $c2->id])
        ->and(Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $case->id))->count())->toBe(1)
        ->and($failed->fresh()->delivery_state)->toBe('sent')
        ->and($retry->json('message.id'))->toBe($failed->public_id);

    // Replay after idempotency_keys window expiry returns 201 with the same message and sends no duplicate mail.
    DB::table('idempotency_keys')->delete();
    $lateReplay = $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', "f1-key-{$mode}")
        ->postJson("/api/cases/{$case->public_id}/lead/reply", $retryPayload)
        ->assertCreated();

    expect($sentIds)->toBe([$c1->id, $c2->id])
        ->and($lateReplay->json('message.id'))->toBe($failed->public_id);
})->with(['without_expected', 'original_expected', 'updated_expected']);

it('F1: rejects reusing the same Idempotency-Key with different text after partial failure and sends a new message when a new Idempotency-Key is used', function () {
    [$case, , $c1] = openInquiry(email: 'f1-diff-1@example.test');
    $c2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'f1-diff-2@example.test']);
    $case->attachContact($c2, CaseContactRole::Partner);

    $delivered = [];
    $failC2Once = true;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact, StaffReplyPosted $notification) use (&$delivered, &$failC2Once, $c2) {
            if ($contact->id === $c2->id && $failC2Once) {
                $failC2Once = false;
                throw new RuntimeException('SMTP refused c2');
            }
            $mail = $notification->toMail($contact);
            $delivered[] = [
                'contact_id' => $contact->id,
                'subject' => $mail->subject,
                'body' => $mail->introLines[0] ?? null,
            ];
        });

    useSurface(Surface::API);
    $bearer = 'Bearer '.$this->staff->createToken('mcp', [Capability::ManageMessages->value, Capability::ManageLeads->value])->plainTextToken;

    // Attempt 1: partial failure (c1 delivered, c2 failed).
    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'f1-diff-k1')
        ->postJson("/api/cases/{$case->public_id}/lead/reply", [
            'subject' => 'Erster Betreff',
            'body' => 'Erster Text',
            'expected_latest_message_id' => null,
        ])
        ->assertStatus(502);

    $failed = Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $case->id))->sole();

    // Same Idempotency-Key with different text -> 422 (must NOT silently discard the new text or resume with old text).
    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'f1-diff-k1')
        ->postJson("/api/cases/{$case->public_id}/lead/reply", [
            'subject' => 'Neuer Betreff',
            'body' => 'Bewusst anderer Text',
        ])
        ->assertUnprocessable();

    expect($delivered)->toBe([
        ['contact_id' => $c1->id, 'subject' => 'Erster Betreff', 'body' => 'Erster Text'],
    ])
        ->and($failed->fresh()->delivery_state)->toBe('failed');

    // New Idempotency-Key with stale expected_latest_message_id -> 422 crm.inquiryChanged.
    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'f1-diff-k2-stale')
        ->postJson("/api/cases/{$case->public_id}/lead/reply", [
            'subject' => 'Neuer Betreff',
            'body' => 'Bewusst anderer Text',
            'expected_latest_message_id' => null,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reply');

    // New Idempotency-Key with current expected_latest_message_id -> creates new message and delivers new text to both contacts.
    $second = $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'f1-diff-k2')
        ->postJson("/api/cases/{$case->public_id}/lead/reply", [
            'subject' => 'Neuer Betreff',
            'body' => 'Bewusst anderer Text',
            'expected_latest_message_id' => $failed->public_id,
        ])
        ->assertCreated();

    expect($failed->fresh()->delivery_state)->toBe('failed')
        ->and($second->json('message.id'))->not->toBe($failed->public_id)
        ->and(Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $case->id))->count())->toBe(2)
        ->and($delivered)->toBe([
            ['contact_id' => $c1->id, 'subject' => 'Erster Betreff', 'body' => 'Erster Text'],
            ['contact_id' => $c1->id, 'subject' => 'Neuer Betreff', 'body' => 'Bewusst anderer Text'],
            ['contact_id' => $c2->id, 'subject' => 'Neuer Betreff', 'body' => 'Bewusst anderer Text'],
        ]);
});

it('F1: resumes partial MCP reply_inquiry retries without double-sending and delivers a deliberately different MCP reply as a new message', function (bool $withExpected) {
    [$case, , $c1] = openInquiry(email: 'f1-mcp-1-'.($withExpected ? 'lock' : 'nolock').'@example.test');
    $c2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'f1-mcp-2-'.($withExpected ? 'lock' : 'nolock').'@example.test']);
    $case->attachContact($c2, CaseContactRole::Partner);

    $delivered = [];
    $failC2Once = true;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact, StaffReplyPosted $notification) use (&$delivered, &$failC2Once, $c2) {
            if ($contact->id === $c2->id && $failC2Once) {
                $failC2Once = false;
                throw new RuntimeException('SMTP refused c2');
            }
            $mail = $notification->toMail($contact);
            $delivered[] = [
                'contact_id' => $contact->id,
                'subject' => $mail->subject,
                'body' => $mail->introLines[0] ?? null,
            ];
        });

    useSurface(Surface::API);
    $bearer = 'Bearer '.$this->staff->createToken('mcp', [Capability::ManageMessages->value, Capability::ManageLeads->value])->plainTextToken;
    request()->headers->set('Authorization', $bearer);

    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'reply_inquiry'));
    $args = [
        'case' => $case->public_id,
        'subject' => 'MCP Teilversand',
        'body' => 'Hallo per MCP an beide.',
        ...($withExpected ? ['expected_latest_message_id' => null] : []),
    ];

    $first = app()->call([$tool, 'handle'], ['request' => new McpRequest($args)]);
    expect($first->isError())->toBeTrue();

    $failed = Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $case->id))->sole();
    expect($delivered)->toBe([
        ['contact_id' => $c1->id, 'subject' => 'MCP Teilversand', 'body' => 'Hallo per MCP an beide.'],
    ]);

    // Retry with identical MCP arguments resumes $failed and delivers ONLY to $c2.
    $retry = app()->call([$tool, 'handle'], ['request' => new McpRequest($args)]);
    expect($retry->isError())->toBeFalse()
        ->and(Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $case->id))->count())->toBe(1)
        ->and($failed->fresh()->delivery_state)->toBe('sent')
        ->and($delivered)->toBe([
            ['contact_id' => $c1->id, 'subject' => 'MCP Teilversand', 'body' => 'Hallo per MCP an beide.'],
            ['contact_id' => $c2->id, 'subject' => 'MCP Teilversand', 'body' => 'Hallo per MCP an beide.'],
        ]);

    // Deliberately different MCP reply on a case with partial failure creates a new message (not silently discarded).
    [$case2, , $d1] = openInquiry(email: 'f1-mcp-new-1-'.($withExpected ? 'lock' : 'nolock').'@example.test');
    $d2 = Contact::factory()->create(['name' => 'Klara', 'email' => 'f1-mcp-new-2-'.($withExpected ? 'lock' : 'nolock').'@example.test']);
    $case2->attachContact($d2, CaseContactRole::Partner);

    $delivered2 = [];
    $failD2Once = true;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact, StaffReplyPosted $notification) use (&$delivered2, &$failD2Once, $d2) {
            if ($contact->id === $d2->id && $failD2Once) {
                $failD2Once = false;
                throw new RuntimeException('SMTP refused d2');
            }
            $mail = $notification->toMail($contact);
            $delivered2[] = [
                'contact_id' => $contact->id,
                'subject' => $mail->subject,
                'body' => $mail->introLines[0] ?? null,
            ];
        });

    $failCall = app()->call([$tool, 'handle'], ['request' => new McpRequest([
        'case' => $case2->public_id,
        'subject' => 'Alt MCP',
        'body' => 'Alter MCP Text',
    ])]);
    expect($failCall->isError())->toBeTrue();
    $oldFailed = Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $case2->id))->sole();

    $newCall = app()->call([$tool, 'handle'], ['request' => new McpRequest([
        'case' => $case2->public_id,
        'subject' => 'Neu MCP',
        'body' => 'Neuer MCP Text',
        ...($withExpected ? ['expected_latest_message_id' => $oldFailed->public_id] : []),
    ])]);
    expect($newCall->isError())->toBeFalse()
        ->and($oldFailed->fresh()->delivery_state)->toBe('failed')
        ->and(Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $case2->id))->count())->toBe(2)
        ->and($delivered2)->toBe([
            ['contact_id' => $d1->id, 'subject' => 'Alt MCP', 'body' => 'Alter MCP Text'],
            ['contact_id' => $d1->id, 'subject' => 'Neu MCP', 'body' => 'Neuer MCP Text'],
            ['contact_id' => $d2->id, 'subject' => 'Neu MCP', 'body' => 'Neuer MCP Text'],
        ]);
})->with([false, true]);

it('F2: hides sending-only threads on booked project messages and unfiled inbox, and replaces unsent thread subject on a new follow-up reply', function () {
    // Part A: worker crashes before first delivery -> inquiry is booked -> /auftraege/{case}/nachrichten must NOT leak unsent thread subject.
    [$case1, , $contact1] = openInquiry(email: 'f2-booked@example.test');
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(fn () => Fiber::suspend());

    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case1,
        $this->staff,
        'UNVERSENDETER PROJEKT-BETREFF',
        'Unversendeter Text vor Buchung',
        'f2-crash-booked-tok',
    )))->start();

    markBooked($case1);

    $projectMessages = $this->actingAs($this->staff, 'staff')
        ->get("/auftraege/{$case1->public_id}/nachrichten")
        ->assertOk()
        ->viewData('page')['props'];

    expect($projectMessages['thread'])->toBeNull()
        ->and(json_encode($projectMessages, JSON_UNESCAPED_UNICODE))->not->toContain('UNVERSENDETER PROJEKT-BETREFF');

    // Part B: unfiled sending-only thread must not appear in Posteingang unfiled list.
    $unfiled = Thread::factory()->create(['case_id' => null, 'subject' => 'UNVERSENDETER UNFILED BETREFF']);
    $unfiledMsg = $unfiled->messages()->create(['author_id' => $this->staff->id, 'subject' => 'UNVERSENDETER UNFILED BETREFF', 'body' => 'Unversendet']);
    $unfiledMsg->forceFill(['delivery_state' => 'sending'])->save();

    $inbox = $this->actingAs($this->staff, 'staff')
        ->get('/posteingang')
        ->assertOk()
        ->viewData('page')['props'];

    expect(json_encode($inbox['unfiled'], JSON_UNESCAPED_UNICODE))
        ->not->toContain('UNVERSENDETER UNFILED BETREFF');

    // Part C: crash before first delivery -> reload (new send_token + new subject) -> thread subject MUST become the new subject, never leaking the crashed one.
    [$case2, , $contact2] = openInquiry(email: 'f2-followup@example.test');
    $crashed = false;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function () use (&$crashed) {
            if (! $crashed) {
                $crashed = true;
                Fiber::suspend();
            }
        });

    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case2,
        $this->staff,
        'GEHEIMER ABSTURZ-BETREFF',
        'Nie versendeter Entwurf',
        'f2-crash-tok-1',
    )))->start();

    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case2->public_id}/antworten", [
            'subject' => 'NEUER GÜLTIGER BETREFF',
            'body' => 'Tatsächlich gesendete Antwort.',
            'send_token' => 'f2-fresh-tok-2',
        ])
        ->assertSessionHasNoErrors();

    $thread = $case2->latestThread()->firstOrFail();
    $dsgvo = json_encode((new ExportContactDsgvoData)($contact2), JSON_UNESCAPED_UNICODE);

    expect($thread->subject)->toBe('NEUER GÜLTIGER BETREFF')
        ->and($dsgvo)->toContain('NEUER GÜLTIGER BETREFF')
        ->and($dsgvo)->not->toContain('GEHEIMER ABSTURZ-BETREFF');
});

it('F3: rejects reusing a sent send_token with a different message body or subject instead of silently discarding the new reply', function () {
    [$case, , $contact] = openInquiry(email: 'f3@example.test');

    // Initial send with then=create_quote consumes the send_token.
    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Erste Antwort',
            'body' => 'Euer Termin ist frei.',
            'send_token' => 'f3-sent-tok',
            'then' => 'create_quote',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect("/angebote/neu?projekt={$case->public_id}");

    Notification::assertSentToTimes($contact, StaffReplyPosted::class, 1);

    // Exact double-click with identical subject & body still deduplicates cleanly.
    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Erste Antwort',
            'body' => 'Euer Termin ist frei.',
            'send_token' => 'f3-sent-tok',
        ])
        ->assertSessionHasNoErrors();

    Notification::assertSentToTimes($contact, StaffReplyPosted::class, 1);

    // Browser-Back with cached send_token and a newly typed message MUST NOT silently discard with 302.
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Nachfrage zum Ablauf',
            'body' => 'Noch eine wichtige Frage, die nicht verschwinden darf.',
            'send_token' => 'f3-sent-tok',
        ])
        ->assertRedirect("/anfragen/{$case->public_id}")
        ->assertSessionHasErrors('reply')
        ->assertSessionHasInput('body', 'Noch eine wichtige Frage, die nicht verschwinden darf.');

    Notification::assertSentToTimes($contact, StaffReplyPosted::class, 1);
});

it('F3 web redirect: preserves replyToken across errors.reply after editing text on a partial failure so resetting and retrying never double-sends', function () {
    [$case, , $c1] = openInquiry(email: 'f3-web-c1@example.test');
    $c2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'f3-web-c2@example.test']);
    $case->attachContact($c2, CaseContactRole::Partner);

    $sentIds = [];
    $failC2Once = true;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$sentIds, &$failC2Once, $c2) {
            if ($contact->id === $c2->id && $failC2Once) {
                $failC2Once = false;
                throw new RuntimeException('SMTP refused c2');
            }
            $sentIds[] = $contact->id;
        });

    // 1. Initial GET mints replyToken from LeadCaseController::show (never hardcoded).
    $initialProps = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $initialToken = $initialProps['replyToken'];
    expect($initialToken)->toBeString()->not->toBeEmpty();

    // 2. First submit hits partial failure (c1 delivered, c2 failed) -> 302 with errors.mail.
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Ursprünglicher Betreff',
            'body' => 'Ursprünglicher Text.',
            'send_token' => $initialToken,
            'expected_latest_message_id' => null,
        ])
        ->assertRedirect("/anfragen/{$case->public_id}")
        ->assertSessionHasErrors('mail');

    // Follow GET redirect after errors.mail: replyToken stays $initialToken.
    $afterMailErrorProps = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $latestAfterFail = collect($afterMailErrorProps['conversation']['messages'])->last()['id'];

    expect($afterMailErrorProps['replyToken'])->toBe($initialToken)
        ->and($sentIds)->toBe([$c1->id]);

    // 3. Staff edits text and retries with props from GET -> 302 with errors.reply (not false inquiryChanged).
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Geänderter Betreff',
            'body' => 'Geänderter Text im offenen Formular.',
            'send_token' => $afterMailErrorProps['replyToken'],
            'expected_latest_message_id' => $latestAfterFail,
        ])
        ->assertRedirect("/anfragen/{$case->public_id}")
        ->assertSessionHasErrors('reply');

    // Follow GET redirect after errors.reply: replyToken MUST still be $initialToken.
    $afterEditErrorProps = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $latestAfterEditError = collect($afterEditErrorProps['conversation']['messages'])->last()['id'];

    $replyError = ((array) ($afterEditErrorProps['errors'] ?? []))['reply'] ?? null;

    expect($afterEditErrorProps['replyToken'])->toBe($initialToken)
        ->and($replyError)->toBe(__('crm.replyPartialChanged'))
        ->and($replyError)->not->toBe(__('crm.inquiryChanged'));

    // 4. Staff resets text back to original and submits with the token from the GET redirect.
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Ursprünglicher Betreff',
            'body' => 'Ursprünglicher Text.',
            'send_token' => $afterEditErrorProps['replyToken'],
            'expected_latest_message_id' => $latestAfterEditError,
        ])
        ->assertRedirect("/anfragen/{$case->public_id}")
        ->assertSessionHasNoErrors();

    $messages = Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $case->id))->get();
    expect($sentIds)->toBe([$c1->id, $c2->id])
        ->and($messages)->toHaveCount(1)
        ->and($messages->sole()->delivery_state)->toBe('sent');

    // 5. Control: reusing an already-sent token with edited text (browser-back) gets a fresh replyToken on GET redirect.
    [$case2, , $c3] = openInquiry(email: 'f3-web-sent@example.test');
    $sentProps = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case2->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $sentToken = $sentProps['replyToken'];

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case2->public_id}")
        ->post("/anfragen/{$case2->public_id}/antworten", [
            'subject' => 'Schon gesendet',
            'body' => 'Erster Versand.',
            'send_token' => $sentToken,
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case2->public_id}")
        ->post("/anfragen/{$case2->public_id}/antworten", [
            'subject' => 'Neuer Text nach Zurück',
            'body' => 'Soll neuen Token auf Redirect bekommen.',
            'send_token' => $sentToken,
        ])
        ->assertRedirect("/anfragen/{$case2->public_id}")
        ->assertSessionHasErrors('reply');

    $afterSentEditProps = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case2->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($afterSentEditProps['replyToken'])->not->toBe($sentToken)
        ->and($sentIds)->toBe([$c1->id, $c2->id, $c3->id]);
});

it('F2 (Weg 1 — RecordMessage/Nachtrag): resets unsent-only thread subject to project name across Studio Nachtrag and API add_message', function () {
    // 1. Studio Nachtrag (POST /auftraege/{case}/nachrichten/nachtrag) on a case with an orphaned sending-only thread.
    [$case1, , $contact1] = openInquiry(email: 'f2-w1-studio@example.test');
    $mock1 = $this->mock(NotificationService::class);
    $mock1->shouldReceive('sendNow')->andReturnUsing(fn () => Fiber::suspend());
    $mock1->shouldReceive('send')->zeroOrMoreTimes();

    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case1,
        $this->staff,
        'UNVERSENDETER NACHTRAG BETREFF',
        'Unversendeter Text vor Nachtrag',
        'f2-w1-crash-1',
    )))->start();

    markBooked($case1);

    $this->actingAs($this->staff, 'staff')
        ->post("/auftraege/{$case1->public_id}/nachrichten/nachtrag", [
            'body' => 'Telefonat am Vormittag nachgetragen.',
        ])
        ->assertRedirect();

    $thread1 = $case1->latestThread()->firstOrFail();
    expect($thread1->subject)->toBe($case1->name)
        ->and($thread1->subject)->not->toBe('UNVERSENDETER NACHTRAG BETREFF');

    $adminProps = $this->actingAs($this->staff, 'staff')
        ->get("/auftraege/{$case1->public_id}/nachrichten")
        ->assertOk()
        ->viewData('page')['props'];
    expect(json_encode($adminProps, JSON_UNESCAPED_UNICODE))
        ->toContain('Telefonat am Vormittag nachgetragen.')
        ->not->toContain('UNVERSENDETER NACHTRAG BETREFF');

    $dsgvo1 = json_encode((new ExportContactDsgvoData)($contact1), JSON_UNESCAPED_UNICODE);
    expect($dsgvo1)->not->toContain('UNVERSENDETER NACHTRAG BETREFF');

    $export = StudioExport::query()->create([
        'kind' => StudioExportKind::Daten,
        'status' => ZipBuildStatus::Building,
        'requested_by_id' => $this->staff->id,
    ]);
    $captured = [];
    $aborted = [];
    app()->instance(S3Client::class, zipMultipartMock($captured, $aborted));
    app(PackStudioExport::class)($export);
    $zipPath = tempnam(sys_get_temp_dir(), 'f2-w1-export-');
    file_put_contents($zipPath, assembledUpload($captured, array_key_first($captured)));
    $zip = new ZipArchive;
    $zip->open($zipPath);
    $nachrichtenJson = (string) $zip->getFromName('nachrichten.json');
    $zip->close();
    @unlink($zipPath);
    expect($nachrichtenJson)->not->toContain('UNVERSENDETER NACHTRAG BETREFF');

    StudioSettings::query()->update(['portal_messaging_mode' => 'any']);
    StudioSettings::forgetCurrent();
    useSurface(Surface::PORTAL);
    $portal = $this->actingAs($contact1, 'portal')
        ->get('/nachrichten')
        ->assertOk()
        ->viewData('page')['props'];
    expect(json_encode($portal, JSON_UNESCAPED_UNICODE))
        ->toContain('Telefonat am Vormittag nachgetragen.')
        ->not->toContain('UNVERSENDETER NACHTRAG BETREFF');

    // 2. API add_message (POST /api/cases/{case}/messages) on a second case with an orphaned sending-only thread.
    useSurface(Surface::ADMIN);
    [$case2] = openInquiry(email: 'f2-w1-api@example.test');
    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case2,
        $this->staff,
        'UNVERSENDETER API NACHTRAG BETREFF',
        'Nie gesendeter Entwurf',
        'f2-w1-crash-2',
    )))->start();
    markBooked($case2);

    useSurface(Surface::API);
    $bearer = 'Bearer '.$this->staff->createToken('f2-w1', [Capability::ManageMessages->value])->plainTextToken;

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'f2-w1-api-msg')
        ->postJson("/api/cases/{$case2->public_id}/messages", [
            'from' => 'studio',
            'body' => 'Per API nachgetragen.',
        ])
        ->assertCreated();

    $thread2 = $case2->latestThread()->firstOrFail();
    $apiInbox = $this->withHeader('Authorization', $bearer)
        ->getJson('/api/inbox/threads')
        ->assertOk()
        ->getContent();

    expect($thread2->subject)->toBe($case2->name)
        ->and($apiInbox)->not->toContain('UNVERSENDETER NACHTRAG BETREFF')
        ->and($apiInbox)->not->toContain('UNVERSENDETER API NACHTRAG BETREFF');
});

it('F2 (Weg 2 — ThreadController::reply): returns 404 on Studio, API, and MCP send_message for an unsent-only thread without sending or leaking its subject', function () {
    [$case, , $contact] = openInquiry(email: 'f2-w2@example.test');
    $sentSubjects = [];
    $crashed = false;
    $mock = $this->mock(NotificationService::class);
    $mock->shouldReceive('sendNow')
        ->andReturnUsing(function () use (&$crashed) {
            if (! $crashed) {
                $crashed = true;
                Fiber::suspend();
            }
        });
    $mock->shouldReceive('send')
        ->andReturnUsing(function (object $recipient, object $notification) use (&$sentSubjects) {
            if ($notification instanceof StaffReplyPosted) {
                $sentSubjects[] = $notification->toMail($recipient)->subject;
            }
        });

    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case,
        $this->staff,
        'UNVERSENDETER REPLY BETREFF',
        'Nie gesendete Antwort',
        'f2-w2-crash-1',
    )))->start();

    markBooked($case);

    // 1. Studio POST /auftraege/{case}/nachrichten must 404 and send nothing.
    $this->actingAs($this->staff, 'staff')
        ->post("/auftraege/{$case->public_id}/nachrichten", [
            'body' => 'Darf keinen unsent-only Thread reaktivieren.',
        ])
        ->assertNotFound();

    // 2. API POST /api/cases/{case}/messages/send must 404 and send nothing.
    useSurface(Surface::API);
    $bearer = 'Bearer '.$this->staff->createToken('f2-w2', [Capability::ManageMessages->value])->plainTextToken;
    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'f2-w2-api-unsent')
        ->postJson("/api/cases/{$case->public_id}/messages/send", [
            'body' => 'Darf keinen unsent-only Thread über API reaktivieren.',
        ])
        ->assertNotFound();

    // 3. MCP send_message must fail (404) and send nothing.
    request()->headers->set('Authorization', $bearer);
    $mcpSend = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'send_message'));
    $mcpResult = app()->call([$mcpSend, 'handle'], ['request' => new McpRequest([
        'case' => $case->public_id,
        'body' => 'Darf keinen unsent-only Thread über MCP reaktivieren.',
    ])]);
    expect($mcpResult->isError())->toBeTrue();

    expect($sentSubjects)->toBe([])
        ->and($case->latestThread()->firstOrFail()->isUnsentOnly())->toBeTrue();

    // Portal /nachrichten must still hide the unsent-only thread completely.
    StudioSettings::query()->update(['portal_messaging_mode' => 'any']);
    StudioSettings::forgetCurrent();
    useSurface(Surface::PORTAL);
    $portal = $this->actingAs($contact, 'portal')
        ->get('/nachrichten')
        ->assertOk()
        ->viewData('page')['props'];
    expect($portal['threads'])->toBe([])
        ->and(json_encode($portal, JSON_UNESCAPED_UNICODE))->not->toContain('UNVERSENDETER REPLY BETREFF');

    // 4. Control: a project with a real visible thread still allows Studio and API ThreadController::reply.
    useSurface(Surface::ADMIN);
    [$realCase, , $realContact] = openInquiry(email: 'f2-w2-real@example.test');
    markBooked($realCase);
    app(StartThread::class)($realCase, $realContact, 'Echter Projektbetreff', 'Hallo Studio!');

    $this->actingAs($this->staff, 'staff')
        ->post("/auftraege/{$realCase->public_id}/nachrichten", [
            'body' => 'Antwort aus dem Studio.',
        ])
        ->assertRedirect();

    useSurface(Surface::API);
    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'f2-w2-api-real')
        ->postJson("/api/cases/{$realCase->public_id}/messages/send", [
            'body' => 'Antwort über die API.',
        ])
        ->assertCreated();

    expect($sentSubjects)->toBe(['Echter Projektbetreff', 'Echter Projektbetreff']);
});

it('F2 (Weg 3 — Doppelabsturz mit zwei send_tokens): overwrites unsent thread subject from crash 2 when resuming token 1', function () {
    [$case, , $contact] = openInquiry(email: 'f2-w3@example.test');
    $crashesRemaining = 2;
    $sentSubjects = [];

    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $recipient, StaffReplyPosted $notification) use (&$crashesRemaining, &$sentSubjects) {
            if ($crashesRemaining > 0) {
                $crashesRemaining--;
                Fiber::suspend();
            }
            $sentSubjects[] = $notification->toMail($recipient)->subject;
        });

    // Crash 1 with token 1.
    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case,
        $this->staff,
        'BETREFF ABSTURZ 1',
        'Text von Versuch 1',
        'f2-w3-tok-1',
    )))->start();

    // Crash 2 with token 2 overwrites thread.subject while both messages remain 'sending'.
    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case,
        $this->staff,
        'GEHEIMER BETREFF ABSTURZ 2',
        'Nie gesendeter Text von Versuch 2',
        'f2-w3-tok-2',
    )))->start();

    $threadBefore = $case->latestThread()->firstOrFail();
    expect($threadBefore->messages()->count())->toBe(2)
        ->and($threadBefore->isUnsentOnly())->toBeTrue()
        ->and($threadBefore->subject)->toBe('GEHEIMER BETREFF ABSTURZ 2');

    // Retry of token 1 succeeds: thread.subject MUST become 'BETREFF ABSTURZ 1', never keeping crash 2's unsent subject.
    $this->actingAs($this->staff, 'staff')
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'BETREFF ABSTURZ 1',
            'body' => 'Text von Versuch 1',
            'send_token' => 'f2-w3-tok-1',
        ])
        ->assertSessionHasNoErrors();

    $threadAfter = $case->latestThread()->firstOrFail();
    $dsgvo = json_encode((new ExportContactDsgvoData)($contact), JSON_UNESCAPED_UNICODE);

    expect($threadAfter->subject)->toBe('BETREFF ABSTURZ 1')
        ->and($sentSubjects)->toBe(['BETREFF ABSTURZ 1'])
        ->and($dsgvo)->toContain('BETREFF ABSTURZ 1')
        ->and($dsgvo)->not->toContain('GEHEIMER BETREFF ABSTURZ 2');

    StudioSettings::query()->update(['portal_messaging_mode' => 'any']);
    StudioSettings::forgetCurrent();
    useSurface(Surface::PORTAL);
    $portal = $this->actingAs($contact, 'portal')
        ->get('/nachrichten')
        ->assertOk()
        ->viewData('page')['props'];
    expect(json_encode($portal, JSON_UNESCAPED_UNICODE))
        ->toContain('BETREFF ABSTURZ 1')
        ->not->toContain('GEHEIMER BETREFF ABSTURZ 2');
});

it('D-2 / B-3 / D-4: handles partial-retry banner flag, contact email PATCH without double-send, fresh token after inquiryChanged, and 0-delivery crash ordering', function () {
    // 1. D-2 & B-3: partial failure -> PATCH /anfragen/{case} to fix c2 email -> GET redirect preserves replyToken -> retry sends only to c2.
    [$case1, , $c1] = openInquiry(email: 'b3-c1@example.test');
    $c2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'b3-c2-typo@example.test']);
    $case1->attachContact($c2, CaseContactRole::Partner);

    $sent1 = [];
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$sent1) {
            if ($contact->email === 'b3-c2-typo@example.test') {
                throw new RuntimeException('Invalid recipient address');
            }
            $sent1[] = $contact->id;
        });

    $p0 = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case1->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $tok1 = $p0['replyToken'];

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case1->public_id}")
        ->post("/anfragen/{$case1->public_id}/antworten", [
            'subject' => 'B-3 Betreff',
            'body' => 'B-3 Text',
            'send_token' => $tok1,
            'expected_latest_message_id' => null,
        ])
        ->assertRedirect("/anfragen/{$case1->public_id}")
        ->assertSessionHasErrors('mail');

    // D-2: editing text after partial failure flashes replyPartialPending=true (NOT stale-tab reload).
    $pAfterMail = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case1->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $latestFailed1 = collect($pAfterMail['conversation']['messages'])->last()['id'];

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case1->public_id}")
        ->post("/anfragen/{$case1->public_id}/antworten", [
            'subject' => 'B-3 Geändert',
            'body' => 'B-3 Text geändert',
            'send_token' => $pAfterMail['replyToken'],
            'expected_latest_message_id' => $latestFailed1,
        ])
        ->assertRedirect("/anfragen/{$case1->public_id}")
        ->assertSessionHasErrors('reply');

    $pAfterPartialErr = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case1->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    expect($pAfterPartialErr['replyToken'])->toBe($tok1)
        ->and($pAfterPartialErr['replyPartialPending'] ?? null)->toBeTrue();

    // B-3: Staff fixes c2's email directly on /anfragen/{case} via PATCH and follows GET redirect -> replyToken MUST stay $tok1!
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case1->public_id}")
        ->patch("/anfragen/{$case1->public_id}", [
            'people' => [
                ['id' => $c1->public_id, 'name' => $c1->name, 'email' => $c1->email, 'role' => CaseContactRole::Primary->value],
                ['id' => $c2->public_id, 'name' => $c2->name, 'email' => 'b3-c2-fixed@example.test', 'role' => CaseContactRole::Partner->value],
            ],
        ])
        ->assertRedirect("/anfragen/{$case1->public_id}")
        ->assertSessionHasNoErrors();

    $pAfterPatch = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case1->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $latestAfterPatch = collect($pAfterPatch['conversation']['messages'])->last()['id'];

    expect($pAfterPatch['partialReply'])->toBe([
        'token' => $tok1,
        'subject' => 'B-3 Betreff',
        'body' => 'B-3 Text',
    ]);

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case1->public_id}")
        ->post("/anfragen/{$case1->public_id}/antworten", [
            'subject' => 'B-3 Betreff',
            'body' => 'B-3 Text',
            'send_token' => $pAfterPatch['partialReply']['token'],
            'expected_latest_message_id' => $latestAfterPatch,
        ])
        ->assertRedirect("/anfragen/{$case1->public_id}")
        ->assertSessionHasNoErrors();

    $msgs1 = Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $case1->id))->get();
    expect($sent1)->toBe([$c1->id, $c2->id])
        ->and($msgs1)->toHaveCount(1)
        ->and($msgs1->sole()->delivery_state)->toBe('sent');

    // 2. D-4(a): Partial failure -> intervening client reply M2 -> stale Tab 1 gets crm.inquiryChanged -> GET redirect gives FRESH replyToken so new reply to M2 succeeds.
    [$case2, , $d1] = openInquiry(email: 'd4a-c1@example.test');
    $d2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'd4a-c2@example.test']);
    $case2->attachContact($d2, CaseContactRole::Partner);

    $failD2Once = true;
    $mock2 = $this->mock(NotificationService::class);
    $mock2->shouldReceive('send')->zeroOrMoreTimes();
    $mock2->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$failD2Once, $d2) {
            if ($contact->id === $d2->id && $failD2Once) {
                $failD2Once = false;
                throw new RuntimeException('SMTP refused d2');
            }
        });

    $p2Init = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case2->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $d4Tok = $p2Init['replyToken'];

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case2->public_id}")
        ->post("/anfragen/{$case2->public_id}/antworten", [
            'subject' => 'D-4a Alt',
            'body' => 'Alter Text',
            'send_token' => $d4Tok,
        ])
        ->assertSessionHasErrors('mail');

    $thread2 = $case2->latestThread()->firstOrFail();
    $m1 = $thread2->messages()->sole();
    $m2 = app(PostMessage::class)($thread2, $d1, 'Danke, kurze Rückfrage!');

    // Stale Tab 1 submits new text with stale expected_latest_message_id=$m1 -> crm.inquiryChanged.
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case2->public_id}")
        ->post("/anfragen/{$case2->public_id}/antworten", [
            'subject' => 'Antwort auf Rückfrage',
            'body' => 'Hier meine Antwort auf deine Rückfrage.',
            'send_token' => $d4Tok,
            'expected_latest_message_id' => $m1->public_id,
        ])
        ->assertRedirect("/anfragen/{$case2->public_id}")
        ->assertSessionHasErrors('reply');

    $p2AfterStale = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case2->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $latest2 = collect($p2AfterStale['conversation']['messages'])->last()['id'];

    expect($p2AfterStale['replyToken'])->not->toBe($d4Tok)
        ->and($p2AfterStale['replyPartialPending'] ?? false)->toBeFalse()
        ->and($latest2)->toBe($m2->public_id);

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case2->public_id}")
        ->post("/anfragen/{$case2->public_id}/antworten", [
            'subject' => 'Antwort auf Rückfrage',
            'body' => 'Hier meine Antwort auf deine Rückfrage.',
            'send_token' => $p2AfterStale['replyToken'],
            'expected_latest_message_id' => $latest2,
        ])
        ->assertSessionHasNoErrors();

    // 3. D-4(b): 0-delivery crash M1 (id=1) -> Tab 2 sends M2 (id=2) -> subsequent send with M1's token MUST NOT land chronologically before M2.
    [$case3] = openInquiry(email: 'd4b@example.test');
    $crashOnce = true;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function () use (&$crashOnce) {
            if ($crashOnce) {
                $crashOnce = false;
                Fiber::suspend();
            }
        });

    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case3,
        $this->staff,
        'Absturz 0-Delivery',
        'Abgestürzt vor Versand',
        'd4b-tok-1',
    )))->start();

    $m2Real = app(ReplyToInquiry::class)(
        $case3,
        $this->staff,
        'Erste echte Nachricht',
        'Erste echte Nachricht',
        'd4b-tok-2',
    );

    app(ReplyToInquiry::class)(
        $case3,
        $this->staff,
        'Zweite echte Nachricht',
        'Zweite echte Nachricht',
        'd4b-tok-1',
        checkExpectedLatestMessage: true,
        expectedLatestMessageId: $m2Real->public_id,
    );

    $bodies = $case3->latestThread()->firstOrFail()->messages()
        ->where(fn ($q) => $q->whereNull('delivery_state')->orWhere('delivery_state', '!=', 'sending'))
        ->pluck('body')
        ->all();

    expect($bodies)->toBe(['Erste echte Nachricht', 'Zweite echte Nachricht']);
});

it('D-3: overwrites crash-2 unsent thread subject when resuming tok-1 that crashed mid-delivery after c1 succeeded', function () {
    [$case, , $c1] = openInquiry(email: 'd3-c1@example.test');
    $c2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'd3-c2@example.test']);
    $case->attachContact($c2, CaseContactRole::Partner);

    $stage = 0;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$stage, $c2) {
            if ($stage === 0 && $contact->id === $c2->id) {
                $stage = 1;
                Fiber::suspend(); // Crash 1 after c1 delivered, before c2.
            }
            if ($stage === 1) {
                $stage = 2;
                Fiber::suspend(); // Crash 2 before first delivery.
            }
        });

    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case,
        $this->staff,
        'GESENDETER BETREFF 1',
        'Text von Versuch 1',
        'd3-tok-1',
    )))->start();

    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case,
        $this->staff,
        'GEHEIMER UNVERSENDETER BETREFF 2',
        'Nie gesendeter Entwurf',
        'd3-tok-2',
    )))->start();

    expect($case->latestThread()->firstOrFail()->subject)->toBe('GEHEIMER UNVERSENDETER BETREFF 2');

    // Resume tok-1: finishes c2 and MUST replace thread.subject with 'GESENDETER BETREFF 1'.
    app(ReplyToInquiry::class)(
        $case,
        $this->staff,
        'GESENDETER BETREFF 1',
        'Text von Versuch 1',
        'd3-tok-1',
    );

    $thread = $case->latestThread()->firstOrFail();
    $dsgvo = json_encode((new ExportContactDsgvoData)($c1), JSON_UNESCAPED_UNICODE);

    expect($thread->subject)->toBe('GESENDETER BETREFF 1')
        ->and($dsgvo)->toContain('GESENDETER BETREFF 1')
        ->and($dsgvo)->not->toContain('GEHEIMER UNVERSENDETER BETREFF 2');
});

it('B-1: blocks InboxController attach/close/file (Studio, API, MCP) and IngestInboundMessage from reactivating an unsent-only thread', function () {
    [$case, , $contact] = openInquiry(email: 'b1-client@example.test');
    $otherCase = openInquiry(email: 'b1-other@example.test')[0];

    $mock = $this->mock(NotificationService::class);
    $mock->shouldReceive('sendNow')->andReturnUsing(fn () => Fiber::suspend());
    $mock->shouldReceive('send')->zeroOrMoreTimes();

    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case,
        $this->staff,
        'UNVERSENDETER ATTACH BETREFF',
        'Nie gesendet',
        'b1-crash-tok',
    )))->start();

    $unsentThread = $case->latestThread()->firstOrFail();
    $unfiledUnsent = Thread::factory()->create(['case_id' => null, 'subject' => 'UNVERSENDETER UNFILED FILE BETREFF']);
    $unfiledMsg = $unfiledUnsent->messages()->create(['author_id' => $this->staff->id, 'subject' => 'UNVERSENDETER UNFILED FILE BETREFF', 'body' => 'Nie gesendet']);
    $unfiledMsg->forceFill(['delivery_state' => 'sending'])->save();

    $inbound = InboundMessage::query()->create([
        'from_address' => $contact->email,
        'to_address' => 'catchall@inbound.localhost',
        'subject' => 'Kundenantwort',
        'body' => 'Ich wollte noch etwas fragen.',
        'state' => InboundMessageState::Triage,
        'reason' => 'catch_all',
    ]);

    // 1. Studio InboxController::attach, close, file must all 404.
    $this->actingAs($this->staff, 'staff')
        ->post("/posteingang/{$inbound->public_id}/zuordnen", ['thread' => $unsentThread->public_id])
        ->assertNotFound();

    $this->actingAs($this->staff, 'staff')
        ->post("/posteingang/unterhaltung/{$unsentThread->public_id}/erledigt")
        ->assertNotFound();

    $this->actingAs($this->staff, 'staff')
        ->post("/posteingang/unterhaltung/{$unfiledUnsent->public_id}/zuordnen", ['project' => $otherCase->public_id])
        ->assertNotFound();

    // 2. API InboxController::attach, close, file and MCP attach_inbound_mail must all 404 / error.
    useSurface(Surface::API);
    $bearer = 'Bearer '.$this->staff->createToken('b1-api', [Capability::ManageMessages->value])->plainTextToken;

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'b1-api-attach')
        ->postJson("/api/inbox/messages/{$inbound->public_id}/attach", ['thread' => $unsentThread->public_id])
        ->assertNotFound();

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'b1-api-close')
        ->postJson("/api/inbox/threads/{$unsentThread->public_id}/close")
        ->assertNotFound();

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'b1-api-file')
        ->postJson("/api/inbox/threads/{$unfiledUnsent->public_id}/file", ['case' => $otherCase->public_id])
        ->assertNotFound();

    request()->headers->set('Authorization', $bearer);
    $mcpAttach = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'attach_inbound_mail'));
    $mcpRes = app()->call([$mcpAttach, 'handle'], ['request' => new McpRequest([
        'message' => $inbound->public_id,
        'thread' => $unsentThread->public_id,
    ])]);
    expect($mcpRes->isError())->toBeTrue();

    // 3. IngestInboundMessage to the unsent-only thread's reply-to address must triage as unknown_thread, never reactivating it.
    $secret = 'b1-inbound-secret';
    StudioSettings::query()->first()->forceFill(['inbound_secret' => $secret])->save();
    StudioSettings::forgetCurrent();
    config()->set('services.inbound.domain', 'inbound.localhost');

    $replyTo = InboundAddress::forThread($unsentThread, $secret);
    $ingested = app(IngestInboundMessage::class)([
        'message_id' => '<b1-ingest@example.test>',
        'from' => $contact->email,
        'to' => $replyTo,
        'subject' => 'Re: Test',
        'body' => 'Direkt an Antwortadresse',
        'dmarc' => 'pass',
    ]);

    expect($ingested)->not->toBeNull()
        ->and($ingested->state)->toBe(InboundMessageState::Triage)
        ->and($ingested->reason)->toBe('unknown_thread')
        ->and($unsentThread->fresh()->isUnsentOnly())->toBeTrue();
});

it('B-2: keeps an older visible thread visible and active when a newer unsent-only thread exists on the same case', function () {
    [$case, , $contact] = openInquiry(email: 'b2-client@example.test');

    // 1. Contact starts a general portal thread T0 (id < T1.id).
    $mock = $this->mock(NotificationService::class);
    $mock->shouldReceive('send')->zeroOrMoreTimes();
    $crashOnce = true;
    $mock->shouldReceive('sendNow')->andReturnUsing(function () use (&$crashOnce) {
        if ($crashOnce) {
            $crashOnce = false;
            Fiber::suspend();
        }
    });

    $t0 = app(StartThread::class)(null, $contact, 'Echte Kundenfrage', 'Wann habt ihr Zeit?');
    $t0Latest = $t0->messages()->sole();

    // 2. Inquiry reply crashes before first delivery -> creates newer unsent-only thread T1 (id > T0.id).
    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case,
        $this->staff,
        'UNVERSENDETER T1 BETREFF',
        'Abgestürzter Entwurf',
        'b2-crash-t1',
    )))->start();

    $t1 = $case->latestThread()->firstOrFail();
    expect($t1->id)->toBeGreaterThan($t0->id)
        ->and($t1->isUnsentOnly())->toBeTrue();

    // 3. AttachThreadToCase attaches T0 to $case.
    app(AttachThreadToCase::class)($t0, $case);

    // 4. LeadCaseController::show and replyPreview MUST return T0 (never null / hidden behind T1).
    $leadShow = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    $preview = $this->actingAs($this->staff, 'staff')
        ->getJson("/anfragen/{$case->public_id}/antwort-vorschau")
        ->assertOk()
        ->json();

    expect($leadShow['conversation']['id'] ?? null)->toBe($t0->public_id)
        ->and($preview['latestMessageId'] ?? null)->toBe($t0Latest->public_id);

    // 5. A new ReplyToInquiry appends to T0 (never T1) and keeps T1's unsent subject hidden.
    $replyMsg = app(ReplyToInquiry::class)(
        $case,
        $this->staff,
        'Echte Antwort auf T0',
        'Wir haben nächste Woche Zeit.',
        'b2-real-reply',
    );
    expect($replyMsg->thread_id)->toBe($t0->id);

    // 6. Booked project messages screen ALSO shows T0 (never null).
    markBooked($case);
    $projectMsgs = $this->actingAs($this->staff, 'staff')
        ->get("/auftraege/{$case->public_id}/nachrichten")
        ->assertOk()
        ->viewData('page')['props'];

    expect($projectMsgs['thread']['id'] ?? null)->toBe($t0->public_id)
        ->and(json_encode($projectMsgs, JSON_UNESCAPED_UNICODE))->not->toContain('UNVERSENDETER T1 BETREFF');
});

it('Fund 2: derives open partial delivery from persisted state across every redirect and entry point without double-sending', function () {
    // 1. DELETE /anfragen/{case}/kontakte/{c2} after partial failure -> GET -> resend completes M1 without emailing c1 again.
    [$caseDel, , $delC1] = openInquiry(email: 'f2-del-c1@example.test');
    $delC2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'f2-del-c2@example.test']);
    $caseDel->attachContact($delC2, CaseContactRole::Partner);

    $delSent = [];
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$delSent, $delC2) {
            if ($contact->id === $delC2->id) {
                throw new RuntimeException('SMTP refused delC2');
            }
            $delSent[] = $contact->id;
        });

    $delInit = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$caseDel->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseDel->public_id}")
        ->post("/anfragen/{$caseDel->public_id}/antworten", [
            'subject' => 'Delete Retry',
            'body' => 'Hallo nach Löschen.',
            'send_token' => $delInit['replyToken'],
            'expected_latest_message_id' => null,
        ])
        ->assertSessionHasErrors('mail');

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseDel->public_id}")
        ->delete("/anfragen/{$caseDel->public_id}/kontakte/{$delC2->public_id}")
        ->assertRedirect("/anfragen/{$caseDel->public_id}");

    $delAfter = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$caseDel->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $delLatest = collect($delAfter['conversation']['messages'])->last()['id'];

    expect($delAfter['partialReply'])->toBe([
        'token' => $delInit['replyToken'],
        'subject' => 'Delete Retry',
        'body' => 'Hallo nach Löschen.',
    ]);

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseDel->public_id}")
        ->post("/anfragen/{$caseDel->public_id}/antworten", [
            'subject' => 'Delete Retry',
            'body' => 'Hallo nach Löschen.',
            'send_token' => $delAfter['partialReply']['token'],
            'expected_latest_message_id' => $delLatest,
        ])
        ->assertRedirect("/anfragen/{$caseDel->public_id}")
        ->assertSessionHasNoErrors();

    $delMsgs = Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $caseDel->id))->get();
    expect($delSent)->toBe([$delC1->id])
        ->and($delMsgs)->toHaveCount(1)
        ->and($delMsgs->sole()->delivery_state)->toBe('sent');

    // 2. POST /anfragen/{case}/kontakte after partial failure -> GET -> resend delivers only to remaining c2.
    [$caseAdd, , $addC1] = openInquiry(email: 'f2-add-c1@example.test');
    $addC2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'f2-add-c2@example.test']);
    $caseAdd->attachContact($addC2, CaseContactRole::Partner);

    $addSent = [];
    $failAddC2Once = true;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$addSent, &$failAddC2Once, $addC2) {
            if ($contact->id === $addC2->id && $failAddC2Once) {
                $failAddC2Once = false;
                throw new RuntimeException('SMTP refused addC2');
            }
            $addSent[] = $contact->id;
        });

    $addInit = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$caseAdd->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseAdd->public_id}")
        ->post("/anfragen/{$caseAdd->public_id}/antworten", [
            'subject' => 'Add Contact Retry',
            'body' => 'Hallo nach Kontakt-Anlage.',
            'send_token' => $addInit['replyToken'],
            'expected_latest_message_id' => null,
        ])
        ->assertSessionHasErrors('mail');

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseAdd->public_id}")
        ->post("/anfragen/{$caseAdd->public_id}/kontakte", [
            'name' => 'Planerin Petra',
            'email' => 'f2-add-c3@example.test',
            'role' => 'Planerin',
        ])
        ->assertRedirect("/anfragen/{$caseAdd->public_id}")
        ->assertSessionHasNoErrors();

    $addAfter = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$caseAdd->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $addLatest = collect($addAfter['conversation']['messages'])->last()['id'];

    expect($addAfter['partialReply'])->toBe([
        'token' => $addInit['replyToken'],
        'subject' => 'Add Contact Retry',
        'body' => 'Hallo nach Kontakt-Anlage.',
    ]);

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseAdd->public_id}")
        ->post("/anfragen/{$caseAdd->public_id}/antworten", [
            'subject' => 'Add Contact Retry',
            'body' => 'Hallo nach Kontakt-Anlage.',
            'send_token' => $addAfter['partialReply']['token'],
            'expected_latest_message_id' => $addLatest,
        ])
        ->assertRedirect("/anfragen/{$caseAdd->public_id}")
        ->assertSessionHasNoErrors();

    $addMsgs = Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $caseAdd->id))->get();
    expect($addSent)->toBe([$addC1->id, $addC2->id])
        ->and($addMsgs)->toHaveCount(1)
        ->and($addMsgs->sole()->delivery_state)->toBe('sent');

    // 3. PATCH validation error -> GET -> valid PATCH -> GET -> resend delivers only to c2.
    [$caseVal, , $valC1] = openInquiry(email: 'f2-val-c1@example.test');
    $valC2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'f2-val-c2-typo@example.test']);
    $caseVal->attachContact($valC2, CaseContactRole::Partner);

    $valSent = [];
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$valSent) {
            if ($contact->email === 'f2-val-c2-typo@example.test') {
                throw new RuntimeException('SMTP refused typo');
            }
            $valSent[] = $contact->id;
        });

    $valInit = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$caseVal->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseVal->public_id}")
        ->post("/anfragen/{$caseVal->public_id}/antworten", [
            'subject' => 'Validation Retry',
            'body' => 'Hallo nach Validierungsfehler.',
            'send_token' => $valInit['replyToken'],
            'expected_latest_message_id' => null,
        ])
        ->assertSessionHasErrors('mail');

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseVal->public_id}")
        ->patch("/anfragen/{$caseVal->public_id}", [
            'people' => [
                ['id' => $valC1->public_id, 'name' => $valC1->name, 'email' => $valC1->email, 'role' => CaseContactRole::Primary->value],
                ['id' => $valC2->public_id, 'name' => $valC2->name, 'email' => 'not-an-email', 'role' => CaseContactRole::Partner->value],
            ],
        ])
        ->assertSessionHasErrors('people.1.email');

    $this->actingAs($this->staff, 'staff')->get("/anfragen/{$caseVal->public_id}")->assertOk();

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseVal->public_id}")
        ->patch("/anfragen/{$caseVal->public_id}", [
            'people' => [
                ['id' => $valC1->public_id, 'name' => $valC1->name, 'email' => $valC1->email, 'role' => CaseContactRole::Primary->value],
                ['id' => $valC2->public_id, 'name' => $valC2->name, 'email' => 'f2-val-c2-ok@example.test', 'role' => CaseContactRole::Partner->value],
            ],
        ])
        ->assertSessionHasNoErrors();

    $valAfter = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$caseVal->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $valLatest = collect($valAfter['conversation']['messages'])->last()['id'];

    expect($valAfter['partialReply'])->toBe([
        'token' => $valInit['replyToken'],
        'subject' => 'Validation Retry',
        'body' => 'Hallo nach Validierungsfehler.',
    ]);

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseVal->public_id}")
        ->post("/anfragen/{$caseVal->public_id}/antworten", [
            'subject' => 'Validation Retry',
            'body' => 'Hallo nach Validierungsfehler.',
            'send_token' => $valAfter['partialReply']['token'],
            'expected_latest_message_id' => $valLatest,
        ])
        ->assertSessionHasNoErrors();

    $valMsgs = Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $caseVal->id))->get();
    expect($valSent)->toBe([$valC1->id, $valC2->id])
        ->and($valMsgs)->toHaveCount(1)
        ->and($valMsgs->sole()->delivery_state)->toBe('sent');

    // 4. Intervening client reply M2 before PATCH fixes c2 -> GET (latest=M2) -> resend delivers only to c2.
    [$caseMid, , $midC1] = openInquiry(email: 'f2-mid-c1@example.test');
    $midC2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'f2-mid-c2-typo@example.test']);
    $caseMid->attachContact($midC2, CaseContactRole::Partner);

    $midSent = [];
    $midMock = $this->mock(NotificationService::class);
    $midMock->shouldReceive('send')->zeroOrMoreTimes();
    $midMock->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$midSent) {
            if ($contact->email === 'f2-mid-c2-typo@example.test') {
                throw new RuntimeException('SMTP refused midC2');
            }
            $midSent[] = $contact->id;
        });

    $midInit = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$caseMid->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseMid->public_id}")
        ->post("/anfragen/{$caseMid->public_id}/antworten", [
            'subject' => 'Mid Client Reply',
            'body' => 'Hallo vor Zwischenantwort.',
            'send_token' => $midInit['replyToken'],
            'expected_latest_message_id' => null,
        ])
        ->assertSessionHasErrors('mail');

    $midThread = $caseMid->latestThread()->firstOrFail();
    $midM1 = $midThread->messages()->sole();
    $midM2 = app(PostMessage::class)($midThread, $midC1, 'Danke, meine Mail kam an!');

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseMid->public_id}")
        ->patch("/anfragen/{$caseMid->public_id}", [
            'people' => [
                ['id' => $midC1->public_id, 'name' => $midC1->name, 'email' => $midC1->email, 'role' => CaseContactRole::Primary->value],
                ['id' => $midC2->public_id, 'name' => $midC2->name, 'email' => 'f2-mid-c2-ok@example.test', 'role' => CaseContactRole::Partner->value],
            ],
        ])
        ->assertSessionHasNoErrors();

    $midAfter = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$caseMid->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $midLatest = collect($midAfter['conversation']['messages'])->last()['id'];
    expect($midLatest)->toBe($midM2->public_id)
        ->and($midAfter['partialReply'])->toBeNull();

    // After a newer client message M2, reload does NOT expose M1's partial token; sending creates a fresh message M3.
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseMid->public_id}")
        ->post("/anfragen/{$caseMid->public_id}/antworten", [
            'subject' => 'Mid Client Reply',
            'body' => 'Hallo vor Zwischenantwort.',
            'send_token' => $midAfter['replyToken'],
            'expected_latest_message_id' => $midLatest,
        ])
        ->assertSessionHasNoErrors();

    $midStaffMsgs = Message::query()
        ->where('thread_id', $midThread->id)
        ->whereNotNull('author_id')
        ->get();
    expect($midSent)->toBe([$midC1->id, $midC1->id, $midC2->id])
        ->and($midStaffMsgs)->toHaveCount(2)
        ->and($midM1->fresh()->delivery_state)->toBe('failed');

    // 5. Dashboard-Drawer (Uebersicht) partial failure -> edit flags reply_partial; "Zum Eintrag" & drawer reopen resume M1 without double-sending.
    [$caseDraw, , $drawC1] = openInquiry(email: 'f2-draw-c1@example.test');
    $drawC2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'f2-draw-c2-typo@example.test']);
    $caseDraw->attachContact($drawC2, CaseContactRole::Partner);

    $drawSent = [];
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$drawSent) {
            if ($contact->email === 'f2-draw-c2-typo@example.test') {
                throw new RuntimeException('SMTP refused drawC2');
            }
            $drawSent[] = $contact->id;
        });

    $preview1 = $this->actingAs($this->staff, 'staff')
        ->getJson("/anfragen/{$caseDraw->public_id}/antwort-vorschau")
        ->assertOk()
        ->json();

    $this->actingAs($this->staff, 'staff')
        ->from('/')
        ->post("/anfragen/{$caseDraw->public_id}/antworten", [
            'subject' => 'Drawer Betreff',
            'body' => 'Drawer Text.',
            'send_token' => $preview1['replyToken'],
            'expected_latest_message_id' => $preview1['latestMessageId'],
        ])
        ->assertRedirect('/')
        ->assertSessionHasErrors('mail');

    // Editing text inside Dashboard-Drawer sets both reply and reply_partial error keys.
    $this->actingAs($this->staff, 'staff')
        ->from('/')
        ->post("/anfragen/{$caseDraw->public_id}/antworten", [
            'subject' => 'Drawer Geändert',
            'body' => 'Drawer Text geändert.',
            'send_token' => $preview1['replyToken'],
            'expected_latest_message_id' => $preview1['latestMessageId'],
        ])
        ->assertRedirect('/')
        ->assertSessionHasErrors(['reply', 'reply_partial']);

    // Click "Zum Eintrag" -> fix c2 email -> resend same text on Leads/Show delivers only to c2.
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseDraw->public_id}")
        ->patch("/anfragen/{$caseDraw->public_id}", [
            'people' => [
                ['id' => $drawC1->public_id, 'name' => $drawC1->name, 'email' => $drawC1->email, 'role' => CaseContactRole::Primary->value],
                ['id' => $drawC2->public_id, 'name' => $drawC2->name, 'email' => 'f2-draw-c2-ok@example.test', 'role' => CaseContactRole::Partner->value],
            ],
        ])
        ->assertSessionHasNoErrors();

    $showAfterDrawer = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$caseDraw->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $drawLatest = collect($showAfterDrawer['conversation']['messages'])->last()['id'];

    expect($showAfterDrawer['partialReply'])->toBe([
        'token' => $preview1['replyToken'],
        'subject' => 'Drawer Betreff',
        'body' => 'Drawer Text.',
    ]);

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseDraw->public_id}")
        ->post("/anfragen/{$caseDraw->public_id}/antworten", [
            'subject' => 'Drawer Betreff',
            'body' => 'Drawer Text.',
            'send_token' => $showAfterDrawer['partialReply']['token'],
            'expected_latest_message_id' => $drawLatest,
        ])
        ->assertSessionHasNoErrors();

    $drawMsgs = Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $caseDraw->id))->get();
    expect($drawSent)->toBe([$drawC1->id, $drawC2->id])
        ->and($drawMsgs)->toHaveCount(1)
        ->and($drawMsgs->sole()->delivery_state)->toBe('sent');

    // 6. Reopening Dashboard-Drawer (fresh replyToken from replyPreview) after partial failure resumes M1 without double-sending.
    [$caseReopen, , $reC1] = openInquiry(email: 'f2-reopen-c1@example.test');
    $reC2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'f2-reopen-c2@example.test']);
    $caseReopen->attachContact($reC2, CaseContactRole::Partner);

    $reSent = [];
    $failReC2Once = true;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$reSent, &$failReC2Once, $reC2) {
            if ($contact->id === $reC2->id && $failReC2Once) {
                $failReC2Once = false;
                throw new RuntimeException('SMTP refused reC2');
            }
            $reSent[] = $contact->id;
        });

    $rePreview1 = $this->actingAs($this->staff, 'staff')
        ->getJson("/anfragen/{$caseReopen->public_id}/antwort-vorschau")
        ->assertOk()
        ->json();

    $this->actingAs($this->staff, 'staff')
        ->from('/')
        ->post("/anfragen/{$caseReopen->public_id}/antworten", [
            'subject' => 'Drawer Reopen',
            'body' => 'Hallo nach erneutem Öffnen.',
            'send_token' => $rePreview1['replyToken'],
            'expected_latest_message_id' => $rePreview1['latestMessageId'],
        ])
        ->assertSessionHasErrors('mail');

    $rePreview2 = $this->actingAs($this->staff, 'staff')
        ->getJson("/anfragen/{$caseReopen->public_id}/antwort-vorschau")
        ->assertOk()
        ->json();

    expect($rePreview2['partialReply'])->toBe([
        'token' => $rePreview1['replyToken'],
        'subject' => 'Drawer Reopen',
        'body' => 'Hallo nach erneutem Öffnen.',
    ]);

    $this->actingAs($this->staff, 'staff')
        ->from('/')
        ->post("/anfragen/{$caseReopen->public_id}/antworten", [
            'subject' => 'Drawer Reopen',
            'body' => 'Hallo nach erneutem Öffnen.',
            'send_token' => $rePreview2['partialReply']['token'],
            'expected_latest_message_id' => $rePreview2['latestMessageId'],
        ])
        ->assertSessionHasNoErrors();

    $reMsgs = Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $caseReopen->id))->get();
    expect($reSent)->toBe([$reC1->id, $reC2->id])
        ->and($reMsgs)->toHaveCount(1)
        ->and($reMsgs->sole()->delivery_state)->toBe('sent');
});

it('Fund 3: resolves >24h API and MCP inquiry reply replays across all case threads when a newer unsent-only thread exists', function () {
    [$case, , $contact] = openInquiry(email: 'f3-multi-client@example.test');

    $sentCount = 0;
    $crashOnce = true;
    $mock = $this->mock(NotificationService::class);
    $mock->shouldReceive('send')->zeroOrMoreTimes();
    $mock->shouldReceive('sendNow')->andReturnUsing(function () use (&$sentCount, &$crashOnce) {
        if ($crashOnce) {
            $crashOnce = false;
            Fiber::suspend();
        }
        $sentCount++;
    });

    // T0 (id < T1.id): general thread started by contact, attached after T1 crashes.
    $t0 = app(StartThread::class)(null, $contact, 'Älterer sichtbarer Thread', 'Hallo!');

    (new Fiber(fn () => app(ReplyToInquiry::class)(
        $case,
        $this->staff,
        'UNVERSENDETER T1',
        'Absturz',
        'f3-crash-t1',
    )))->start();

    $t1 = $case->latestThread()->firstOrFail();
    app(AttachThreadToCase::class)($t0, $case);
    expect($t1->id)->toBeGreaterThan($t0->id)
        ->and($t1->isUnsentOnly())->toBeTrue();

    useSurface(Surface::API);
    $bearer = 'Bearer '.$this->staff->createToken('f3-multi', [Capability::ManageMessages->value, Capability::ManageLeads->value])->plainTextToken;

    // 1. API initial send lands on T0.
    $apiFirst = $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'f3-multi-api-key')
        ->postJson("/api/cases/{$case->public_id}/lead/reply", [
            'subject' => 'API Antwort T0',
            'body' => 'Hallo aus API auf T0.',
        ])
        ->assertCreated();

    $apiMsgId = $apiFirst->json('message.id');
    expect($apiFirst->json('threadId'))->toBe($t0->public_id)
        ->and($sentCount)->toBe(1);

    // 2. >24h later (idempotency_keys expired): identical API replay must return 201 (not 404) with T0 message.
    $this->travel(25)->hours();
    DB::table('idempotency_keys')->delete();

    $apiReplay = $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'f3-multi-api-key')
        ->postJson("/api/cases/{$case->public_id}/lead/reply", [
            'subject' => 'API Antwort T0',
            'body' => 'Hallo aus API auf T0.',
        ])
        ->assertCreated();

    expect($apiReplay->json('threadId'))->toBe($t0->public_id)
        ->and($apiReplay->json('message.id'))->toBe($apiMsgId)
        ->and($sentCount)->toBe(1);

    // 3. >24h later: same Idempotency-Key with different body must keep exact 422 message.
    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'f3-multi-api-key')
        ->postJson("/api/cases/{$case->public_id}/lead/reply", [
            'subject' => 'API Antwort T0',
            'body' => 'Abweichender Text!',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This Idempotency-Key was already used with a different request.');

    expect($sentCount)->toBe(1);

    // 4. MCP reply_inquiry initial send + >24h identical replay must succeed (not 404) and not double-send.
    request()->headers->set('Authorization', $bearer);
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'reply_inquiry'));
    $mcpArgs = [
        'case' => $case->public_id,
        'subject' => 'MCP Antwort T0',
        'body' => 'Hallo aus MCP auf T0.',
    ];

    $mcpFirst = app()->call([$tool, 'handle'], ['request' => new McpRequest($mcpArgs)]);
    expect($mcpFirst->isError())->toBeFalse()
        ->and($sentCount)->toBe(2);

    $this->travel(25)->hours();
    DB::table('idempotency_keys')->delete();

    $mcpReplay = app()->call([$tool, 'handle'], ['request' => new McpRequest($mcpArgs)]);
    expect($mcpReplay->isError())->toBeFalse()
        ->and($sentCount)->toBe(2)
        ->and((string) $mcpReplay->content())->toContain($t0->public_id);
});

it('Nachfix Fund 1: never hijacks a deliberate new send with identical text in Studio, Drawer, API, or MCP after newer messages or with a new Idempotency-Key', function () {
    // 1. Studio & Drawer: Day 1 partial fail M1 -> c2 deleted -> M2 staff -> M3 client asks to resend -> Day 3 resend MUST mail c1 as M4.
    [$case1, , $c1] = openInquiry(email: 'nf1-c1@example.test');
    $c2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'nf1-c2@example.test']);
    $case1->attachContact($c2, CaseContactRole::Partner);

    $sent1 = [];
    $mock1 = $this->mock(NotificationService::class);
    $mock1->shouldReceive('send')->zeroOrMoreTimes();
    $mock1->shouldReceive('sendNow')->andReturnUsing(function (Contact $contact) use (&$sent1, $c2) {
        if ($contact->id === $c2->id) {
            throw new RuntimeException('SMTP refused c2');
        }
        $sent1[] = $contact->email;
    });

    $pInit = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case1->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case1->public_id}")
        ->post("/anfragen/{$case1->public_id}/antworten", [
            'subject' => 'Termin & Pakete',
            'body' => 'Hier sind unsere Pakete.',
            'send_token' => $pInit['replyToken'],
            'expected_latest_message_id' => null,
        ])
        ->assertSessionHasErrors('mail');

    $this->actingAs($this->staff, 'staff')
        ->delete("/anfragen/{$case1->public_id}/kontakte/{$c2->public_id}")
        ->assertRedirect();

    $thread1 = $case1->latestThread()->firstOrFail();
    $m1 = $thread1->messages()->sole();

    $pFollowUp = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case1->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case1->public_id}")
        ->post("/anfragen/{$case1->public_id}/antworten", [
            'subject' => 'Kurze Rückfrage',
            'body' => 'Passt euch Donnerstag?',
            'send_token' => $pFollowUp['replyToken'],
            'expected_latest_message_id' => $m1->public_id,
        ])
        ->assertSessionHasNoErrors();

    $m3 = app(PostMessage::class)($thread1, $c1, 'Ich habe die erste Mail gelöscht, schick sie mir bitte nochmal!');

    $sentOnDay3 = [];
    $mock1->shouldReceive('sendNow')->byDefault();
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$sentOnDay3) {
            $sentOnDay3[] = $contact->email;
        });

    $pDay3 = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case1->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $previewDay3 = $this->actingAs($this->staff, 'staff')
        ->getJson("/anfragen/{$case1->public_id}/antwort-vorschau")
        ->assertOk()
        ->json();

    expect($pDay3['partialReply'] ?? null)->toBeNull()
        ->and($previewDay3['partialReply'] ?? null)->toBeNull();

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case1->public_id}")
        ->post("/anfragen/{$case1->public_id}/antworten", [
            'subject' => 'Termin & Pakete',
            'body' => 'Hier sind unsere Pakete.',
            'send_token' => $pDay3['replyToken'],
            'expected_latest_message_id' => $m3->public_id,
        ])
        ->assertSessionHasNoErrors();

    expect($sentOnDay3)->toBe(['nf1-c1@example.test'])
        ->and($thread1->messages()->count())->toBe(4)
        ->and($thread1->latestMessage()->firstOrFail()->id)->not->toBe($m3->id)
        ->and($m1->fresh()->delivery_state)->toBe('failed');

    // 2. REST-API: new Idempotency-Key after correcting BOTH c1 and c2 emails MUST create a new message and deliver to both fixed addresses.
    [$case2, , $b1] = openInquiry(email: 'p1b-c1-typo@example.test');
    $b2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'p1b-c2-typo@example.test']);
    $case2->attachContact($b2, CaseContactRole::Partner);

    $apiSent = [];
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$apiSent) {
            if ($contact->email === 'p1b-c2-typo@example.test') {
                throw new RuntimeException('SMTP refused typo c2');
            }
            $apiSent[] = $contact->email;
        });

    useSurface(Surface::API);
    $bearer = 'Bearer '.$this->staff->createToken('nf1-api', [Capability::ManageMessages->value, Capability::ManageLeads->value])->plainTextToken;

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'p1b-key-1')
        ->postJson("/api/cases/{$case2->public_id}/lead/reply", [
            'subject' => 'API Pakete',
            'body' => 'Hier sind unsere Pakete.',
        ])
        ->assertStatus(502);

    $apiM1 = Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $case2->id))->sole();
    $b1->update(['email' => 'p1b-c1-fixed@example.test']);
    $b2->update(['email' => 'p1b-c2-fixed@example.test']);
    $apiSent = [];

    $apiSecond = $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'p1b-key-2-brand-new')
        ->postJson("/api/cases/{$case2->public_id}/lead/reply", [
            'subject' => 'API Pakete',
            'body' => 'Hier sind unsere Pakete.',
            'expected_latest_message_id' => $apiM1->public_id,
        ])
        ->assertCreated();

    expect($apiSecond->json('message.id'))->not->toBe($apiM1->public_id)
        ->and($apiSent)->toEqualCanonicalizing(['p1b-c1-fixed@example.test', 'p1b-c2-fixed@example.test']);

    // 3. MCP reply_inquiry: new expected_latest_message_id after c2 removed & c1 replies MUST deliver to c1 (never 0 mails).
    [$case3, , $mC1] = openInquiry(email: 'nf1-mcp-c1@example.test');
    $mC2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'nf1-mcp-c2@example.test']);
    $case3->attachContact($mC2, CaseContactRole::Partner);

    $mcpSent = [];
    $mcpMock = $this->mock(NotificationService::class);
    $mcpMock->shouldReceive('send')->zeroOrMoreTimes();
    $mcpMock->shouldReceive('sendNow')->andReturnUsing(function (Contact $contact) use (&$mcpSent, $mC2) {
        if ($contact->id === $mC2->id) {
            throw new RuntimeException('SMTP refused mC2');
        }
        $mcpSent[] = $contact->email;
    });

    request()->headers->set('Authorization', $bearer);
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'reply_inquiry'));

    $mcp1 = app()->call([$tool, 'handle'], ['request' => new McpRequest([
        'case' => $case3->public_id,
        'subject' => 'MCP Pakete',
        'body' => 'Hier sind unsere Pakete.',
    ])]);
    expect($mcp1->isError())->toBeTrue();

    app(RemoveCaseContact::class)($case3, $mC2);
    $mcpThread = $case3->latestThread()->firstOrFail();
    $mcpClientMsg = app(PostMessage::class)($mcpThread, $mC1, 'Bitte nochmal schicken!');

    $mcpSent = [];
    $mcp2 = app()->call([$tool, 'handle'], ['request' => new McpRequest([
        'case' => $case3->public_id,
        'subject' => 'MCP Pakete',
        'body' => 'Hier sind unsere Pakete.',
        'expected_latest_message_id' => $mcpClientMsg->public_id,
    ])]);

    expect($mcp2->isError())->toBeFalse()
        ->and($mcpSent)->toBe(['nf1-mcp-c1@example.test']);
});

it('Nachfix Fund 2: searches only the active target thread and never jumps back to an older thread or leaks removed history into the portal', function () {
    // 1. Active recipient a3 on T2 MUST receive reply even when older T1 has a failed message with identical text.
    [$caseA, , $a1] = openInquiry(email: 'p2a-c1@example.test');
    $a2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'p2a-c2@example.test']);
    $a3 = Contact::factory()->create(['name' => 'Planerin', 'email' => 'p2a-c3@example.test']);
    $caseA->attachContact($a2, CaseContactRole::Partner);
    $caseA->attachContact($a3, 'Planerin');

    $sentA = [];
    $mockA = $this->mock(NotificationService::class);
    $mockA->shouldReceive('send')->zeroOrMoreTimes();
    $mockA->shouldReceive('sendNow')->andReturnUsing(function (Contact $contact) use (&$sentA, $a2) {
        if ($contact->id === $a2->id) {
            throw new RuntimeException('SMTP refused a2');
        }
        $sentA[] = $contact->email;
    });

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseA->public_id}")
        ->post("/anfragen/{$caseA->public_id}/antworten", [
            'subject' => 'Standardantwort',
            'body' => 'Hallo, euer Termin ist frei.',
            'send_token' => 'p2a-t1-tok',
        ])
        ->assertSessionHasErrors('mail');

    $this->actingAs($this->staff, 'staff')->get("/anfragen/{$caseA->public_id}")->assertOk();

    app(RemoveCaseContact::class)($caseA, $a2);
    $t2A = app(StartThread::class)($caseA, $a3, 'Neue Frage auf T2', 'Ich habe eine Frage.');
    $t2ALatest = $t2A->messages()->sole();

    $sentA = [];
    $propsA = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$caseA->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($propsA['conversation']['id'])->toBe($t2A->public_id)
        ->and($propsA['partialReply'] ?? null)->toBeNull();

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseA->public_id}")
        ->post("/anfragen/{$caseA->public_id}/antworten", [
            'subject' => 'Standardantwort',
            'body' => 'Hallo, euer Termin ist frei.',
            'send_token' => $propsA['replyToken'],
            'expected_latest_message_id' => $t2ALatest->public_id,
        ])
        ->assertSessionHasNoErrors();

    expect($sentA)->toBe(['p2a-c3@example.test'])
        ->and($t2A->fresh()->workState())->toBe('wartet');

    // 2. Removed T1 history MUST NOT leak into new primary b3's portal (neither with new token nor even if T1's send_token is passed).
    [$caseB, , $b1] = openInquiry(email: 'p2b-c1@example.test');
    $b2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'p2b-c2@example.test']);
    $caseB->attachContact($b2, CaseContactRole::Partner);

    $sentB = [];
    $mockB = $this->mock(NotificationService::class);
    $mockB->shouldReceive('send')->zeroOrMoreTimes();
    $mockB->shouldReceive('sendNow')->andReturnUsing(function (Contact $contact) use (&$sentB, $b2) {
        if ($contact->id === $b2->id) {
            throw new RuntimeException('SMTP refused b2');
        }
        $sentB[] = $contact->email;
    });

    $t1B = app(StartThread::class)($caseB, $b1, 'Vertraulich', 'STRENG VERTRAULICH VON B1');
    $t1B->participants()->firstOrCreate(['contact_id' => $b2->id]);

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseB->public_id}")
        ->post("/anfragen/{$caseB->public_id}/antworten", [
            'subject' => 'Standardantwort',
            'body' => 'Hallo, euer Termin ist frei.',
            'send_token' => 'p2b-t1-tok',
        ])
        ->assertSessionHasErrors('mail');

    $b3 = Contact::factory()->create(['name' => 'Echter Kunde', 'email' => 'p2b-b3@example.test']);
    $caseB->attachContact($b3, CaseContactRole::Partner);
    app(SetPrimaryContact::class)($caseB, $b3);
    app(RemoveCaseContact::class)($caseB, $b1);
    app(RemoveCaseContact::class)($caseB, $b2);

    $t2B = app(StartThread::class)($caseB, $b3, 'Anfrage von B3', 'Hallo, ich bin B3.');
    $t2BLatest = $t2B->messages()->sole();

    $sentB = [];
    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$caseB->public_id}")
        ->post("/anfragen/{$caseB->public_id}/antworten", [
            'subject' => 'Standardantwort',
            'body' => 'Hallo, euer Termin ist frei.',
            'send_token' => 'p2b-t1-tok',
            'expected_latest_message_id' => $t2BLatest->public_id,
        ])
        ->assertSessionHasNoErrors();

    expect($sentB)->toBe(['p2b-b3@example.test'])
        ->and($t2B->fresh()->workState())->toBe('wartet');

    StudioSettings::query()->update(['portal_messaging_mode' => 'any']);
    StudioSettings::forgetCurrent();
    useSurface(Surface::PORTAL);
    $portalB3 = $this->actingAs($b3, 'portal')
        ->get('/nachrichten')
        ->assertOk()
        ->viewData('page')['props'];

    expect(json_encode($portalB3, JSON_UNESCAPED_UNICODE))
        ->not->toContain('STRENG VERTRAULICH VON B1')
        ->toContain('Hallo, ich bin B3.');
});

it('F-01: opens a fresh thread for new primary and partner after old contacts were removed or erased without leaking old history in portal or DSGVO', function () {
    // 1. Removed contact path: T1 belongs solely to removed contact -> new primary + partner get fresh T2, both receive mail, T1 stays for studio and never leaks.
    [$case, , $oldContact] = openInquiry(email: 'f01-old@example.test');
    $sentEmails = [];
    $mock = $this->mock(NotificationService::class);
    $mock->shouldReceive('send')->zeroOrMoreTimes();
    $mock->shouldReceive('sendNow')->andReturnUsing(function (Contact $contact) use (&$sentEmails) {
        $sentEmails[] = $contact->email;
    });

    $t1 = app(StartThread::class)($case, $oldContact, 'Altes Gespräch', 'GEHEIME ALTNACHRICHT VON OLD');

    $newPrimary = Contact::factory()->create(['name' => 'Neue Hauptperson', 'email' => 'f01-new-primary@example.test']);
    $newPartner = Contact::factory()->create(['name' => 'Neuer Partner', 'email' => 'f01-new-partner@example.test']);
    $case->attachContact($newPrimary, CaseContactRole::Partner);
    app(SetPrimaryContact::class)($case, $newPrimary);
    app(RemoveCaseContact::class)($case, $oldContact);
    $case->attachContact($newPartner, CaseContactRole::Partner);

    $showProps = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $previewProps = $this->actingAs($this->staff, 'staff')
        ->getJson("/anfragen/{$case->public_id}/antwort-vorschau")
        ->assertOk()
        ->json();

    // Studio keeps T1 history in conversation while replyLatestMessageId is null because a fresh thread will open.
    expect($showProps['conversation']['id'] ?? null)->toBe($t1->public_id)
        ->and(array_key_exists('replyLatestMessageId', $showProps))->toBeTrue()
        ->and($showProps['replyLatestMessageId'])->toBeNull()
        ->and($previewProps['latestMessageId'])->toBeNull();

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case->public_id}")
        ->post("/anfragen/{$case->public_id}/antworten", [
            'subject' => 'Willkommen neues Paar',
            'body' => 'Hallo ihr beiden, schön dass ihr schreibt.',
            'send_token' => $showProps['replyToken'],
            'expected_latest_message_id' => $showProps['replyLatestMessageId'] ?? null,
        ])
        ->assertSessionHasNoErrors();

    $threads = $case->threads()->orderBy('id')->get();
    expect($threads)->toHaveCount(2)
        ->and($t1->fresh()->messages()->pluck('body')->all())->toContain('GEHEIME ALTNACHRICHT VON OLD')
        ->and($sentEmails)->toEqualCanonicalizing(['f01-new-primary@example.test', 'f01-new-partner@example.test']);

    StudioSettings::query()->update(['portal_messaging_mode' => 'any']);
    StudioSettings::forgetCurrent();
    useSurface(Surface::PORTAL);

    foreach ([$newPrimary, $newPartner] as $recipient) {
        $portal = $this->actingAs($recipient, 'portal')
            ->get('/nachrichten')
            ->assertOk()
            ->viewData('page')['props'];
        $portalJson = json_encode($portal, JSON_UNESCAPED_UNICODE);
        $dsgvoJson = json_encode((new ExportContactDsgvoData)($recipient), JSON_UNESCAPED_UNICODE);

        expect($portalJson)->not->toContain('GEHEIME ALTNACHRICHT VON OLD')
            ->toContain('Hallo ihr beiden, schön dass ihr schreibt.')
            ->and($dsgvoJson)->not->toContain('GEHEIME ALTNACHRICHT VON OLD')
            ->toContain('Hallo ihr beiden, schön dass ihr schreibt.');
    }

    // 2. DSGVO-erased contact path (participant row still present without gap, contact erased) -> also opens fresh thread.
    useSurface(Surface::ADMIN);
    [$case2, , $erasedContact] = openInquiry(email: 'f01-erased@example.test');
    $tOld2 = app(StartThread::class)($case2, $erasedContact, 'Gelöschter Verlauf', 'GEHEIME GELÖSCHTE NACHRICHT');
    $erasedContact->forceFill(['dsgvo_erased_at' => now(), 'email' => null, 'name' => '[gelöscht]'])->save();

    $freshPrimary = Contact::factory()->create(['name' => 'Frisch Primär', 'email' => 'f01-fresh-1@example.test']);
    $freshPartner = Contact::factory()->create(['name' => 'Frisch Partner', 'email' => 'f01-fresh-2@example.test']);
    $case2->attachContact($freshPrimary, CaseContactRole::Partner);
    app(SetPrimaryContact::class)($case2, $freshPrimary);
    $case2->attachContact($freshPartner, CaseContactRole::Partner);

    $sentEmails = [];
    app(ReplyToInquiry::class)($case2, $this->staff, 'Neustart', 'Hallo nach Löschung.', 'f01-erased-tok');

    expect($case2->threads()->count())->toBe(2)
        ->and($sentEmails)->toEqualCanonicalizing(['f01-fresh-1@example.test', 'f01-fresh-2@example.test'])
        ->and(json_encode((new ExportContactDsgvoData)($freshPrimary), JSON_UNESCAPED_UNICODE))
        ->not->toContain('GEHEIME GELÖSCHTE NACHRICHT');
});

it('F-03: prevents double-send on sending-crash retry alongside an older visible thread and supports cross-surface API/MCP resume via openPartialReply.sendToken', function () {
    // 1. Sending crash on newer active thread T2 alongside older visible thread T1 (with active contact): retry with same send_token MUST resume T2 without double-sending to c1.
    [$case1, , $c1] = openInquiry(email: 'f03-c1@example.test');
    $c2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'f03-c2@example.test']);
    $case1->attachContact($c2, CaseContactRole::Partner);

    $t1 = app(StartThread::class)($case1, $c1, 'Älterer Thread', 'Erste Frage');
    $t2 = $case1->openThreadForActiveContacts();
    expect($t2)->not->toBeNull();

    // Put M1 directly on T2 via a sending crash after delivering to c1 (T2 becomes unsent-only while T1 is still visible).
    $sent1 = [];
    $crashed = false;
    $mock1 = $this->mock(NotificationService::class);
    $mock1->shouldReceive('send')->zeroOrMoreTimes();
    $mock1->shouldReceive('sendNow')->andReturnUsing(function (Contact $contact) use (&$sent1, &$crashed, $c2) {
        if ($contact->id === $c2->id && ! $crashed) {
            $crashed = true;
            Fiber::suspend();
        }
        $sent1[] = $contact->id;
    });

    // Manually seed the T2 crash scenario (T1 visible with active contact, T2 newer active thread with sending M1 + delivery to c1).
    $m1 = $t2->messages()->create([
        'author_id' => $this->staff->id,
        'subject' => 'T2 Absturz',
        'body' => 'Hallo auf T2.',
    ]);
    $m1->forceFill(['delivery_state' => 'sending', 'send_tokens' => ['f03-t2-crash-tok']])->save();
    MessageDelivery::query()->create(['message_id' => $m1->id, 'contact_id' => $c1->id, 'delivered_at' => now()]);
    $sent1 = [$c1->id];
    $crashed = true;

    app(ReplyToInquiry::class)($case1, $this->staff, 'T2 Absturz', 'Hallo auf T2.', 'f03-t2-crash-tok');

    expect($sent1)->toBe([$c1->id, $c2->id])
        ->and($m1->fresh()->delivery_state)->toBe('sent')
        ->and($t1->messages()->count())->toBe(1);

    // 2. Cross-surface resume: partial failure on Web -> GET /api/cases/{case} exposes openPartialReply -> API & MCP resume via send_token without double-sending.
    [$case2, , $w1] = openInquiry(email: 'f03-w1@example.test');
    $w2 = Contact::factory()->create(['name' => 'Paul', 'email' => 'f03-w2@example.test']);
    $case2->attachContact($w2, CaseContactRole::Partner);

    $sent2 = [];
    $failW2Once = true;
    $this->mock(NotificationService::class)
        ->shouldReceive('sendNow')
        ->andReturnUsing(function (Contact $contact) use (&$sent2, &$failW2Once, $w2) {
            if ($contact->id === $w2->id && $failW2Once) {
                $failW2Once = false;
                throw new RuntimeException('SMTP refused w2');
            }
            $sent2[] = $contact->id;
        });

    $this->actingAs($this->staff, 'staff')
        ->from("/anfragen/{$case2->public_id}")
        ->post("/anfragen/{$case2->public_id}/antworten", [
            'subject' => 'Web Teilversand',
            'body' => 'Hallo aus dem Studio.',
            'send_token' => 'f03-web-tok',
        ])
        ->assertSessionHasErrors('mail');

    useSurface(Surface::API);
    $bearer = 'Bearer '.$this->staff->createToken('f03-api', [
        Capability::ViewAllCases->value,
        Capability::ManageLeads->value,
        Capability::ManageMessages->value,
    ])->plainTextToken;

    $caseDetail = $this->withHeader('Authorization', $bearer)
        ->getJson("/api/cases/{$case2->public_id}")
        ->assertOk()
        ->json('data');

    expect($caseDetail['openPartialReply'] ?? null)->toBe([
        'sendToken' => 'f03-web-tok',
        'subject' => 'Web Teilversand',
        'body' => 'Hallo aus dem Studio.',
    ]);

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'f03-api-resume-web')
        ->postJson("/api/cases/{$case2->public_id}/lead/reply", [
            'subject' => 'Web Teilversand',
            'body' => 'Hallo aus dem Studio.',
            'send_token' => $caseDetail['openPartialReply']['sendToken'],
        ])
        ->assertCreated();

    expect($sent2)->toBe([$w1->id, $w2->id])
        ->and(Message::query()->whereHas('thread', fn ($q) => $q->where('case_id', $case2->id))->count())->toBe(1);
});

<?php

use App\Crm\Actions\RemoveCaseContact;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Voucher;
use App\Engagement\Actions\AttachThreadToCase;
use App\Engagement\Actions\IngestInboundMessage;
use App\Engagement\Actions\PostMessage;
use App\Engagement\Actions\RecordMessage;
use App\Engagement\Actions\SendStaffReply;
use App\Engagement\Actions\StartThread;
use App\Engagement\Data\ThreadData;
use App\Engagement\Enums\InboundMessageState;
use App\Engagement\Jobs\SendScheduledMessage;
use App\Engagement\Models\InboundMessage;
use App\Engagement\Models\Message;
use App\Engagement\Models\ThreadParticipant;
use App\Engagement\Models\ThreadParticipantGap;
use App\Engagement\Notifications\StaffReplyPosted;
use App\Engagement\Notifications\Studio\InboundMessageNeedsTriage;
use App\Engagement\Support\InboundAddress;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Notifications\Jobs\SendMailNotification;
use App\Notifications\Models\InAppNotification;
use App\Privacy\Actions\ExportContactDsgvoData;
use App\Support\LiveUpdate;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

function messagingPair(): array
{
    $project = ClientCase::factory()->create(['portal_visible' => true, 'name' => 'Hochzeit Lena & Tom']);
    $lena = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $tom = Contact::factory()->create(['name' => 'Tom Meier', 'email' => 'tom@example.test']);
    $project->attachContact($lena, CaseContactRole::Primary);
    $project->attachContact($tom, CaseContactRole::Partner);

    $thread = app(StartThread::class)($project, $lena, 'Ablauf', 'Hallo Studio!');
    app(PostMessage::class)($thread, $tom, 'Ich bin auch dabei.');

    return [$project, $lena, $tom, $thread];
}

it('stops staff replies, scheduled mails and mercure pushes from reaching a removed contact while keeping remaining contacts and studio history', function () {
    Notification::fake();
    Bus::fake();
    config([
        'services.mercure.portal_url' => 'http://mercure.test/hub',
        'services.mercure.publisher_key' => 'pub-key',
    ]);

    [$project, $lena, $tom, $thread] = messagingPair();
    $staff = staffMember(StaffRole::Admin);

    $when = now()->addHour();
    $scheduled = app(PostMessage::class)($thread, $staff, 'Vorab geplant.', $when);

    app(RemoveCaseContact::class)($project, $tom);

    Http::fake();

    app(PostMessage::class)($thread, $staff, 'Nach Entfernung.');

    (new SendScheduledMessage($scheduled, $when->toIso8601String()))->handle(app(SendStaffReply::class));

    Bus::assertDispatched(SendMailNotification::class, fn (SendMailNotification $job) => $job->notification instanceof StaffReplyPosted && $job->notifiable->is($lena));
    Bus::assertNotDispatched(SendMailNotification::class, fn (SendMailNotification $job) => $job->notification instanceof StaffReplyPosted && $job->notifiable->is($tom));

    Http::assertSent(fn ($req) => $req['topic'] === LiveUpdate::contactTopic($lena->public_id));
    Http::assertNotSent(fn ($req) => $req['topic'] === LiveUpdate::contactTopic($tom->public_id));

    $data = ThreadData::fromModel($thread->fresh(['messages.contact', 'messages.author']));
    expect($data->recipients)->toBe(['Lena Meier'])
        ->and(collect($data->messages)->pluck('body')->all())->toContain('Ich bin auch dabei.', 'Nach Entfernung.');

    $props = $this->actingAs($staff, 'staff')
        ->get("/posteingang?unterhaltung={$thread->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['open']['people'])->toContain('Lena Meier', $staff->name)
        ->and($props['open']['people'])->not->toContain('Tom Meier')
        ->and(collect($props['open']['messages'])->pluck('body')->all())->toContain('Ich bin auch dabei.', 'Nach Entfernung.');

    $row = collect($props['groups'])->flatMap(fn ($g) => $g['rows'])->firstWhere('id', $thread->public_id);
    expect($row['who'])->toBe('Lena Meier');
});

it('hides post-removal, backfilled and post-removal-scheduled messages from portal mailbox, badges and correspondence while locking reply', function () {
    Notification::fake();
    Bus::fake();
    Cache::store('redis')->flush();
    StudioSettings::query()->update(['portal_messaging_mode' => 'any']);

    [$project, $lena, $tom, $thread] = messagingPair();
    $staff = staffMember(StaffRole::Admin);

    app(PostMessage::class)($thread, $staff, 'Vor Entfernung.');

    $scheduledFor = now()->addMinutes(30);
    $scheduled = app(PostMessage::class)($thread, $staff, 'Später fällig.', $scheduledFor);

    app(RemoveCaseContact::class)($project, $tom);

    app(PostMessage::class)($thread, $staff, 'Geheim nach Entfernung.');
    app(RecordMessage::class)($project, $lena, 'Rückdatiert in Lücke.', now()->subDays(5));

    $this->travel(31)->minutes();
    (new SendScheduledMessage($scheduled, $scheduledFor->toIso8601String()))->handle(app(SendStaffReply::class));

    $contactProps = $this->actingAs($staff, 'staff')
        ->get("/kontakte/{$tom->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    $correspondenceBodies = collect($contactProps['correspondence'])->pluck('body')->all();
    expect($correspondenceBodies)->toContain('Hallo Studio!', 'Ich bin auch dabei.', 'Vor Entfernung.')
        ->and($correspondenceBodies)->not->toContain('Geheim nach Entfernung.', 'Rückdatiert in Lücke.', 'Später fällig.');

    useSurface(Surface::PORTAL);

    $page = $this->actingAs($tom, 'portal')
        ->get("/nachrichten?unterhaltung={$thread->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    $visibleBodies = collect($page['openThread']['messages'])->pluck('body')->all();
    expect($visibleBodies)->toBe(['Hallo Studio!', 'Ich bin auch dabei.', 'Vor Entfernung.'])
        ->and($page['openCanReply'])->toBeFalse()
        ->and($page['threads'][0]['snippet'])->toBe('Vor Entfernung.')
        ->and($page['threads'][0]['waiting'])->toBeFalse()
        ->and($page['portalNav']['unread'])->toBe(0);

    $this->actingAs($tom, 'portal')
        ->post("/nachrichten/{$thread->public_id}", ['body' => 'Noch was.'])
        ->assertForbidden();

    expect(fn () => app(PostMessage::class)($thread, $tom, 'Direkt.'))->toThrow(HttpException::class);

    $lenaPage = $this->actingAs($lena, 'portal')
        ->get("/nachrichten?unterhaltung={$thread->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($lenaPage['openCanReply'])->toBeTrue()
        ->and(collect($lenaPage['openThread']['messages'])->pluck('body')->all())
        ->toContain('Geheim nach Entfernung.', 'Rückdatiert in Lücke.', 'Später fällig.');

    $second = ClientCase::factory()->create(['portal_visible' => true]);
    $third = ClientCase::factory()->create(['portal_visible' => true]);
    $second->attachContact($tom, CaseContactRole::Primary);
    $third->attachContact($tom, CaseContactRole::Primary);

    $homeProps = $this->actingAs($tom, 'portal')
        ->get('/')
        ->assertOk()
        ->viewData('page')['props'];

    expect(collect($homeProps['pending'])->where('kind', 'message')->all())->toBe([]);
});

it('triages inbound email from a removed contact without posting to the thread and notifies the studio', function () {
    config()->set('mail.inbound.domain', inboundDomain());
    $secret = withSecret();
    $owner = staffMember(StaffRole::Admin);

    [$project, , $tom, $thread] = messagingPair();
    $initialCount = $thread->messages()->count();

    app(RemoveCaseContact::class)($project, $tom);

    $row = app(IngestInboundMessage::class)([
        'message_id' => '<removed-reply@mail.example>',
        'from' => 'tom@example.test',
        'to' => InboundAddress::forThread($thread, $secret),
        'subject' => 'Re: Ablauf',
        'body' => 'Ich antworte mal per Mail.',
        'dmarc' => 'pass',
    ]);

    expect($row)->not->toBeNull()
        ->and($row->state)->toBe(InboundMessageState::Triage)
        ->and($row->reason)->toBe('sender_removed')
        ->and($row->thread_id)->toBe($thread->id)
        ->and($row->contact_id)->toBe($tom->id)
        ->and($thread->messages()->count())->toBe($initialCount)
        ->and(InAppNotification::query()
            ->where('notifiable_id', $owner->id)
            ->where('type', InboundMessageNeedsTriage::class)
            ->exists())->toBeTrue();
});

it('closes the gap when re-added so new messages work while gap messages stay hidden, and ignores voucher_recipient', function () {
    Notification::fake();
    Bus::fake();
    Cache::store('redis')->flush();
    StudioSettings::query()->update(['portal_messaging_mode' => 'any']);

    [$project, $lena, $tom, $thread] = messagingPair();
    $staff = staffMember(StaffRole::Admin);

    app(PostMessage::class)($thread, $staff, 'Vor Lücke.');
    app(RemoveCaseContact::class)($project, $tom);

    $duringGapScheduledFor = now()->addMinutes(10);
    $scheduledDuringGap = app(PostMessage::class)($thread, $staff, 'Geplant in Lücke.', $duringGapScheduledFor);
    app(PostMessage::class)($thread, $staff, 'In Lücke.');
    app(RecordMessage::class)($project, $lena, 'Rückdatiert in Lücke.', now()->subDays(3));

    $this->travel(15)->minutes();
    (new SendScheduledMessage($scheduledDuringGap, $duringGapScheduledFor->toIso8601String()))->handle(app(SendStaffReply::class));

    $project->attachContact($tom, Voucher::RECIPIENT_ROLE);
    $tomParticipant = ThreadParticipant::query()->where('thread_id', $thread->id)->where('contact_id', $tom->id)->sole();
    expect($tomParticipant->isActive())->toBeFalse();

    $project->contacts()->detach($tom->id);
    $project->attachContact($tom, CaseContactRole::Partner);

    expect($tomParticipant->fresh()->isActive())->toBeTrue();

    app(PostMessage::class)($thread, $staff, 'Nach Rückkehr.');

    useSurface(Surface::PORTAL);

    $page = $this->actingAs($tom, 'portal')
        ->get("/nachrichten?unterhaltung={$thread->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    $bodies = collect($page['openThread']['messages'])->pluck('body')->all();
    expect($bodies)->toBe(['Hallo Studio!', 'Ich bin auch dabei.', 'Vor Lücke.', 'Nach Rückkehr.'])
        ->and($page['openCanReply'])->toBeTrue()
        ->and($page['threads'][0]['waiting'])->toBeTrue()
        ->and($page['portalNav']['unread'])->toBe(1);

    $this->actingAs($tom, 'portal')
        ->post("/nachrichten/{$thread->public_id}", ['body' => 'Bin wieder da.'])
        ->assertRedirect();

    expect($thread->messages()->where('body', 'Bin wieder da.')->exists())->toBeTrue();
});

it('backfills open gaps for contacts already detached before the migration runs', function () {
    Notification::fake();

    [$project, $lena, $tom, $thread] = messagingPair();
    $generalThread = app(StartThread::class)(null, $tom, 'Allgemeine Frage', 'Hallo.');

    $voucherOnly = Contact::factory()->create();
    $project->attachContact($voucherOnly, Voucher::RECIPIENT_ROLE);
    $thread->participants()->create(['contact_id' => $voucherOnly->id]);

    $project->contacts()->detach($tom->id);
    $lastMessageId = (int) Message::query()->where('thread_id', $thread->id)->max('id');

    $migration = require database_path('migrations/2026_12_28_100000_create_thread_participant_gaps_table.php');
    $migration->down();
    expect(Schema::hasTable('thread_participant_gaps'))->toBeFalse();

    $migration->up();

    $tomParticipant = ThreadParticipant::query()->where('thread_id', $thread->id)->where('contact_id', $tom->id)->sole();
    $lenaParticipant = ThreadParticipant::query()->where('thread_id', $thread->id)->where('contact_id', $lena->id)->sole();
    $voucherParticipant = ThreadParticipant::query()->where('thread_id', $thread->id)->where('contact_id', $voucherOnly->id)->sole();
    $generalParticipant = ThreadParticipant::query()->where('thread_id', $generalThread->id)->where('contact_id', $tom->id)->sole();

    $tomGap = ThreadParticipantGap::query()->where('thread_participant_id', $tomParticipant->id)->sole();
    expect($tomGap->after_message_id)->toBe($lastMessageId)
        ->and($tomGap->ended_at)->toBeNull()
        ->and($tomParticipant->isActive())->toBeFalse()
        ->and($voucherParticipant->isActive())->toBeFalse()
        ->and($lenaParticipant->isActive())->toBeTrue()
        ->and($generalParticipant->isActive())->toBeTrue();
});

it('filters removed participants out of api inbox listing and triage attach', function () {
    Notification::fake();

    $project = ClientCase::factory()->create(['portal_visible' => true, 'name' => 'Portrait']);
    $tom = Contact::factory()->create(['name' => 'Tom Meier', 'email' => 'tom@example.test']);
    $project->attachContact($tom, CaseContactRole::Primary);
    $thread = app(StartThread::class)($project, $tom, 'Termin', 'Hallo.');

    app(RemoveCaseContact::class)($project, $tom);

    $inbound = InboundMessage::create([
        'from_address' => 'tom@example.test',
        'to_address' => 'catchall@inbound.test',
        'subject' => 'Re: Termin',
        'body' => 'Nachtrag.',
        'state' => InboundMessageState::Triage,
        'reason' => 'sender_removed',
        'thread_id' => $thread->id,
        'contact_id' => $tom->id,
    ]);

    useSurface(Surface::API);
    $staff = staffMember(StaffRole::Admin);
    $bearer = 'Bearer '.$staff->createToken('test', [Capability::ManageMessages->value])->plainTextToken;

    $list = $this->withHeader('Authorization', $bearer)
        ->getJson('/api/inbox/threads')
        ->assertOk()
        ->json('data');

    expect(collect($list)->firstWhere('id', $thread->public_id)['who'])->toBe('Portrait');

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'attach-1')
        ->postJson("/api/inbox/messages/{$inbound->public_id}/attach", ['thread' => $thread->public_id])
        ->assertStatus(422);
});

it('excludes gap-period messages from DSGVO export after re-adding a removed contact', function () {
    Notification::fake();

    [$project, , $tom, $thread] = messagingPair();
    $staff = staffMember(StaffRole::Admin);

    app(PostMessage::class)($thread, $staff, 'Vor Entfernung.');
    app(RemoveCaseContact::class)($project, $tom);
    app(PostMessage::class)($thread, $staff, 'Waehrend Lücke.');

    $detachedExport = app(ExportContactDsgvoData::class)($tom);
    expect(collect($detachedExport['threads'][0]['messages'])->pluck('body')->all())
        ->toBe(['Ich bin auch dabei.', 'Vor Entfernung.']);

    $project->attachContact($tom, CaseContactRole::Partner);
    app(PostMessage::class)($thread, $staff, 'Nach Rückkehr.');

    $export = app(ExportContactDsgvoData::class)($tom);
    $bodies = collect($export['projects'][0]['threads'][0]['messages'])->pluck('body')->all();

    expect($bodies)->toBe(['Ich bin auch dabei.', 'Vor Entfernung.', 'Nach Rückkehr.']);
});

it('writes and records into the newest conversation somebody is still on when the newest belongs to a removed contact', function () {
    Notification::fake();
    Bus::fake();

    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $lena = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $tom = Contact::factory()->create(['name' => 'Tom Meier', 'email' => 'tom@example.test']);
    $project->attachContact($lena, CaseContactRole::Primary);
    $project->attachContact($tom, CaseContactRole::Partner);

    $lenasThread = app(StartThread::class)($project, $lena, 'Ablauf', 'Hallo Studio!');
    $tomsThread = app(StartThread::class)($project, $tom, 'Fotos', 'Und die Fotos?');
    $staff = staffMember(StaffRole::Admin);

    app(RemoveCaseContact::class)($project, $tom);

    $this->actingAs($staff, 'staff')
        ->post("/auftraege/{$project->public_id}/nachrichten", ['body' => 'Antwort ans Projekt.'])
        ->assertRedirect();

    $reply = Message::query()->where('body', 'Antwort ans Projekt.')->sole();
    expect($reply->thread_id)->toBe($lenasThread->id)
        ->and($reply->delivery_state)->toBe('sent');
    Bus::assertDispatched(SendMailNotification::class, fn (SendMailNotification $job) => $job->notification instanceof StaffReplyPosted && $job->notifiable->is($lena));
    Bus::assertNotDispatched(SendMailNotification::class, fn (SendMailNotification $job) => $job->notifiable->is($tom));

    $recorded = app(RecordMessage::class)($project, $lena, 'Am Telefon gesagt.', now()->subDay());
    expect($recorded->thread_id)->toBe($lenasThread->id)
        ->and($tomsThread->messages()->where('body', 'Am Telefon gesagt.')->exists())->toBeFalse();
});

it('refuses a studio reply when every conversation of the project belongs to removed contacts', function () {
    Bus::fake();

    [$project, , $tom] = messagingPair();
    $onlyTom = ClientCase::factory()->create(['portal_visible' => true]);
    $onlyTom->attachContact($tom, CaseContactRole::Primary);
    app(StartThread::class)($onlyTom, $tom, 'Allein', 'Hallo.');
    $staff = staffMember(StaffRole::Admin);

    app(RemoveCaseContact::class)($onlyTom, $tom);

    $this->actingAs($staff, 'staff')
        ->post("/auftraege/{$onlyTom->public_id}/nachrichten", ['body' => 'Ins Leere.'])
        ->assertSessionHasErrors('body');

    useSurface(Surface::API);
    $bearer = 'Bearer '.$staff->createToken('test', [Capability::ManageMessages->value])->plainTextToken;
    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'reply-empty-project-1')
        ->postJson("/api/cases/{$onlyTom->public_id}/messages/send", ['body' => 'Ins Leere API.'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('body');

    expect(Message::query()->whereIn('body', ['Ins Leere.', 'Ins Leere API.'])->exists())->toBeFalse();
    Bus::assertNotDispatched(SendMailNotification::class);
});

it('refuses inbox and API replies to a thread with no active contact participants', function () {
    Bus::fake();

    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $tom = Contact::factory()->create(['name' => 'Tom Meier', 'email' => 'tom@example.test']);
    $project->attachContact($tom, CaseContactRole::Primary);
    $thread = app(StartThread::class)($project, $tom, 'Allein', 'Hallo.');
    $staff = staffMember(StaffRole::Admin);

    app(RemoveCaseContact::class)($project, $tom);

    $this->actingAs($staff, 'staff')
        ->post("/posteingang/unterhaltung/{$thread->public_id}/antwort", ['body' => 'Inbox ins Leere.'])
        ->assertSessionHasErrors('body');

    useSurface(Surface::API);
    $bearer = 'Bearer '.$staff->createToken('test', [Capability::ManageMessages->value])->plainTextToken;
    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'inbox-reply-removed-1')
        ->postJson("/api/inbox/threads/{$thread->public_id}/reply", ['body' => 'API Inbox ins Leere.'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('body');

    expect(Message::query()->whereIn('body', ['Inbox ins Leere.', 'API Inbox ins Leere.'])->exists())->toBeFalse();
    Bus::assertNotDispatched(SendMailNotification::class);
});

it('reaches a remaining active project contact even when only a removed contact had started a thread, and avoids orphan studio threads', function () {
    Notification::fake();
    Bus::fake();

    $project = ClientCase::factory()->create(['portal_visible' => true, 'name' => 'Hochzeit Lena & Tom']);
    $lena = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $tom = Contact::factory()->create(['name' => 'Tom Meier', 'email' => 'tom@example.test']);
    $project->attachContact($lena, CaseContactRole::Primary);
    $project->attachContact($tom, CaseContactRole::Partner);

    $tomsThread = app(StartThread::class)($project, $tom, 'Toms Frage', 'Nur Tom schrieb.');
    $staff = staffMember(StaffRole::Admin);

    app(RemoveCaseContact::class)($project, $tom);

    $this->actingAs($staff, 'staff')
        ->post("/auftraege/{$project->public_id}/nachrichten", ['body' => 'Nachricht an Lena.'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $reply = Message::query()->where('body', 'Nachricht an Lena.')->sole();
    expect($reply->thread_id)->not->toBe($tomsThread->id)
        ->and($reply->delivery_state)->toBe('sent');
    Bus::assertDispatched(SendMailNotification::class, fn (SendMailNotification $job) => $job->notification instanceof StaffReplyPosted && $job->notifiable->is($lena));
    Bus::assertNotDispatched(SendMailNotification::class, fn (SendMailNotification $job) => $job->notifiable->is($tom));

    // Recording multiple studio messages reuses the active thread instead of spawning orphan threads.
    $countBefore = $project->threads()->count();
    app(RecordMessage::class)($project, $staff, 'Studio Notiz 1', now()->subHours(2));
    app(RecordMessage::class)($project, $staff, 'Studio Notiz 2', now()->subHour());
    expect($project->threads()->count())->toBe($countBefore);
});

it('refuses attaching a catch-all or dmarc_unverified mail from a removed contact email with null contact_id', function () {
    Notification::fake();

    [$project, $lena, $tom, $thread] = messagingPair();
    $staff = staffMember(StaffRole::Admin);
    app(RemoveCaseContact::class)($project, $tom);

    $catchAll = InboundMessage::create([
        'from_address' => 'tom@example.test',
        'to_address' => 'catchall@inbound.test',
        'subject' => 'Re: Ablauf',
        'body' => 'Toms Catch-All ohne contact_id.',
        'state' => InboundMessageState::Triage,
        'reason' => 'dmarc_unverified',
        'thread_id' => null,
        'contact_id' => null,
    ]);

    $this->actingAs($staff, 'staff')
        ->post("/posteingang/{$catchAll->public_id}/zuordnen", ['thread' => $thread->public_id])
        ->assertStatus(422);

    useSurface(Surface::API);
    $bearer = 'Bearer '.$staff->createToken('test', [Capability::ManageMessages->value])->plainTextToken;
    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'attach-catchall-removed-1')
        ->postJson("/api/inbox/messages/{$catchAll->public_id}/attach", ['thread' => $thread->public_id])
        ->assertStatus(422);

    expect($thread->messages()->where('body', 'Toms Catch-All ohne contact_id.')->exists())->toBeFalse()
        ->and($catchAll->fresh()->state)->toBe(InboundMessageState::Triage);
});

it('opens a participant gap when filing a projectless thread of a removed contact onto a project', function () {
    Bus::fake();
    Notification::fake();

    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $lena = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $tom = Contact::factory()->create(['name' => 'Tom Meier', 'email' => 'tom@example.test']);
    $project->attachContact($lena, CaseContactRole::Primary);

    $projectless = app(StartThread::class)(null, $tom, 'Allgemeine Frage', 'Hallo vorab.');
    app(AttachThreadToCase::class)($projectless, $project);

    $participant = $projectless->participants()->where('contact_id', $tom->id)->sole();
    expect($participant->isActive())->toBeFalse()
        ->and($project->activeThread()->first())->toBeNull();
});

it('marks a staff message as failed when nobody is left to receive it', function () {
    Bus::fake();

    [$project, $lena, $tom, $thread] = messagingPair();
    $staff = staffMember(StaffRole::Admin);

    $message = app(PostMessage::class)($thread, $staff, 'Geplant.', now()->addHour());
    app(RemoveCaseContact::class)($project, $lena);
    app(RemoveCaseContact::class)($project, $tom);

    (new SendScheduledMessage($message, $message->scheduled_for->toIso8601String()))->handle(app(SendStaffReply::class));

    expect($message->fresh()->delivery_state)->toBe('failed');
});

it('refuses attaching a removed sender mail onto a thread under another active contact name', function () {
    Notification::fake();

    [$project, $lena, $tom, $thread] = messagingPair();
    $staff = staffMember(StaffRole::Admin);
    app(RemoveCaseContact::class)($project, $tom);

    $inbound = InboundMessage::create([
        'from_address' => 'tom@example.test',
        'to_address' => 'catchall@inbound.test',
        'subject' => 'Re: Ablauf',
        'body' => 'Toms Text darf nicht unter Lenas Namen stehen.',
        'state' => InboundMessageState::Triage,
        'reason' => 'sender_removed',
        'thread_id' => $thread->id,
        'contact_id' => $tom->id,
    ]);

    $this->actingAs($staff, 'staff')
        ->post("/posteingang/{$inbound->public_id}/zuordnen", ['thread' => $thread->public_id])
        ->assertStatus(422);

    useSurface(Surface::API);
    $bearer = 'Bearer '.$staff->createToken('test', [Capability::ManageMessages->value])->plainTextToken;
    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'attach-removed-1')
        ->postJson("/api/inbox/messages/{$inbound->public_id}/attach", ['thread' => $thread->public_id])
        ->assertStatus(422);

    expect($thread->messages()->where('body', 'Toms Text darf nicht unter Lenas Namen stehen.')->exists())->toBeFalse()
        ->and($inbound->fresh()->state)->toBe(InboundMessageState::Triage);
});

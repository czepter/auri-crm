<?php

use App\Crm\Models\ClientCase;
use App\Engagement\Actions\PostMessage;
use App\Engagement\Actions\SendStaffReply;
use App\Engagement\Jobs\SendScheduledMessage;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
use App\Engagement\Notifications\StaffReplyPosted;
use App\Enums\StaffRole;
use App\Notifications\Jobs\SendMailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function scheduledThread(): Thread
{
    $project = bookedContactProject();
    $project->contacts()->sole()->update(['email' => 'lena@example.test']);

    $thread = Thread::factory()->for($project, 'case')->create();
    $thread->participants()->create(['contact_id' => $project->contacts()->sole()->id]);

    return $thread;
}

it('sends through the same path when the job fires', function () {
    Notification::fake();
    Bus::fake();

    $thread = scheduledThread();
    $when = now()->addDay();
    $message = app(PostMessage::class)($thread, staffMember(StaffRole::Admin), 'Später.', $when);

    (new SendScheduledMessage($message, $when->toIso8601String()))->handle(app(SendStaffReply::class));

    expect($message->fresh()->delivery_state)->toBe('sent')
        ->and($message->fresh()->email_message_id)->not->toBeNull();
});

it('sends nothing when the message was cancelled before its job fired', function () {
    Notification::fake();
    // phpunit.xml pins QUEUE_CONNECTION=sync, and the sync driver runs a
    // delayed job immediately — so every test that needs to observe the
    // pending state has to hold the job itself.
    Bus::fake();

    $thread = scheduledThread();
    $when = now()->addDay();
    $message = app(PostMessage::class)($thread, staffMember(StaffRole::Admin), 'Doch nicht.', $when);
    $id = $message->id;

    $message->delete();

    (new SendScheduledMessage($message, $when->toIso8601String()))->handle(app(SendStaffReply::class));

    Notification::assertNothingSent();
    expect(Message::find($id))->toBeNull();
});

it('lets a stale job expire silently when the message was rescheduled', function () {
    Notification::fake();
    Bus::fake();

    $thread = scheduledThread();
    $original = now()->addDay();
    $message = app(PostMessage::class)($thread, staffMember(StaffRole::Admin), 'Verschoben.', $original);

    $message->update(['scheduled_for' => now()->addWeek()]);

    // The job dispatched for the original time finds a row that no longer
    // agrees with it, and does nothing rather than sending early.
    (new SendScheduledMessage($message, $original->toIso8601String()))->handle(app(SendStaffReply::class));

    Notification::assertNothingSent();
    expect($message->fresh()->delivery_state)->toBeNull();
});

it('never sends one message twice, however often its job runs', function () {
    Notification::fake();
    Bus::fake();

    $thread = scheduledThread();
    $when = now()->addDay();
    $message = app(PostMessage::class)($thread, staffMember(StaffRole::Admin), 'Einmal.', $when);
    $send = app(SendStaffReply::class);

    (new SendScheduledMessage($message, $when->toIso8601String()))->handle($send);
    (new SendScheduledMessage($message, $when->toIso8601String()))->handle($send);

    // Counted on the queue, not at the mailer: MailTransport dispatches the
    // send rather than performing it, and Bus::fake() holds it here.
    Bus::assertDispatchedTimes(SendMailNotification::class, 1);
    Bus::assertDispatched(
        SendMailNotification::class,
        fn (SendMailNotification $job) => $job->notification instanceof StaffReplyPosted,
    );
});

// --- the screen ---------------------------------------------------------

it('cancels a pending message from the thread screen, and only a pending one', function () {
    Notification::fake();
    Bus::fake();

    $thread = scheduledThread();
    $pending = app(PostMessage::class)($thread, staffMember(StaffRole::Admin), 'Wartet.', now()->addDay());
    $sent = app(PostMessage::class)($thread, staffMember(StaffRole::Admin), 'Ist raus.');

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->delete("/auftraege/{$thread->case->public_id}/nachrichten/{$pending->public_id}")
        ->assertRedirect();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->delete("/auftraege/{$thread->case->public_id}/nachrichten/{$sent->public_id}")
        ->assertStatus(422);

    expect(Message::find($pending->id))->toBeNull()
        ->and(Message::find($sent->id))->not->toBeNull();
});

it('answers 404 rather than 422 when cancelling a message belonging to another case', function () {
    Notification::fake();
    Bus::fake();

    $thread = scheduledThread();
    $otherCase = ClientCase::factory()->booked()->create();
    $sent = app(PostMessage::class)($thread, staffMember(StaffRole::Admin), 'Schon gesendet.');

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->delete("/auftraege/{$otherCase->public_id}/nachrichten/{$sent->public_id}")
        ->assertNotFound();

    expect(Message::find($sent->id))->not->toBeNull();
});

<?php

namespace App\Engagement\Actions;

use App\Crm\Models\ClientCase;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
use App\Engagement\Models\ThreadParticipant;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * P-04 (#223): the studio's side of a thread that started without a booking.
 * "Do you still have anything free in autumn?" becomes a wedding, and the
 * conversation that led there belongs on it.
 *
 * One direction only. A thread that already names a project is not moved to
 * a different one and not detached — the messages on it were written about
 * that order, and re-pointing them would rewrite what was said rather than
 * file it.
 */
class AttachThreadToCase
{
    public function __invoke(Thread $thread, ClientCase $project): Thread
    {
        if ($thread->case_id !== null) {
            throw new LogicException('This thread already belongs to a booking; a conversation is filed once, never moved.');
        }

        return DB::transaction(function () use ($thread, $project) {
            $thread->update(['case_id' => $project->id]);

            $allowedContactIds = $project->contacts()
                ->wherePivot('role', '!=', 'Beschenkt')
                ->pluck('contacts.id')
                ->all();

            $afterMessageId = (int) (Message::query()->where('thread_id', $thread->id)->max('id') ?? 0);

            $thread->participants()
                ->whereNotNull('contact_id')
                ->when($allowedContactIds !== [], fn ($q) => $q->whereNotIn('contact_id', $allowedContactIds))
                ->get()
                ->each(function (ThreadParticipant $participant) use ($afterMessageId) {
                    if ($participant->gaps()->whereNull('ended_at')->exists()) {
                        return;
                    }

                    $participant->gaps()->create([
                        'started_at' => now(),
                        'after_message_id' => $afterMessageId,
                    ]);
                });

            return $thread;
        });
    }
}

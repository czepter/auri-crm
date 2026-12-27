<?php

namespace App\Engagement\Actions;

use App\Engagement\Models\Thread;
use Carbon\CarbonInterface;

/**
 * AURIC-147: a note „Sache geklärt“ files the case's conversations as
 * erledigt up to the moment it was written; a message after it reopens
 * its thread as usual.
 */
class CloseSettledThreads
{
    public function __invoke(int $caseId, CarbonInterface $until): void
    {
        Thread::query()
            ->where('case_id', $caseId)
            ->with('latestMessage')
            ->get()
            ->filter(fn (Thread $thread) => $thread->latestMessage !== null && $thread->latestMessage->created_at->lte($until))
            ->each(fn (Thread $thread) => $thread->forceFill(['closed_message_id' => $thread->latestMessage->id])->save());
    }
}

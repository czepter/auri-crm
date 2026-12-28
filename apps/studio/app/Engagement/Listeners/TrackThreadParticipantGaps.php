<?php

namespace App\Engagement\Listeners;

use App\Crm\Events\CaseContactAttached;
use App\Crm\Events\CaseContactRemoved;
use App\Engagement\Models\Message;
use App\Engagement\Models\ThreadParticipant;

class TrackThreadParticipantGaps
{
    public function handleRemoved(CaseContactRemoved $event): void
    {
        $participants = ThreadParticipant::query()
            ->where('contact_id', $event->contact->id)
            ->whereHas('thread', fn ($query) => $query->where('case_id', $event->case->id))
            ->get();

        foreach ($participants as $participant) {
            if ($participant->gaps()->whereNull('ended_at')->exists()) {
                continue;
            }

            $participant->gaps()->create([
                'started_at' => now(),
                'after_message_id' => (int) (Message::query()->where('thread_id', $participant->thread_id)->max('id') ?? 0),
            ]);
        }
    }

    public function handleAttached(CaseContactAttached $event): void
    {
        $participants = ThreadParticipant::query()
            ->where('contact_id', $event->contact->id)
            ->whereHas('thread', fn ($query) => $query->where('case_id', $event->case->id))
            ->get();

        foreach ($participants as $participant) {
            $gap = $participant->gaps()->whereNull('ended_at')->first();

            if ($gap === null) {
                continue;
            }

            $gap->forceFill([
                'ended_at' => now(),
                'until_message_id' => (int) (Message::query()->where('thread_id', $participant->thread_id)->max('id') ?? 0),
            ])->save();
        }
    }
}

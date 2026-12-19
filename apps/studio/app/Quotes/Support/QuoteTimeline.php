<?php

namespace App\Quotes\Support;

use App\Documents\Data\TimelineEntryData;
use App\Models\AuditLog;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;

class QuoteTimeline
{
    /** @return list<TimelineEntryData> */
    public function __invoke(Quote $quote): array
    {
        $entries = [TimelineEntryData::at('created', $quote->created_at)];

        if ($quote->sent_at !== null) {
            $entries[] = TimelineEntryData::at('sent', $quote->sent_at, $quote->sent_channel === null ? null : __('quotes.sentVia.'.($quote->sent_channel === 'mail' ? 'mail' : 'self')));
        }

        $views = $quote->views()->get();

        if ($views->isNotEmpty()) {
            $entries[] = TimelineEntryData::at('viewed', $views->max('viewed_at'), count: $views->count(), id: 'views');
        }

        $followUps = AuditLog::query()->where('event', 'quote.followed_up')->where('subject', $quote->public_id)->get();

        foreach ($followUps as $log) {
            $entries[] = TimelineEntryData::at('followedUp', $log->created_at);
        }

        if ($quote->accepted_at !== null) {
            $entries[] = TimelineEntryData::at('accepted', $quote->accepted_at, id: 'accepted');
        }

        $contact = $quote->status === QuoteStatus::Sent ? $quote->case->primaryContact() : null;

        return [
            ...filled($contact?->email) ? [TimelineEntryData::next('followUp', "/angebote/{$quote->public_id}/nachfassen")] : [],
            ...TimelineEntryData::newestFirst($entries),
        ];
    }
}

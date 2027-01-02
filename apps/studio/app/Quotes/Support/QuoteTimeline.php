<?php

namespace App\Quotes\Support;

use App\Documents\Data\TimelineEntryData;
use App\Models\AuditLog;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Carbon\CarbonInterface;

class QuoteTimeline
{
    /** @return list<TimelineEntryData> */
    public function __invoke(Quote $quote, ?CarbonInterface $plannedReminderAt = null): array
    {
        $entries = [TimelineEntryData::at('created', $quote->created_at)];

        if ($quote->sent_at !== null) {
            $entries[] = TimelineEntryData::at('sent', $quote->sent_at, $quote->sent_channel === null ? null : __('quotes.sentVia.'.($quote->sent_channel === 'mail' ? 'mail' : 'self')));
        }

        $views = $quote->views()->where('counts', true)->get();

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

        $planned = [];

        if ($quote->status === QuoteStatus::Sent) {
            $contact = $quote->case->primaryContact();

            if (filled($contact?->email)) {
                $planned[] = TimelineEntryData::next('followUp', "/angebote/{$quote->public_id}/nachfassen");
            }

            if ($plannedReminderAt !== null) {
                $planned[] = new TimelineEntryData('reminderPlanned', on: $plannedReminderAt->toIso8601String(), next: true);
            }

            if ($quote->valid_until !== null) {
                $planned[] = new TimelineEntryData('expires', on: $quote->valid_until->toDateString(), next: true);
            }
        }

        return [
            ...$planned,
            ...TimelineEntryData::newestFirst($entries),
        ];
    }
}

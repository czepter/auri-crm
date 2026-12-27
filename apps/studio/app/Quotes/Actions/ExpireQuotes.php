<?php

namespace App\Quotes\Actions;

use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\AuditLogger;

class ExpireQuotes
{
    /** @return int quotes newly expired */
    public function __invoke(): int
    {
        $count = 0;

        Quote::query()
            ->own()
            ->where('status', QuoteStatus::Sent)
            ->whereDate('valid_until', '<', today())
            ->each(function (Quote $quote) use (&$count) {
                $quote->update(['status' => QuoteStatus::Expired]);

                AuditLogger::record(
                    event: 'quote.expired',
                    subject: $quote->public_id,
                    projectId: $quote->case_id,
                );

                $count++;
            });

        return $count;
    }
}

<?php

namespace App\Quotes\Actions;

use App\Crm\Models\ClientCase;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Booking with the studio's yes to an open quote, both or neither. Accept comes
 * first: the payment plan made on booking needs an accepted quote.
 */
class AcceptQuoteAndBook
{
    public function __construct(private readonly AcceptQuoteByStudio $accept) {}

    /** @param  Closure(): mixed  $book */
    public function __invoke(ClientCase $case, ?string $quoteId, Closure $book): void
    {
        DB::transaction(function () use ($case, $quoteId, $book) {
            if ($quoteId !== null && Gate::allows('manageQuotes', $case)) {
                $quote = Quote::query()->own()->where('case_id', $case->id)->where('public_id', $quoteId)->lockForUpdate()->first();

                // A double click finds both already done.
                if ($quote?->status === QuoteStatus::Accepted && $case->fresh()->isBooked()) {
                    return;
                }

                if ($quote?->status !== QuoteStatus::Sent) {
                    throw ValidationException::withMessages(['quote' => __('quotes.notOpen')]);
                }

                ($this->accept)($quote);
            }

            $book();
        });
    }
}

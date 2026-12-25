<?php

namespace App\Quotes\Actions;

use App\Models\User;
use App\Quotes\Models\Quote;
use Illuminate\Validation\ValidationException;

/** A yes the client gave the studio by phone or mail. */
class AcceptQuoteByStudio
{
    public function __construct(private readonly AcceptQuote $accept) {}

    public function __invoke(Quote $quote, User $actor): Quote
    {
        $contact = $quote->case->primaryContact()
            ?? throw ValidationException::withMessages(['quote' => __('quotes.noPrimaryContact')]);

        return ($this->accept)($quote, $contact, null, via: 'staff', actor: $actor);
    }
}

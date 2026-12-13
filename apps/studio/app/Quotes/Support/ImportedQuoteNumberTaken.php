<?php

namespace App\Quotes\Support;

use App\Quotes\Models\Quote;
use RuntimeException;

/** An import with this number exists under other figures. */
final class ImportedQuoteNumberTaken extends RuntimeException
{
    public function __construct(public readonly Quote $existing)
    {
        parent::__construct(__('quotes.importNumberExists', ['number' => $existing->number]));
    }
}

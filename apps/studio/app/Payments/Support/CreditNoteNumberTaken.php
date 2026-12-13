<?php

namespace App\Payments\Support;

use App\Payments\Models\CreditNote;
use RuntimeException;

/** An imported credit note with this number exists under other figures. */
final class CreditNoteNumberTaken extends RuntimeException
{
    public function __construct(public readonly CreditNote $existing)
    {
        parent::__construct(__('payments.importCreditNoteNumberExists', ['number' => $existing->number]));
    }
}

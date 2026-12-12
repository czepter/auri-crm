<?php

namespace App\Payments\Support;

use App\Payments\Models\Invoice;
use RuntimeException;

/** An import with this number exists under other figures. */
final class ImportNumberTaken extends RuntimeException
{
    public function __construct(public readonly Invoice $existing)
    {
        parent::__construct(__('payments.importNumberExists', ['number' => $existing->number]));
    }
}

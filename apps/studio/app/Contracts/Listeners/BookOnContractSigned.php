<?php

namespace App\Contracts\Listeners;

use App\Contracts\Events\ContractSigned;
use App\Crm\Actions\BookCase;
use App\Crm\Enums\BookedVia;

class BookOnContractSigned
{
    public function __construct(private readonly BookCase $book) {}

    public function handle(ContractSigned $event): void
    {
        ($this->book)($event->contract->case, via: BookedVia::Contract);
    }
}

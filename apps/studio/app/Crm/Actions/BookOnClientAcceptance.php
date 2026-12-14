<?php

namespace App\Crm\Actions;

use App\Crm\Enums\BookedVia;
use App\Crm\Models\ClientCase;

class BookOnClientAcceptance
{
    public function __construct(private readonly BookCase $book) {}

    public function __invoke(ClientCase $project): void
    {
        // With a contract, the signature books instead.
        if ($project->contracts()->exists()) {
            return;
        }

        ($this->book)($project, via: BookedVia::Quote);
    }
}

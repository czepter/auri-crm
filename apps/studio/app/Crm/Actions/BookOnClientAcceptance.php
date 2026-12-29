<?php

namespace App\Crm\Actions;

use App\Crm\Models\ClientCase;

class BookOnClientAcceptance
{
    public function __invoke(ClientCase $project): void
    {
        // PO decision (AURIC-815): client acceptance keeps the inquiry open until
        // an admin books it in the studio.
    }
}

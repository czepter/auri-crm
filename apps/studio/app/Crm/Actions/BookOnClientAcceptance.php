<?php

namespace App\Crm\Actions;

use App\Crm\Enums\BookedVia;
use App\Crm\Models\ClientCase;
use App\Enums\ContractMode;
use App\Models\StudioSettings;

class BookOnClientAcceptance
{
    public function __construct(private readonly BookCase $book) {}

    public function __invoke(ClientCase $project): void
    {
        // With a contract, the signature books instead; under "always" one is
        // due even before the studio has drawn it up.
        $mode = StudioSettings::current()->contractMode();
        if ($mode === ContractMode::Always || ($mode === ContractMode::OnDemand && $project->contracts()->exists())) {
            return;
        }

        ($this->book)($project, via: BookedVia::Quote);
    }
}

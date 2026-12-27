<?php

namespace App\Support;

/**
 * Automation drafts, Integration holds the provider and sits to its right in
 * tests/Arch/LayeringTest.php; AppServiceProvider binds Integration's
 * ImproveDraft here.
 */
interface DraftImprover
{
    public function __invoke(string $studioId, string $text): DraftImprovement;
}

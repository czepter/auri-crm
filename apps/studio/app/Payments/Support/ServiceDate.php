<?php

namespace App\Payments\Support;

use App\Crm\Models\ClientCase;
use Carbon\CarbonImmutable;

class ServiceDate
{
    /** The handover of the pictures, else the shoot. */
    public function known(?ClientCase $project): ?CarbonImmutable
    {
        if ($project === null) {
            return null;
        }

        $handedOver = $project->galleries()
            ->whereNull('unpublished_at')
            ->with('versions')
            ->get()
            ->map(fn ($gallery) => $gallery->versions->min('published_at'))
            ->filter()
            ->max();

        return CarbonImmutable::make($handedOver ?? $project->primaryShoot?->date);
    }

    /** Never the invoice date: without a known date the studio has to name one. */
    public function for(?ClientCase $project, ?string $given): ?CarbonImmutable
    {
        return $given === null ? $this->known($project) : CarbonImmutable::parse($given);
    }
}

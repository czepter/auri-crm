<?php

namespace App\Payments\Support;

use App\Crm\Models\ClientCase;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

final class ServiceDate
{
    /** The handover of the pictures, else the shoot. */
    public static function known(?ClientCase $project): ?CarbonImmutable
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

    public static function for(?ClientCase $project, ?string $given, CarbonInterface $issuedAt): CarbonImmutable
    {
        return CarbonImmutable::parse($given ?? (self::known($project) ?? $issuedAt)->toDateString());
    }
}

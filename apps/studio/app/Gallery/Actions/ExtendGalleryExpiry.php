<?php

namespace App\Gallery\Actions;

use App\Gallery\Models\Gallery;
use App\Models\StudioSettings;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\LiveUpdate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExtendGalleryExpiry
{
    public function __invoke(Gallery $gallery, ?int $days, ?string $expiresAt, ?User $actor): Gallery
    {
        $today = CarbonImmutable::parse(
            now(StudioSettings::current()->localTimezone())->toDateString(),
            'UTC',
        );

        if ($expiresAt !== null) {
            $target = CarbonImmutable::parse($expiresAt, 'UTC')->startOfDay();

            if ($target->lessThan($today)) {
                throw ValidationException::withMessages([
                    'expires_at' => __('validation.after_or_equal', ['attribute' => 'expires_at', 'date' => $today->toDateString()]),
                ]);
            }
        }

        $updated = DB::transaction(function () use ($gallery, $days, $expiresAt, $today, $actor): Gallery {
            $locked = Gallery::query()->whereKey($gallery->id)->lockForUpdate()->firstOrFail();
            $previous = $locked->expires_at?->utc()->toDateString();

            if ($expiresAt !== null) {
                $newDate = CarbonImmutable::parse($expiresAt, 'UTC')->toDateString();
            } else {
                $current = $locked->expires_at?->utc()->startOfDay();
                $base = $current !== null && $current->greaterThan($today) ? $current : $today;
                $newDate = $base->addDays((int) $days)->toDateString();
            }

            if ($previous !== $newDate) {
                $locked->update(['expires_at' => $newDate]);

                AuditLogger::record(
                    event: 'gallery.expiry_extended',
                    actor: $actor,
                    context: ['from' => $previous, 'to' => $newDate],
                    subject: $locked->public_id,
                    projectId: $locked->case_id,
                );
            }

            return $locked->fresh();
        });

        LiveUpdate::publish();

        return $updated;
    }
}

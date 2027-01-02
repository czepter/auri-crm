<?php

namespace App\Gallery\Actions;

use App\Gallery\Jobs\BuildZip;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Support\GalleryDownloadGate;
use App\Media\Enums\ZipBuildScope;
use App\Media\Enums\ZipBuildSize;
use App\Media\Enums\ZipBuildStatus;
use App\Media\Models\ZipBuild;
use App\Media\Models\ZipBuildWaiter;
use Illuminate\Support\Str;

/**
 * "Bilder vorbereiten", für Portal und Betrachter gleich. Reuses a Ready build
 * rather than making a second archive of the same bytes; a Failed one is
 * rebuilt, and anything older than $freshHours is rebuilt too, because its
 * parts are stale.
 */
class StartZipBuild
{
    public function __construct(private readonly NotifyZipWaiters $notify) {}

    public function __invoke(
        GalleryVersion $version,
        ZipBuildSize $size,
        ?GalleryList $list,
        ?string $waiterEmail,
        int $freshHours,
        bool $guests = false,
        bool $enforceSizeGate = true,
    ): void {
        if ($enforceSizeGate) {
            abort_unless(GalleryDownloadGate::allowsSize($version->gallery, $size), 422);
        }

        $build = ZipBuild::query()->firstOrNew([
            'gallery_version_id' => $version->id,
            'scope' => $list === null ? ZipBuildScope::All : ZipBuildScope::ListSelection,
            'size' => $size,
            'gallery_list_id' => $list?->id,
            'guests' => $guests,
        ]);

        if ($build->exists && $build->status === ZipBuildStatus::Ready && $build->updated_at->gt(now()->subHours($freshHours))) {
            // Ein fertiges Archiv löst keine Mail mehr aus; wer jetzt fragt, bekommt sie sofort.
            if ($waiterEmail !== null) {
                $this->wait($build, $version->gallery, $waiterEmail);
                ($this->notify)($build);
            }

            return;
        }

        // Ein laufender Build wird weder neu gestartet noch seine Teile gelöscht; nach dem
        // media.zip-Timeout gilt er als tot.
        $running = $build->exists && $build->status === ZipBuildStatus::Building
            && $build->updated_at->gt(now()->subSeconds(config('horizon.defaults.supervisor-media-zip.timeout')));

        $attempt = null;

        if (! $running) {
            $attempt = Str::lower((string) Str::ulid());
            $build->fill(['status' => ZipBuildStatus::Building, 'error' => null, 'attempt' => $attempt])->save();
            $build->parts()->delete();
        }

        // Ein ZipBuild gehört niemandem — zwei Gäste, die dasselbe anfordern,
        // teilen sich die Bände —, also hängt die Zustelladresse an einer
        // eigenen Zeile und nicht am Bau.
        if ($waiterEmail !== null) {
            $this->wait($build, $version->gallery, $waiterEmail);
        }

        if (! $running) {
            BuildZip::dispatch($build, $attempt);
        }
    }

    // notified_at zurück: wer nach einem Neubau oder ein zweites Mal fragt, will auch wieder Bescheid.
    private function wait(ZipBuild $build, Gallery $gallery, string $email): void
    {
        ZipBuildWaiter::query()->updateOrCreate([
            'zip_build_id' => $build->id,
            'gallery_guest_id' => GalleryGuest::forGallery($gallery, $email)->id,
        ], ['notified_at' => null]);
    }
}

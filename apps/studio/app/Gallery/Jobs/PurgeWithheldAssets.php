<?php

namespace App\Gallery\Jobs;

use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Support\WithheldAssets;
use App\Media\Enums\ZipBuildStatus;
use App\Media\Models\Asset;
use App\Media\Models\AssetDerivative;
use App\Media\Models\ZipBuild;
use App\Media\Models\ZipBuildPart;
use App\Media\Support\ImageVariant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Löscht die Objekte zurückgehaltener Bilder: Original, Derivate, die ZIPs,
 * die sie enthalten, und zuletzt die verkleinerten Fassungen. Die Zeilen
 * bleiben, Fassungen, Favoriten und Kommentare verweisen auf die Schlüssel.
 */
class PurgeWithheldAssets implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    /** @param  list<int>  $assetIds */
    public function __construct(public readonly array $assetIds)
    {
        $this->onQueue('media.ingest');
    }

    /**
     * Zweimal, aus demselben Grund wie PurgeGalleryObjects.
     *
     * @param  iterable<Asset>  $assets
     */
    public static function dispatchFor(Gallery $gallery, iterable $assets): void
    {
        $assets = collect($assets);
        $withheld = WithheldAssets::keys($gallery, $assets->pluck('key')->filter()->values()->all());
        $ids = $assets->whereIn('key', $withheld)->pluck('id')->values()->all();

        if ($ids === []) {
            return;
        }

        dispatch(new self($ids))->afterCommit();
        dispatch(new self($ids))->afterCommit()->delay(PurgeGalleryObjects::SECOND_RUN_DELAY);
    }

    public function handle(): void
    {
        $disk = Storage::disk('media');
        $assets = Asset::query()->withoutGlobalScopes()->whereKey($this->assetIds)
            ->with([
                'gallery' => fn ($query) => $query->withoutGlobalScopes(),
                'derivatives' => fn ($query) => $query->withoutGlobalScopes(),
            ])
            ->get();
        $done = true;
        $variants = [];

        foreach ($assets->groupBy('gallery_id') as $group) {
            $gallery = $group->first()->gallery;
            $withheld = WithheldAssets::keys($gallery, $group->pluck('key')->filter()->values()->all());

            if ($withheld === []) {
                continue;
            }

            foreach ($group->whereIn('key', $withheld) as $asset) {
                $done = $this->deleteObjects($disk, $asset) && $done;
            }

            $done = $this->deleteZips($disk, $gallery, $withheld) && $done;
            array_push($variants, ...$withheld);
        }

        // Nach den Originalen, wie in PurgeGalleryObjects.
        $done = ImageVariant::purgeKeys($disk, $variants) && $done;

        if (! $done) {
            throw new RuntimeException('Cannot delete the objects of assets '.implode(', ', $this->assetIds));
        }
    }

    /** Ein Schlüssel, den noch eine andere Zeile führt, bleibt. */
    private function deleteObjects(FilesystemAdapter $disk, Asset $asset): bool
    {
        $keys = $asset->derivatives
            ->reject(fn (AssetDerivative $derivative) => AssetDerivative::query()->withoutGlobalScopes()
                ->where('key', $derivative->key)->whereKeyNot($derivative->id)->exists())
            ->pluck('key');

        if (! Asset::query()->withoutGlobalScopes()->where('key', $asset->key)->whereKeyNot($asset->id)->exists()) {
            $keys->push($asset->key);
        }

        return $keys->isEmpty() || $disk->delete($keys->all());
    }

    /** @param  list<string>  $withheld */
    private function deleteZips(FilesystemAdapter $disk, Gallery $gallery, array $withheld): bool
    {
        $versions = GalleryVersion::query()->withoutGlobalScopes()->where('gallery_id', $gallery->id)->get(['id', 'assets'])
            ->filter(fn (GalleryVersion $version) => array_intersect(WithheldAssets::keysOf($version->assets), $withheld) !== []);
        $done = true;

        foreach (ZipBuild::query()->withoutGlobalScopes()->whereIn('gallery_version_id', $versions->pluck('id'))->get() as $build) {
            // Zuerst: ein laufender Bau schreibt danach nichts mehr.
            $build->update(['status' => ZipBuildStatus::Stale]);

            $parts = ZipBuildPart::query()->withoutGlobalScopes()->where('zip_build_id', $build->id)->pluck('key')->all();
            $done = ($parts === [] || $disk->delete($parts)) && $done;
            // Das Verzeichnis nimmt auch die Teile toter Versuche.
            $done = $disk->deleteDirectory("galleries/{$gallery->tenant_id}/{$gallery->public_id}/zips/{$build->public_id}") && $done;
        }

        return $done;
    }
}

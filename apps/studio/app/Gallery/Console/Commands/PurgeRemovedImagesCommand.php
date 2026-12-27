<?php

namespace App\Gallery\Console\Commands;

use App\Gallery\Jobs\PurgeWithheldAssets;
use App\Gallery\Support\WithheldAssets;
use App\Media\Models\Asset;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * AURIC-440: Bilder, die vor dem Fix gelöscht wurden. Läuft nur von Hand;
 * ohne --delete bleibt alles liegen.
 */
class PurgeRemovedImagesCommand extends Command
{
    protected $signature = 'galleries:removed-images {--delete : Dateien dieser Bilder entfernen}';

    protected $description = 'Listet gelöschte Galeriebilder, deren Dateien noch liegen';

    public function handle(): int
    {
        $assets = $this->leftovers();
        $failed = false;

        if ($this->option('delete') && $assets->isNotEmpty()) {
            try {
                PurgeWithheldAssets::dispatchSync($assets->pluck('id')->all());
            } catch (Throwable $e) {
                report($e);
                $this->error($e->getMessage());
                $failed = true;
            }
        }

        foreach ($assets as $asset) {
            $state = match (true) {
                ! $this->option('delete') => 'removed',
                $this->stored($asset) => 'kept',
                default => 'deleted',
            };

            $this->line("{$state}: {$asset->tenant_id} {$asset->gallery->public_id} {$asset->public_id} {$asset->key}");
        }

        $this->line("{$assets->count()} images");

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return Collection<int, Asset> */
    private function leftovers(): Collection
    {
        return Asset::query()->withoutGlobalScopes()
            ->whereNotNull('removed_from_draft_at')
            ->whereNotNull('key')
            ->with([
                'gallery' => fn ($query) => $query->withoutGlobalScopes(),
                'derivatives' => fn ($query) => $query->withoutGlobalScopes(),
            ])
            ->orderBy('id')
            ->get()
            ->groupBy('gallery_id')
            ->flatMap(fn (Collection $group) => $group->whereIn('key', WithheldAssets::keys($group->first()->gallery, $group->pluck('key')->all())))
            ->filter(fn (Asset $asset) => $this->stored($asset))
            ->values();
    }

    private function stored(Asset $asset): bool
    {
        $disk = Storage::disk('media');

        return $asset->derivatives->pluck('key')->push($asset->key)->contains(fn (string $key) => $disk->exists($key));
    }
}

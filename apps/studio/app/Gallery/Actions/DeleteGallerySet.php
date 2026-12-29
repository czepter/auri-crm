<?php

namespace App\Gallery\Actions;

use App\Gallery\Models\GallerySet;
use App\Gallery\Models\GalleryVersion;
use App\Media\Enums\ZipBuildStatus;
use App\Media\Models\ZipBuild;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a set with 64 pictures is two decisions, not one: the shelf goes
 * away, and its contents go somewhere. The caller must say where. There is
 * no "delete them too": assets.gallery_set_id's cascadeOnDelete would take
 * rows a published version's ZIP still resolves its keys through (R23).
 */
class DeleteGallerySet
{
    public function __invoke(GallerySet $set, GallerySet $target): void
    {
        DB::transaction(function () use ($set, $target) {
            $set->assets()->update(['gallery_set_id' => $target->id]);

            $set->gallery->versions()->get()->each(function (GalleryVersion $version) use ($set, $target) {
                $changed = false;
                $assets = array_map(function (array $asset) use ($set, $target, &$changed) {
                    $matches = isset($asset['set_id'])
                        ? $asset['set_id'] === $set->public_id
                        : ($asset['set'] ?? null) === $set->name;

                    if (! $matches) {
                        return $asset;
                    }

                    $changed = true;

                    return [...$asset, 'set_id' => $target->public_id, 'set' => $target->name];
                }, $version->assets ?? []);

                if ($changed) {
                    $version->update(['assets' => $assets]);
                }
            });

            if ($set->access !== $target->access) {
                ZipBuild::query()
                    ->where('guests', true)
                    ->whereIn('status', [ZipBuildStatus::Ready->value, ZipBuildStatus::Building->value])
                    ->whereIn('gallery_version_id', $set->gallery->versions()->select('id'))
                    ->update(['status' => ZipBuildStatus::Stale->value]);
            }

            $set->delete();
        });
    }
}

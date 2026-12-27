<?php

namespace App\Gallery\Actions;

use App\Crm\Models\Contact;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\PrivateAsset;
use App\Media\Enums\ZipBuildStatus;
use App\Media\Models\ZipBuild;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;

class SetAssetsPrivate
{
    /**
     * @param  list<string>  $keys
     * @return list<string> die Keys, deren Zustand sich geändert hat
     */
    public function __invoke(Gallery $gallery, array $keys, bool $private, Contact|User $actor): array
    {
        $keys = array_values(array_unique($keys));
        $current = PrivateAsset::query()->where('gallery_id', $gallery->id)->whereIn('asset_key', $keys)->pluck('asset_key')->all();

        $changed = array_values($private ? array_diff($keys, $current) : array_intersect($keys, $current));

        if ($changed === []) {
            return [];
        }

        if ($private) {
            $by = $actor instanceof Contact
                ? ['set_by' => PrivateAsset::CLIENT, 'contact_id' => $actor->id]
                : ['set_by' => PrivateAsset::STUDIO, 'staff_id' => $actor->id];

            foreach ($changed as $key) {
                try {
                    PrivateAsset::query()->firstOrCreate(['gallery_id' => $gallery->id, 'asset_key' => $key], $by);
                } catch (UniqueConstraintViolationException) {
                    // Zwei Anfragen gleichzeitig; die Zeile steht.
                }
            }
        } else {
            PrivateAsset::query()->where('gallery_id', $gallery->id)->whereIn('asset_key', $changed)->delete();
        }

        ZipBuild::query()
            ->where('guests', true)
            ->whereIn('status', [ZipBuildStatus::Ready->value, ZipBuildStatus::Building->value])
            ->whereIn('gallery_version_id', $gallery->versions()->select('id'))
            ->update(['status' => ZipBuildStatus::Stale->value]);

        AuditLogger::record(
            event: $private ? 'gallery.assets_private' : 'gallery.assets_public',
            actor: $actor instanceof User ? $actor : null,
            context: ['keys' => $changed, 'by' => $actor instanceof Contact ? $actor->public_id : null],
            subject: $gallery->public_id,
        );

        return $changed;
    }
}

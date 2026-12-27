<?php

namespace App\Gallery\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Media\Models\ZipBuild;
use Database\Factories\Gallery\GalleryVersionFactory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One exact, immutable publish of a Gallery — a snapshot of title/assets at
 * the moment Gallery::publish() ran. Never updated after creation: a guest
 * (or a cache, per G-08) already pointing at this row must keep seeing
 * exactly what it saw the day it was published, no matter how many times the
 * gallery's draft state is edited and republished afterwards.
 *
 * One exception: a DSGVO erasure or the retention run rewrites title where
 * it is the automatic title carrying the erased name (EraseContactDsgvo::
 * retitleGalleries()). A new version would publish whatever else the draft
 * holds, and leaving the row would keep serving the name. Nothing else
 * changes, so image addresses, ZIPs and favorites stay valid.
 */
class GalleryVersion extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use HasPublicId;

    protected $fillable = ['gallery_id', 'version', 'title', 'assets', 'design', 'cover_key', 'published_at'];

    protected function casts(): array
    {
        return [
            'assets' => 'array',
            'design' => 'array',
            'published_at' => 'immutable_datetime',
        ];
    }

    public function gallery(): BelongsTo
    {
        return $this->belongsTo(Gallery::class);
    }

    /**
     * Die Bilder, die diese Zielgruppe sieht: Gäste nur aus Sets mit
     * Zugang "guests". Ein Set wird nach der Veröffentlichung umbenannt,
     * also gilt set_id und "set" trägt den heutigen Namen. Ein Bild ohne
     * bekanntes Set (ältere Fassung, gelöschtes Set) bleibt sichtbar.
     * Private Bilder (PrivateAsset) sehen Gäste nie.
     *
     * @return array<int, array<string, mixed>>
     */
    public function assetsFor(bool $client): array
    {
        $sets = $this->gallery->sets()->get(['public_id', 'name', 'access']);
        $byId = $sets->keyBy('public_id');

        $assets = array_map(function (array $asset) use ($byId) {
            $set = $byId->get($asset['set_id'] ?? '');

            return $set === null ? $asset : [...$asset, 'set' => $set->name];
        }, $this->assets ?? []);

        if ($client) {
            return $assets;
        }

        $private = PrivateAsset::query()->where('gallery_id', $this->gallery_id)->pluck('asset_key')->all();
        $assets = array_filter($assets, fn (array $asset) => ! in_array($asset['key'], $private, true));

        $internal = $sets->where('access', GallerySet::INTERNAL);
        $internalIds = $internal->pluck('public_id')->all();
        $internalNames = $internal->pluck('name')->all();

        return array_values(array_filter(
            $assets,
            fn (array $asset) => isset($asset['set_id'])
                ? ! in_array($asset['set_id'], $internalIds, true)
                : ! in_array($asset['set'] ?? null, $internalNames, true),
        ));
    }

    /** Das Titelbild; sieht ein Gast es nicht, sein erstes Bild. Ein Schlüssel außerhalb der Fassung bleibt. */
    public function coverKeyFor(bool $client): ?string
    {
        $hidden = ! $client && $this->cover_key !== null
            && $this->sees($this->cover_key, true) && ! $this->sees($this->cover_key, false);

        return $hidden ? ($this->assetsFor(false)[0]['key'] ?? null) : $this->cover_key;
    }

    public function sees(string $key, bool $client): bool
    {
        return collect($this->assetsFor($client))->contains(fn (array $asset) => $asset['key'] === $key);
    }

    /** Every (scope, size) archive ever built for this version — G-10, deduped one row per triple. */
    public function zipBuilds(): HasMany
    {
        return $this->hasMany(ZipBuild::class);
    }

    /** G-09: every guest mark against this version's assets, whichever guest made it. */
    public function assetFavorites(): HasMany
    {
        return $this->hasMany(AssetFavorite::class);
    }

    protected static function newFactory(): Factory
    {
        return GalleryVersionFactory::new();
    }
}

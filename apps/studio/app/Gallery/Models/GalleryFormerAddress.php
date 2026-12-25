<?php

namespace App\Gallery\Models;

use App\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An address a gallery used to have, kept so a link already sent still finds it.
 *
 * AURIC-344: one that carried an erased name is kept as `address_hash` instead
 * of prefix and slug. Keyed, because names are guessable and a bare hash of
 * one is not. A new APP_KEY reads the old ones through APP_PREVIOUS_KEYS;
 * without the old key there, such a link answers 404.
 *
 * The slug it had is kept the same way, under its own key, for `/g/{slug}`
 * from before prefixes. A slug may be the former one of several galleries,
 * so it is written as the first or second of its kind: reading both is
 * enough to tell one gallery from many.
 */
class GalleryFormerAddress extends Model
{
    use BelongsToTenant;

    protected $fillable = ['gallery_id', 'prefix', 'slug', 'address_hash'];

    public function gallery(): BelongsTo
    {
        return $this->belongsTo(Gallery::class);
    }

    public static function hash(string $prefix, string $slug, ?string $key = null): string
    {
        return hash_hmac(
            'sha256',
            json_encode([config('tenancy.tenant_id'), $prefix, $slug]),
            hash_hmac('sha256', 'gallery-former-address', $key ?? config('app.key'), true),
        );
    }

    /** @return list<string> The hash under the current key and under every previous one. */
    public static function hashes(string $prefix, string $slug): array
    {
        return array_map(
            fn (string $key) => self::hash($prefix, $slug, $key),
            [config('app.key'), ...config('app.previous_keys', [])],
        );
    }

    /** Rows for this address, readable or hashed. */
    public static function at(string $prefix, string $slug): Builder
    {
        return static::query()->where(fn ($query) => $query
            ->where(fn ($plain) => $plain->where('prefix', $prefix)->where('slug', $slug))
            ->orWhereIn('address_hash', self::hashes($prefix, $slug)));
    }

    public static function legacyHash(string $slug, int $nth, ?string $key = null): string
    {
        return hash_hmac(
            'sha256',
            json_encode([config('tenancy.tenant_id'), $slug, $nth]),
            hash_hmac('sha256', 'gallery-legacy-slug', $key ?? config('app.key'), true),
        );
    }

    /** @return list<string> */
    public static function legacyHashes(string $slug, int $nth): array
    {
        return array_map(
            fn (string $key) => self::legacyHash($slug, $nth, $key),
            [config('app.key'), ...config('app.previous_keys', [])],
        );
    }

    /** Rows for a slug some gallery had before an erasure moved it. */
    public static function formerSlug(string $slug): Builder
    {
        return static::query()->whereIn('address_hash', [...self::legacyHashes($slug, 0), ...self::legacyHashes($slug, 1)]);
    }

    /** A third gallery is not written: two already make the slug answer 404. */
    public static function rememberSlug(Gallery $gallery, string $slug): void
    {
        $taken = self::formerSlug($slug)->get(['gallery_id', 'address_hash']);

        if ($taken->contains('gallery_id', $gallery->id)) {
            return;
        }

        foreach ([0, 1] as $nth) {
            if ($taken->whereIn('address_hash', self::legacyHashes($slug, $nth))->isEmpty()) {
                static::query()->create(['gallery_id' => $gallery->id, 'address_hash' => self::legacyHash($slug, $nth)]);

                return;
            }
        }
    }
}

<?php

namespace App\Gallery\Models;

use App\Concerns\BelongsToTenant;
use App\Media\Models\ZipBuild;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The "Herunterladen" mail's own link. Reusable until it expires, unlike
 * ClientAccess or EmailChange — a client returns to the same mail days
 * apart, not once. The archive it leads to is never deleted just because
 * this row goes stale; GalleryDownloadOfferController::show() rebuilds one
 * that is no longer Ready when the link is opened.
 *
 * Ein Link trägt Bau und Gast: das Token allein öffnet dessen Teile auf der
 * Galerie-Adresse, ohne Anmeldung, PIN oder Ansichtspasswort.
 */
class GalleryDownloadLink extends Model
{
    use BelongsToTenant;

    public const VALID_FOR_DAYS = 7;

    protected $fillable = ['gallery_id', 'zip_build_id', 'gallery_guest_id', 'token_hash', 'expires_at', 'download_pin_version', 'view_password_version'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime'];
    }

    public function gallery(): BelongsTo
    {
        return $this->belongsTo(Gallery::class);
    }

    public function zipBuild(): BelongsTo
    {
        return $this->belongsTo(ZipBuild::class);
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(GalleryGuest::class, 'gallery_guest_id');
    }

    public function scopeLive(Builder $query): void
    {
        $query->where('expires_at', '>', now());
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** The live link a raw token opens, or null — expired and never-existed look the same. */
    public static function forToken(string $token): ?self
    {
        return static::query()->live()->where('token_hash', self::hash($token))->first();
    }

    /** Expired links included, so the page can say how to ask again. */
    public static function anyForToken(string $token): ?self
    {
        return static::query()->where('token_hash', self::hash($token))->first();
    }

    public function isExpired(): bool
    {
        return ! $this->expires_at->isFuture();
    }

    /** A PIN or view password rotated after the mail closes the link, like it closes every session that cleared it. */
    public function outlivedGates(Gallery $gallery): bool
    {
        return ($this->download_pin_version !== null && $this->download_pin_version !== $gallery->download_pin_version)
            || ($this->view_password_version !== null && $this->view_password_version !== $gallery->view_password_version);
    }
}

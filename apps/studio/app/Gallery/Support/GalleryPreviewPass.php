<?php

namespace App\Gallery\Support;

use App\Gallery\Models\Gallery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * R31/spec decision 26: a studio-issued look at the draft, in the same
 * signed-bearer shape GalleryViewPass uses for the guest password gate —
 * one mechanism, two lifetimes. The head button in Record.vue mints one at
 * BUTTON_MINUTES; "Vorschaulink erzeugen" mints one at LINK_MINUTES and
 * bumps Gallery::preview_pass_version first (Gallery::rotatePreviewPass()),
 * so a re-generated link revokes every pass minted before it — the short
 * pass included, if one happened to still be open. Opening a revoked link
 * afterwards answers exactly as GalleryReadController answers a guest
 * carrying no pass at all: the currently-published version if one exists,
 * the pre-release teaser if the gallery is in pre-release (R43 — a
 * revoked pass is no pass, so it no longer outranks that state either), a
 * 404 otherwise.
 *
 * A separate class from GalleryViewPass, not a second method on it: solving
 * the password gate proves a guest knows a secret, not that the studio
 * meant them to see pictures nobody has published yet, and the reverse
 * holds too — a preview pass opens nothing a locked gallery's password
 * protects. The leading "preview" literal folded into the signed payload
 * keeps the two token shapes structurally distinct even though both are
 * HMACs over the same app.key.
 *
 * R35: a pass this class opens() true for authorises exactly two things —
 * reading one gallery's draft (GalleryReadController) and fetching one of
 * its draft images (GalleryDraftImageController). Nothing else. It is
 * deliberately not wired into EnsureGalleryPass or any other shared gate:
 * a Critical fix round found it doing so let a draft-preview link read and
 * write comments and favourites, and read version images, on that same
 * gallery's *published*, password-protected side. A future route that
 * wants to honour this token too must call opens() itself and argue with
 * this sentence, not inherit the permission by sitting in a middleware
 * group this pass happens to satisfy.
 */
class GalleryPreviewPass
{
    /** Record.vue's head button — a self-check, gone before anyone thinks to forward it. */
    public const BUTTON_MINUTES = 30;

    /** Single-use handoff window from the signed-in studio button to the viewer's HttpOnly cookie. */
    public const HANDOFF_SECONDS = 60;

    /** "Vorschaulink erzeugen" — long enough to reach a couple or a second shooter; dies on expiry or regeneration. */
    public const LINK_MINUTES = 30 * 24 * 60;

    public function refuseExternal(Gallery $gallery): void
    {
        if ($gallery->is_external) {
            throw ValidationException::withMessages(['gallery' => __('gallery.preview_unavailable')]);
        }
    }

    public function issue(Gallery $gallery, int $minutes): string
    {
        return $this->mint('preview', $gallery, now()->addMinutes($minutes)->timestamp);
    }

    /** Single-use handoff minted only for signed-in studio staff; redeemed once into a studio session pass. */
    public function issueStudioHandoff(Gallery $gallery): string
    {
        $nonce = Str::random(32);
        $expires = now()->addSeconds(self::HANDOFF_SECONDS)->timestamp;
        $payload = implode('.', [
            'studio-once',
            $gallery->public_id,
            $gallery->preview_pass_version,
            $expires,
            $nonce,
        ]);

        Cache::put($this->handoffKey($nonce), $gallery->public_id, self::HANDOFF_SECONDS);

        return $payload.'.'.$this->sign($payload);
    }

    /** Consumes a single-use studio handoff and returns a studio-only session pass. */
    public function redeemStudioHandoff(Gallery $gallery, ?string $token): ?string
    {
        if ($token === null || $gallery->isWithdrawn()) {
            return null;
        }

        $parts = explode('.', $token);

        if (count($parts) !== 6 || $parts[0] !== 'studio-once') {
            return null;
        }

        [, $galleryId, $version, $expires, $nonce, $signature] = $parts;

        if (! hash_equals($this->sign("studio-once.{$galleryId}.{$version}.{$expires}.{$nonce}"), $signature)) {
            return null;
        }

        if ($galleryId !== $gallery->public_id
            || (int) $version !== $gallery->preview_pass_version
            || (int) $expires <= now()->timestamp) {
            return null;
        }

        if (Cache::pull($this->handoffKey($nonce)) !== $gallery->public_id) {
            return null;
        }

        return $this->mint('studio', $gallery, now()->addMinutes(self::BUTTON_MINUTES)->timestamp);
    }

    /** Shareable preview link (`?preview=`): closed once the gallery is withdrawn or expired. */
    public function opens(Gallery $gallery, ?string $token): bool
    {
        if ($gallery->isWithdrawn() || $gallery->isExpired()) {
            return false;
        }

        return $this->verify('preview', $gallery, $token);
    }

    /** Studio-only session pass (carried in `X-Studio-Preview`, never in a URL): works even after expiry. */
    public function opensStudio(Gallery $gallery, ?string $token): bool
    {
        if ($gallery->isWithdrawn()) {
            return false;
        }

        return $this->verify('studio', $gallery, $token);
    }

    private function mint(string $kind, Gallery $gallery, int $expires): string
    {
        $payload = implode('.', [
            $kind,
            $gallery->public_id,
            $gallery->preview_pass_version,
            $expires,
        ]);

        return $payload.'.'.$this->sign($payload);
    }

    private function verify(string $kind, Gallery $gallery, ?string $token): bool
    {
        if ($token === null) {
            return false;
        }

        $parts = explode('.', $token);

        if (count($parts) !== 5 || $parts[0] !== $kind) {
            return false;
        }

        [, $galleryId, $version, $expires, $signature] = $parts;

        if (! hash_equals($this->sign("{$kind}.{$galleryId}.{$version}.{$expires}"), $signature)) {
            return false;
        }

        return $galleryId === $gallery->public_id
            && (int) $version === $gallery->preview_pass_version
            && (int) $expires > now()->timestamp;
    }

    private function handoffKey(string $nonce): string
    {
        return 'gallery-studio-preview:'.$nonce;
    }

    private function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, (string) Config::get('app.key'));
    }
}

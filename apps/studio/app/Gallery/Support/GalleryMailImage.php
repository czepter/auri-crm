<?php

namespace App\Gallery\Support;

use App\Crm\Models\ClientCase;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Models\PrivateAsset;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;

/**
 * AURIC-204: one picture of a case's gallery for a mail. The signed link
 * opens that one picture at mail width and nothing else; whether it still
 * opens is decided on every request, so a withdrawn gallery takes it back.
 */
class GalleryMailImage
{
    public const PATH = '/mail-bild/{galleryVersion}/{key}';

    public const ROUTE = 'portal.mail.gallery-image';

    public const WIDTH = 1200;

    public static function for(ClientCase $case): ?string
    {
        $gallery = $case->galleries()->with('currentVersion')->latest()->get()
            ->first(fn (Gallery $gallery) => self::shows($gallery));
        $keys = $gallery === null ? [] : self::keys($gallery->currentVersion);
        $key = in_array($gallery?->currentVersion->cover_key, $keys, true) ? $gallery->currentVersion->cover_key : ($keys[0] ?? null);

        if ($key === null) {
            return null;
        }

        // Minted on the admin surface, which registers no portal route to name.
        $routes = new RouteCollection;
        $routes->add((new Route('GET', self::PATH, []))->name(self::ROUTE));
        $url = clone app('url');
        $url->setRoutes($routes);

        return rtrim((string) config('portal.url'), '/')
            .$url->signedRoute(self::ROUTE, ['galleryVersion' => $gallery->currentVersion->public_id, 'key' => $key], absolute: false);
    }

    public static function isUrl(string $text): bool
    {
        return str_starts_with($text, rtrim((string) config('portal.url'), '/').'/mail-bild/')
            && ! preg_match('/\s/', $text);
    }

    /** The current version of a published gallery guests can open. */
    public static function shows(Gallery $gallery): bool
    {
        return $gallery->homeBlocker() === null;
    }

    public static function serves(GalleryVersion $version, string $key): bool
    {
        $gallery = $version->gallery;

        return self::shows($gallery) && $gallery->currentVersion->is($version) && in_array($key, self::keys($version), true);
    }

    /**
     * What the case's contacts see, the mail's readers: sets for project
     * contacts too, which is where a new set starts. A picture they made
     * private stays out of a link that can be forwarded.
     *
     * @return list<string>
     */
    private static function keys(GalleryVersion $version): array
    {
        $private = PrivateAsset::query()->where('gallery_id', $version->gallery_id)->pluck('asset_key')->all();

        return array_values(array_diff(array_column($version->assetsFor(true), 'key'), $private));
    }
}

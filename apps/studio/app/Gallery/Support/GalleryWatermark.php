<?php

namespace App\Gallery\Support;

use App\Gallery\Models\Gallery;
use App\Media\Support\Watermark;
use App\Models\StudioSettings;
use Illuminate\Support\Facades\Storage;

/**
 * Was über die Vorschaubilder gelegt wird, die Gäste und Kunden bekommen:
 * null für eine Galerie ohne Wasserzeichen. Originale und die Vorschau des
 * Studios fragen hier nie an.
 */
final class GalleryWatermark
{
    public static function effectiveLogoPath(StudioSettings $studio): ?string
    {
        if ($studio->gallery_watermark_logo_path !== null) {
            return $studio->gallery_watermark_logo_path;
        }

        $logo = $studio->logo_path;

        return $logo !== null && ! str_ends_with($logo, '.svg') ? $logo : null;
    }

    public static function for(Gallery $gallery): ?Watermark
    {
        if (! in_array($gallery->view_mode, ['text', 'logo'], true)) {
            return null;
        }

        $studio = StudioSettings::current();
        $text = trim((string) ($gallery->watermark_text ?: $studio->gallery_watermark_text ?: $studio->display_name));

        $path = $gallery->view_mode === 'logo' ? self::effectiveLogoPath($studio) : null;
        $logo = $path !== null && ! str_ends_with($path, '.svg') && Storage::disk('documents')->exists($path)
            ? Storage::disk('documents')->get($path)
            : null;

        $position = in_array($studio->gallery_watermark_position, Watermark::POSITIONS, true)
            ? $studio->gallery_watermark_position
            : 'tiled';

        return new Watermark($text, $logo, $position);
    }
}

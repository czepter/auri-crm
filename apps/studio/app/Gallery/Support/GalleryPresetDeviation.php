<?php

namespace App\Gallery\Support;

use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryPreset;

final class GalleryPresetDeviation
{
    /** @return array{id: string, name: string, deviations: list<string>}|null */
    public static function for(Gallery $gallery): ?array
    {
        $preset = $gallery->preset;

        if ($preset === null) {
            return null;
        }

        return [
            'id' => $preset->public_id,
            'name' => $preset->name,
            'deviations' => self::deviations($gallery, $preset),
        ];
    }

    /** @return list<string> */
    public static function deviations(Gallery $gallery, GalleryPreset $preset): array
    {
        $diff = [];

        if ($preset->view_mode !== null && $gallery->view_mode !== $preset->view_mode) {
            $diff[] = 'view_mode';
        }

        $expectedRule = $preset->download_rule ?? match ($preset->downloads_enabled) {
            true => 'open',
            false => 'off',
            null => null,
        };
        if ($expectedRule !== null && $gallery->download_rule !== $expectedRule) {
            $diff[] = 'download_rule';
        }

        if ($preset->download_sizes !== null) {
            $actualSizes = array_values(array_unique($gallery->download_sizes ?? []));
            $presetSizes = array_values(array_unique($preset->download_sizes));
            sort($actualSizes);
            sort($presetSizes);

            if ($actualSizes !== $presetSizes) {
                $diff[] = 'download_sizes';
            }
        }

        if ($preset->permissions !== null) {
            if (GalleryPermissions::normalize($gallery->permissions) !== GalleryPermissions::normalize($preset->permissions)) {
                $diff[] = 'permissions';
            }
        } elseif (($preset->lists_enabled !== null && $gallery->lists_enabled !== $preset->lists_enabled)
            || ($preset->comments_enabled !== null && $gallery->comments_enabled !== $preset->comments_enabled)) {
            $diff[] = 'permissions';
        }

        if ($preset->intro_enabled !== null && $gallery->intro_enabled !== $preset->intro_enabled) {
            $diff[] = 'intro_enabled';
        }

        if ($preset->expiry_reminder !== null && $gallery->expiry_reminder !== $preset->expiry_reminder) {
            $diff[] = 'expiry_reminder';
        }

        if ($preset->design !== null && GalleryDesign::resolve($gallery->design) !== GalleryDesign::resolve($preset->design)) {
            $diff[] = 'design';
        }

        if (($preset->expiry_mode === 'never' && $gallery->expires_at !== null)
            || ($preset->expiry_mode === 'days' && $gallery->expires_at === null)) {
            $diff[] = 'expiry';
        }

        return $diff;
    }
}

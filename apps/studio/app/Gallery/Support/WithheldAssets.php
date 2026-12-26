<?php

namespace App\Gallery\Support;

use App\Gallery\Models\Gallery;
use App\Media\Models\Asset;

/**
 * Zurückgehalten ist ein gelöschtes Bild, das die aktuelle Fassung nicht mehr
 * führt. Die Abfragen gelten ohne Mandanten-Scope: Jobs und Befehle laufen
 * über alle Studios, gallery_id grenzt schon ein.
 */
class WithheldAssets
{
    /**
     * @param  list<string>  $keys
     * @return list<string> die zurückgehaltenen unter $keys
     */
    public static function keys(Gallery $gallery, array $keys): array
    {
        $removed = Asset::query()->withoutGlobalScope('tenant')
            ->where('gallery_id', $gallery->id)
            ->whereNotNull('removed_from_draft_at')
            ->whereIn('key', $keys)
            ->pluck('key');

        return $removed->isEmpty() ? [] : $removed->diff(self::published($gallery))->values()->all();
    }

    /** @return list<string> die Schlüssel der aktuellen Fassung */
    public static function published(Gallery $gallery): array
    {
        return self::keysOf($gallery->versions()->withoutGlobalScope('tenant')->orderByDesc('version')->first()?->assets);
    }

    /**
     * Sehr alte Fassungen führen bloße Zeichenketten.
     *
     * @return list<string>
     */
    public static function keysOf(?array $assets): array
    {
        return collect($assets)
            ->map(fn (array|string $asset) => is_array($asset) ? ($asset['key'] ?? null) : $asset)
            ->filter()
            ->values()
            ->all();
    }
}

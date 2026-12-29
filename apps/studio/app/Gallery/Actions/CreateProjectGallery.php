<?php

namespace App\Gallery\Actions;

use App\Crm\Models\ClientCase;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryPreset;
use App\Models\User;

/**
 * Die Galerie eines Projekts ohne Formular: Titel und Datum kommen vom
 * Shooting oder vom Projekt, die Vorlage vom gebuchten Paket, sonst von der
 * Standardvorlage. Die Album-Grenze kommt als Kopie vom Paket.
 */
class CreateProjectGallery
{
    public function __construct(private readonly CreateGallery $create) {}

    public function __invoke(ClientCase $case, ?string $shootPublicId, ?User $actor, ?string $title = null): Gallery
    {
        $shoot = $shootPublicId === null
            ? null
            : $case->shoots()->where('public_id', $shootPublicId)->firstOrFail();

        $package = $case->bookedPackage();
        $preset = $package?->galleryPreset
            ?? GalleryPreset::query()->where('is_default', true)->first();

        return ($this->create)(
            [
                'title' => $title ?? ($shoot ? ($shoot->label ?? $shoot->kind) : $case->name),
                // galleries_one_date: ein Shooting trägt das Datum, sonst das Projekt.
                'event_date' => $shoot ? null : $case->primaryShoot?->date,
                'is_external' => false,
                // AURIC-134: a copy, not a link. Changing the package later
                // leaves galleries already made alone.
                'album_limit' => $package?->album_limit,
                'album_extra_price_cents' => $package?->album_extra_price_cents ?? $preset?->album_extra_price_cents,
            ],
            $case,
            $shoot?->public_id,
            $actor,
            $preset,
        );
    }
}

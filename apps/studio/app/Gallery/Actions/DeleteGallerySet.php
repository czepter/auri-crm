<?php

namespace App\Gallery\Actions;

use App\Gallery\Models\GallerySet;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a set with 64 pictures is two decisions, not one: the shelf goes
 * away, and its contents go somewhere. The caller must say where. There is
 * no "delete them too": assets.gallery_set_id's cascadeOnDelete would take
 * rows a published version's ZIP still resolves its keys through (R23).
 */
class DeleteGallerySet
{
    public function __invoke(GallerySet $set, GallerySet $target): void
    {
        DB::transaction(function () use ($set, $target) {
            $set->assets()->update(['gallery_set_id' => $target->id]);
            $set->delete();
        });
    }
}

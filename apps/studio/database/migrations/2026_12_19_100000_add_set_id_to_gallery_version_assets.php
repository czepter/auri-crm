<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AURIC-110: published versions carried only the set name, and the guest
 * filter compared it with the live name, so renaming an internal set opened
 * its pictures to guests. Today the names still match, so they resolve to
 * the set's public_id once; a set already renamed stays unmatched and keeps
 * the old behaviour.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('gallery_versions')->orderBy('id')->each(function (object $version) {
            $assets = json_decode((string) $version->assets, true) ?? [];
            $ids = DB::table('gallery_sets')->where('gallery_id', $version->gallery_id)->pluck('public_id', 'name');

            $filled = array_map(
                fn (array $asset) => isset($asset['set_id']) || ! isset($ids[$asset['set'] ?? ''])
                    ? $asset
                    : [...$asset, 'set_id' => $ids[$asset['set']]],
                $assets,
            );

            if ($filled !== $assets) {
                DB::table('gallery_versions')->where('id', $version->id)->update(['assets' => json_encode($filled)]);
            }
        });
    }

    public function down(): void {}
};

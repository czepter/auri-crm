<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * AURIC-339: erasures and bulk deletes before it left their "Zuletzt" rows
 * behind, with the old name in the title. Matched within the row's own
 * studio, in blocks, and safe to run again; only palette rows change.
 */
return new class extends Migration
{
    private const SUBJECTS = ['anfrage' => 'cases', 'projekt' => 'cases', 'kontakt' => 'contacts', 'galerie' => 'galleries'];

    public function up(): void
    {
        DB::table('recent_views')->select('id')->orderBy('id')->chunkById(500, function ($rows) {
            $ids = $rows->pluck('id');

            foreach (self::SUBJECTS as $kind => $table) {
                $subject = fn (Builder $query) => $query->from($table)
                    ->whereColumn("{$table}.public_id", 'recent_views.subject_id')
                    ->whereColumn("{$table}.tenant_id", 'recent_views.tenant_id');

                DB::table('recent_views')->whereIn('id', $ids)->where('kind', $kind)->whereNotExists($subject)->delete();

                if ($table !== 'galleries') {
                    DB::table('recent_views')->whereIn('id', $ids)->where('kind', $kind)
                        ->whereExists(fn (Builder $query) => $subject($query)->where("{$table}.name", '[gelöscht]'))
                        ->update(['title' => '[gelöscht]']);
                }
            }
        });
    }
};

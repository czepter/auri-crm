<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * AURIC-194: deleting a case only started clearing its "Zuletzt" rows in
 * #845. Rows for records deleted before that still point at a 404.
 */
return new class extends Migration
{
    public function up(): void
    {
        $subjects = ['anfrage' => 'cases', 'projekt' => 'cases', 'kontakt' => 'contacts', 'galerie' => 'galleries'];

        foreach ($subjects as $kind => $table) {
            DB::table('recent_views')
                ->where('kind', $kind)
                ->whereNotExists(fn (Builder $query) => $query->from($table)->whereColumn("{$table}.public_id", 'recent_views.subject_id'))
                ->delete();
        }
    }
};

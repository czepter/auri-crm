<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** AURIC-164: new runs start on the one published version of a definition. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("CREATE UNIQUE INDEX workflow_versions_one_published ON workflow_versions (workflow_definition_id) WHERE status = 'published'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX workflow_versions_one_published');
    }
};

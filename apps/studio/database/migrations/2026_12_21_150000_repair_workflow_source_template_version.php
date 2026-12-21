<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // A reset used to bump the definition while only a draft existed. The
        // live version still says which standard it follows.
        DB::statement(<<<'SQL'
            update workflow_definitions d
               set source_template_version = v.source_template_version
              from workflow_versions v
             where v.workflow_definition_id = d.id
               and v.status = 'published'
               and v.source_template_version is not null
               and v.source_template_version < d.source_template_version
        SQL);
    }

    public function down(): void
    {
        // Deliberately empty: the bumped values were wrong and are not worth restoring.
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Restores before restored_from existed are only recorded in the audit
        // trail. Rows already set are left alone, so a rerun changes nothing.
        DB::statement(<<<'SQL'
            update workflow_versions v
               set restored_from = (a.context ->> 'from')::integer
              from workflow_definitions d, audit_logs a
             where v.restored_from is null
               and v.workflow_definition_id = d.id
               and a.event = 'workflow.restored'
               and a.subject = d.public_id
               and a.tenant_id = d.tenant_id
               and (a.context ->> 'version')::integer = v.version
        SQL);
    }

    public function down(): void
    {
        // Deliberately empty: nothing marks which rows came from the backfill.
    }
};

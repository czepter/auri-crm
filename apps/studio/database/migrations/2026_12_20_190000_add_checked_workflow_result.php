<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE workflow_run_logs DROP CONSTRAINT workflow_run_logs_result_check;
            ALTER TABLE workflow_run_logs ADD CONSTRAINT workflow_run_logs_result_check
                CHECK (result IN ('sent', 'draft', 'skipped', 'stopped', 'failed', 'rescheduled', 'checked'));
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DELETE FROM workflow_run_logs WHERE result = 'checked';
            ALTER TABLE workflow_run_logs DROP CONSTRAINT workflow_run_logs_result_check;
            ALTER TABLE workflow_run_logs ADD CONSTRAINT workflow_run_logs_result_check
                CHECK (result IN ('sent', 'draft', 'skipped', 'stopped', 'failed', 'rescheduled'));
        SQL);
    }
};

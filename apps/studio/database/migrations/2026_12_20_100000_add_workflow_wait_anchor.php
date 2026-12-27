<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** AURIC-162: a date wait names its anchor so a changed date finds it; a draft built on an old fact is marked stale. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table) {
            $table->string('wait_anchor')->nullable();
            $table->index(['tenant_id', 'case_id', 'wait_anchor']);
        });

        Schema::table('workflow_drafts', function (Blueprint $table) {
            $table->timestampTz('stale_at')->nullable();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE workflow_run_logs DROP CONSTRAINT workflow_run_logs_result_check;
            ALTER TABLE workflow_run_logs ADD CONSTRAINT workflow_run_logs_result_check
                CHECK (result IN ('sent', 'draft', 'skipped', 'stopped', 'failed', 'rescheduled'));
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE workflow_run_logs DROP CONSTRAINT workflow_run_logs_result_check;
            ALTER TABLE workflow_run_logs ADD CONSTRAINT workflow_run_logs_result_check
                CHECK (result IN ('sent', 'draft', 'skipped', 'stopped', 'failed'));
        SQL);

        Schema::table('workflow_drafts', function (Blueprint $table) {
            $table->dropColumn('stale_at');
        });

        Schema::table('workflow_runs', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'case_id', 'wait_anchor']);
            $table->dropColumn('wait_anchor');
        });
    }
};

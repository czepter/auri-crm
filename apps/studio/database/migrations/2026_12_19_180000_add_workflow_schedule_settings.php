<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AURIC-158: a step woken later than the grace after its due time is
 * skipped as late; a customer send outside the studio's send window waits
 * for it to open. Both read the studio's own clock. No UI yet (WF-3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('workflow_grace_hours')->default(24);
            $table->time('workflow_send_from')->nullable();
            $table->time('workflow_send_until')->nullable();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE studio_settings ADD CONSTRAINT studio_settings_workflow_send_window_check
                CHECK ((workflow_send_from IS NULL) = (workflow_send_until IS NULL)
                    AND (workflow_send_from IS NULL OR workflow_send_from <> workflow_send_until));
            CREATE INDEX workflow_runs_waiting_deadline ON workflow_runs (wait_deadline)
                WHERE status = 'waiting';
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP INDEX IF EXISTS workflow_runs_waiting_deadline');

        Schema::table('studio_settings', function (Blueprint $table) {
            $table->dropColumn(['workflow_grace_hours', 'workflow_send_from', 'workflow_send_until']);
        });
    }
};

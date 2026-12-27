<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Visus\Cuid2\Cuid2;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            DB::table('workflow_definitions')->where('mode', 'paused')->update(['mode' => 'off', 'updated_at' => now()]);

            $open = DB::table('workflow_runs')
                ->whereIn('status', ['running', 'waiting'])
                ->whereIn('workflow_definition_id', DB::table('workflow_definitions')->where('mode', 'off')->select('id'))
                ->get(['id', 'tenant_id', 'workflow_definition_id', 'workflow_version_id', 'current_node_id']);

            foreach ($open as $run) {
                DB::table('workflow_runs')->where('id', $run->id)->update([
                    'status' => 'stopped',
                    'wake_at' => null,
                    'wait_event' => null,
                    'wait_anchor' => null,
                    'wait_deadline' => null,
                    'lease_owner' => null,
                    'leased_until' => null,
                    'updated_at' => now(),
                ]);

                DB::table('workflow_run_logs')->insert([
                    'tenant_id' => $run->tenant_id,
                    'public_id' => (string) new Cuid2,
                    'workflow_run_id' => $run->id,
                    'node_id' => $run->current_node_id,
                    'occurred_at' => now(),
                    'result' => 'stopped',
                    'reason_code' => 'mode_off',
                    'reason_text' => 'Workflow aus',
                    'version' => DB::table('workflow_versions')->where('id', $run->workflow_version_id)->value('version'),
                    'created_at' => now(),
                ]);
            }
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE workflow_definitions DROP CONSTRAINT IF EXISTS workflow_definitions_mode_check;
            ALTER TABLE workflow_definitions ADD CONSTRAINT workflow_definitions_mode_check
                CHECK (mode IN ('off', 'draft', 'automatic'));
        SQL);
    }
};

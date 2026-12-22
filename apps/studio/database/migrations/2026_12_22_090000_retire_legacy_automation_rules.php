<?php

use App\Automation\Actions\CutOverToWorkflows;
use App\Automation\Actions\MigrateAutomationRules;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\LegacyRuleMigration;
use App\Support\AuditLogger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AURIC-226: hands a studio still on the legacy sweep over to the workflows. A
 * blocker throws, and Postgres rolls back all of it, which fails the deploy.
 * Nothing is dropped or deleted: the old release serves until this has run and
 * stays a rollback target.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Before the cutover, so no throw follows its printed lines.
        $drafts = DB::table('automation_runs')->whereNotNull('automation_rule_id')->where('status', 'awaiting_approval')->count();

        if ($drafts > 0) {
            throw new RuntimeException("AURIC-226: Umstellung nicht bereit:\nRegel-Entwürfe im Posteingang: {$drafts}");
        }

        $engine = DB::table('studio_settings')->value('scheduling_engine');

        if ($engine !== null && $engine !== 'engine' && DB::table('automation_rules')->exists()) {
            app(MigrateAutomationRules::class)(true);
            app(CutOverToWorkflows::class)();
            $this->reportStopped();
        }

        // The "not sent" list reads the rule's name from the run itself.
        DB::table('automation_runs')->where('error', AutomationRun::OVERDUE)->update([
            'subject' => DB::raw('(select name from automation_rules where automation_rules.id = automation_runs.automation_rule_id)'),
        ]);
    }

    // One-way: a studio on the workflows does not go back to the sweep.
    public function down(): void {}

    /** Standard workflows stay off, so the owner has to learn which active rules now send nothing. */
    private function reportStopped(): void
    {
        $stopped = LegacyRuleMigration::query()->with(['rule', 'definition'])->orderBy('automation_rule_id')->get()
            ->filter(fn (LegacyRuleMigration $mapping) => $mapping->rule->is_active && $mapping->definition?->mode === WorkflowMode::Off)
            ->map(fn (LegacyRuleMigration $mapping) => ['rule' => $mapping->rule->name, 'workflow' => $mapping->definition->name])
            ->values()
            ->all();

        if ($stopped === []) {
            return;
        }

        AuditLogger::record('automation.cutover_stopped', context: ['rules' => $stopped]);

        foreach ($stopped as $line) {
            echo "{$line['rule']} → {$line['workflow']} (aus)\n";
        }
    }
};

<?php

use App\Automation\Actions\CutOverToWorkflows;
use App\Automation\Actions\MigrateAutomationRules;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\LegacyRuleMigration;
use App\Models\StudioSettings;
use App\Support\AuditLogger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * AURIC-226: hands a studio still on the legacy sweep over to the workflows,
 * then removes the legacy rules. A blocker throws, and Postgres rolls back all
 * of it, which fails the deploy. automation_runs stays for the payment
 * reminder drafts.
 */
return new class extends Migration
{
    public function up(): void
    {
        $engine = DB::table('studio_settings')->value('scheduling_engine');

        if ($engine !== null && $engine !== 'engine' && DB::table('automation_rules')->exists()) {
            app(MigrateAutomationRules::class)(true);
            app(CutOverToWorkflows::class)();
            $this->reportStopped();
        }

        $drafts = DB::table('automation_runs')->whereNotNull('automation_rule_id')->where('status', 'awaiting_approval')->count();

        if ($drafts > 0) {
            throw new RuntimeException("AURIC-226: Umstellung nicht bereit:\nRegel-Entwürfe im Posteingang: {$drafts}");
        }

        $this->export();

        // The cutover's "not sent" list outlives the rules it names.
        DB::table('automation_runs')->where('error', AutomationRun::OVERDUE)->update([
            'subject' => DB::raw('(select name from automation_rules where automation_rules.id = automation_runs.automation_rule_id)'),
        ]);
        DB::table('automation_runs')->whereNotNull('automation_rule_id')
            ->where(fn ($runs) => $runs->whereNull('error')->orWhere('error', '!=', AutomationRun::OVERDUE))
            ->delete();

        Schema::table('automation_runs', fn (Blueprint $table) => $table->dropConstrainedForeignId('automation_rule_id'));
        Schema::drop('legacy_rule_migrations');
        Schema::drop('automation_rules');
        Schema::table('studio_settings', fn (Blueprint $table) => $table->dropColumn(['scheduling_engine', 'scheduling_cutover_at']));
        StudioSettings::forgetCurrent();
    }

    // One-way: the dropped rows come back from the export, not from a rollback.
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

    private function export(): void
    {
        $tables = collect(['automation_rules', 'automation_runs', 'legacy_rule_migrations'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()]);

        if ($tables->every->isEmpty()) {
            return;
        }

        $json = $tables->toJson(JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        // ponytail: the migrate container has no volume, so the file alone would be lost with it. Drop the table once nobody needs the rows.
        Schema::create('auric_226_export', fn (Blueprint $table) => $table->jsonb('data'));
        DB::table('auric_226_export')->insert(['data' => $json]);

        if (! Storage::disk('local')->put('exports/auric-226-legacy-rules-'.now()->format('Ymd-His').'.json', $json)) {
            throw new RuntimeException('AURIC-226: Export nicht geschrieben.');
        }
    }
};

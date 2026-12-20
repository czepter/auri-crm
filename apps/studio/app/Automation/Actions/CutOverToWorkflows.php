<?php

namespace App\Automation\Actions;

use App\Automation\Enums\AutomationRecipient;
use App\Automation\Enums\LegacyRuleOutcome;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\AutomationRule;
use App\Automation\Models\LegacyRuleMigration;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Support\CutoverRefused;
use App\Enums\SchedulingEngine;
use App\Models\StudioSettings;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * AURIC-217: hands the schedule from the legacy sweep to the workflows. The
 * studio's settings row is locked first, so a legacy claim either committed
 * before and is seen by the takeover, or reads `engine` and does nothing.
 *
 * @phpstan-import-type Report from TakeOverLegacyInstances
 */
class CutOverToWorkflows
{
    public function __construct(
        private readonly MigrateAutomationRules $migrate,
        private readonly TakeOverLegacyInstances $takeOver,
    ) {}

    /** @return list<string> what stands in the way of the cutover */
    public function blockers(): array
    {
        $mappings = LegacyRuleMigration::query()->with('definition')->get()->keyBy('automation_rule_id');

        return AutomationRule::query()->orderBy('id')->get()->flatMap(function (AutomationRule $rule) use ($mappings) {
            $mapping = $mappings->get($rule->id);

            return match (true) {
                $mapping === null => ["{$rule->name}: nicht migriert"],
                $mapping->outcome === LegacyRuleOutcome::Review => ["{$rule->name}: review"],
                $mapping->checksum !== $this->migrate->checksum($rule) => ["{$rule->name}: changed_since_migration"],
                $mapping->outcome === LegacyRuleOutcome::Inactive && $mapping->definition?->source_template_key !== null && $mapping->definition->mode !== WorkflowMode::Off => ["{$rule->name}: Regel deaktiviert, Standardschritt aktiv"],
                default => [],
            };
        })->all();
    }

    /**
     * Both legacy and workflows run, the workflows only simulate. Returns what
     * the cutover would do now.
     *
     * @return list<Report>
     */
    public function shadow(): array
    {
        $unmapped = AutomationRule::query()->whereNotIn('id', LegacyRuleMigration::query()->select('automation_rule_id'))->pluck('name')->all();

        if ($unmapped !== []) {
            throw new CutoverRefused('Nicht migriert: '.implode(', ', $unmapped));
        }

        DB::transaction(function () {
            $settings = $this->settings();

            if ($settings->scheduling_engine === SchedulingEngine::Engine) {
                throw new CutoverRefused('Schon umgestellt.');
            }

            $settings->forceFill(['scheduling_engine' => SchedulingEngine::Shadow])->save();
        });
        StudioSettings::forgetCurrent();

        return $this->preview();
    }

    /** @return list<Report> what the cutover would do now, written nowhere */
    public function preview(): array
    {
        return $this->run(commit: false);
    }

    /**
     * @return list<Report>
     *
     * @throws CutoverRefused
     */
    public function __invoke(): array
    {
        return $this->run(commit: true);
    }

    /** @return list<Report> */
    private function run(bool $commit): array
    {
        DB::beginTransaction();

        try {
            $settings = $this->settings();

            if ($commit) {
                $blockers = $this->blockers();

                if ($settings->scheduling_engine === SchedulingEngine::Engine) {
                    throw new CutoverRefused('Schon umgestellt.');
                }

                if ($blockers !== []) {
                    throw new CutoverRefused("Nicht bereit:\n".implode("\n", $blockers));
                }
            }

            $settings->forceFill(['scheduling_engine' => SchedulingEngine::Engine, 'scheduling_cutover_at' => now()])->save();

            // An own workflow takes the mode its rule showed: client mails waited as drafts, studio steps ran.
            LegacyRuleMigration::query()->where('outcome', LegacyRuleOutcome::Own)->with('rule')->get()
                ->each(fn (LegacyRuleMigration $mapping) => WorkflowDefinition::query()->whereKey($mapping->workflow_definition_id)->update([
                    'mode' => $mapping->rule->recipient_type === AutomationRecipient::Client ? WorkflowMode::Draft : WorkflowMode::Automatic,
                ]));

            $report = ($this->takeOver)();
            $sum = fn (string $bucket) => array_sum(array_column($report, $bucket));

            foreach ($report as $row) {
                $buckets = $row['taken_over'] + $row['covered'] + $row['overdue'] + $row['stopped_earlier'];

                if ($buckets !== $row['instances']) {
                    throw new CutoverRefused("Zählung stimmt nicht: {$row['rule']}");
                }
            }

            if ($commit) {
                AuditLogger::record('automation.cutover', context: [
                    'instances' => $sum('instances'),
                    'taken_over' => $sum('taken_over'),
                    'covered' => $sum('covered'),
                    'overdue' => $sum('overdue'),
                    'stopped_earlier' => $sum('stopped_earlier'),
                ]);
            }

            $commit ? DB::commit() : DB::rollBack();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        } finally {
            // current() cached the flag while it was set inside the transaction.
            StudioSettings::forgetCurrent();
        }

        return $report;
    }

    private function settings(): StudioSettings
    {
        return StudioSettings::query()->lockForUpdate()->firstOrFail();
    }
}

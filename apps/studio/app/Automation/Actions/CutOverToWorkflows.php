<?php

namespace App\Automation\Actions;

use App\Automation\Enums\AutomationRecipient;
use App\Automation\Enums\LegacyRuleOutcome;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\AutomationRule;
use App\Automation\Models\LegacyRuleMigration;
use App\Automation\Models\WorkflowDefinition;
use App\Models\StudioSettings;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * AURIC-217: hands the schedule from the legacy sweep to the workflows. Only
 * the AURIC-226 migration calls it. The old release keeps firing without any
 * lock or engine check; what stops a double send is the unique
 * (tenant_id, idempotency_key) of the taken-over or overdue row: the old claim
 * loses, or the migration fails and the deploy is retried.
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
                $mapping->outcome === LegacyRuleOutcome::Review => [trim("{$rule->name}: review {$mapping->note}")],
                $mapping->checksum !== $this->migrate->checksum($rule) => ["{$rule->name}: changed_since_migration"],
                $mapping->outcome === LegacyRuleOutcome::Inactive && $mapping->definition?->source_template_key !== null && $mapping->definition->mode !== WorkflowMode::Off => ["{$rule->name}: Regel deaktiviert, Standardschritt aktiv"],
                default => [],
            };
        })->all();
    }

    /** @return list<Report> */
    public function __invoke(): array
    {
        return DB::transaction(function () {
            $settings = StudioSettings::query()->lockForUpdate()->firstOrFail();
            $blockers = $this->blockers();

            if ($blockers !== []) {
                throw new RuntimeException("AURIC-226: Umstellung nicht bereit:\n".implode("\n", $blockers));
            }

            $settings->forceFill(['scheduling_engine' => 'engine', 'scheduling_cutover_at' => now()])->save();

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
                    throw new RuntimeException("Zählung stimmt nicht: {$row['rule']}");
                }
            }

            AuditLogger::record('automation.cutover', context: [
                'instances' => $sum('instances'),
                'taken_over' => $sum('taken_over'),
                'covered' => $sum('covered'),
                'overdue' => $sum('overdue'),
                'stopped_earlier' => $sum('stopped_earlier'),
            ]);

            return $report;
        });
    }
}

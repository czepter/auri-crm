<?php

namespace App\Automation\Actions;

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\LegacyRuleOutcome;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\LegacyRuleMigration;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Support\CutoverRefused;
use App\Enums\SchedulingEngine;
use App\Models\StudioSettings;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * The legacy sweep takes over again. Runs taken over from it stop, and each
 * that already produced a message or draft leaves its key behind, so the
 * sweep does not produce it a second time. Mappings and workflows stay.
 */
class RollBackCutover
{
    public function __construct(private readonly StopWorkflowRun $stop) {}

    /** @return array{stopped: int, locked: int} */
    public function __invoke(): array
    {
        $counts = DB::transaction(function () {
            $settings = StudioSettings::query()->lockForUpdate()->firstOrFail();

            if ($settings->scheduling_engine === SchedulingEngine::Legacy) {
                throw new CutoverRefused('Nicht umgestellt.');
            }

            $settings->forceFill(['scheduling_engine' => SchedulingEngine::Legacy, 'scheduling_cutover_at' => null])->save();

            WorkflowDefinition::query()
                ->whereIn('id', LegacyRuleMigration::query()->where('outcome', LegacyRuleOutcome::Own)->select('workflow_definition_id'))
                ->update(['mode' => WorkflowMode::Off]);

            $runs = WorkflowRun::query()->where('dedupe_key', 'like', 'legacy:%');
            $stopped = (clone $runs)
                ->whereIn('status', [WorkflowRunStatus::Running, WorkflowRunStatus::Waiting])
                ->get()
                ->filter(fn (WorkflowRun $run) => ($this->stop)($run, WorkflowReason::Rollback))
                ->count();

            $locked = 0;

            foreach ($runs->whereHas('logs', fn ($logs) => $logs->whereIn('result', [WorkflowStepResult::Sent, WorkflowStepResult::Draft]))->get() as $run) {
                $key = substr($run->dedupe_key, 7);
                $nodes = $run->logs()->whereIn('result', [WorkflowStepResult::Sent, WorkflowStepResult::Draft])->pluck('node_id')->all();
                $mappings = LegacyRuleMigration::query()->where('workflow_definition_id', $run->workflow_definition_id)->orderBy('id')->get();
                $rule = $mappings->first(fn (LegacyRuleMigration $mapping) => array_intersect($mapping->node_ids ?? [], $nodes) !== []) ?? $mappings->first();
                $made = AutomationRun::query()->firstOrCreate(['idempotency_key' => $key], [
                    'automation_rule_id' => $rule?->automation_rule_id,
                    'anchorable_type' => $run->case->getMorphClass(),
                    'anchorable_id' => $run->case_id,
                    'fired_at' => now('UTC'),
                    'status' => AutomationRunStatus::Skipped,
                    'error' => 'sent_by_workflow',
                ]);
                $locked += $made->wasRecentlyCreated ? 1 : 0;
            }

            AuditLogger::record('automation.cutover_rolled_back', context: ['stopped' => $stopped, 'locked' => $locked]);

            return ['stopped' => $stopped, 'locked' => $locked];
        });
        StudioSettings::forgetCurrent();

        return $counts;
    }
}

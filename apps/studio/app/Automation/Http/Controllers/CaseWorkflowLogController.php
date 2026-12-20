<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowRunLog;
use App\Crm\Actions\DeriveCasePosition;
use App\Crm\Models\ClientCase;
use App\Crm\Screens\CaseHeaderData;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Support\LiveUpdate;
use Inertia\Inertia;
use Inertia\Response;

/** AURIC-143: the Verlauf tab of a case, every workflow step with its time, channel and result. */
class CaseWorkflowLogController extends Controller
{
    public function __invoke(ClientCase $case, DeriveCasePosition $position): Response
    {
        $this->authorize('view', $case);

        $logs = WorkflowRunLog::query()
            ->whereIn('workflow_run_id', WorkflowRun::query()->where('case_id', $case->id)->select('id'))
            ->with(['run.definition', 'run.version'])
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(500)
            ->get();

        $openDrafts = WorkflowDraft::query()
            ->where('case_id', $case->id)
            ->where('status', 'open')
            ->pluck('public_id', 'effect_key');

        return Inertia::render('Projects/Workflows', [
            'header' => LiveUpdate::live(CaseHeaderData::fromCase($case->load(['contacts', 'shoots', 'primaryShoot']), $position($case))),
            'entries' => LiveUpdate::live($logs->map(fn (WorkflowRunLog $log) => [
                'id' => $log->public_id,
                'at' => $log->occurred_at->toIso8601String(),
                'result' => $log->result->value,
                'workflow' => $log->run->definition->name,
                'kind' => ((array) ($this->node($log->run, $log->node_id)['params'] ?? []))['kind'] ?? null,
                'channel' => $log->channel,
                'reason' => $log->reason_text,
                'version' => $log->version,
                'draftId' => $log->effect_key === null ? null : $openDrafts->get($log->effect_key),
            ])->concat($this->ruleEntries($case))->sortByDesc('at')->values()->all()),
            'planned' => LiveUpdate::live(WorkflowRun::query()
                ->where('case_id', $case->id)
                ->where('status', WorkflowRunStatus::Waiting)
                ->with('definition')
                ->orderBy('wake_at')
                ->get()
                ->map(fn (WorkflowRun $run) => [
                    'workflow' => $run->definition->name,
                    'at' => $run->wake_at?->toIso8601String(),
                    'event' => $run->wait_event['event'] ?? null,
                ])
                ->all()),
            'workflowsOn' => LiveUpdate::live(WorkflowDraftController::anyOn()),
            'paused' => LiveUpdate::live((bool) StudioSettings::current()->workflows_paused),
        ]);
    }

    /** AURIC-185: what the studio's rules did on this case, beside its workflow steps. */
    private function ruleEntries(ClientCase $case): array
    {
        return AutomationRun::query()
            ->forCase($case)
            ->where('status', '!=', AutomationRunStatus::Pending)
            ->with('rule')
            ->latest('fired_at')
            ->limit(200)
            ->get()
            ->map(fn (AutomationRun $run) => [
                'id' => $run->public_id,
                'at' => $run->fired_at->toIso8601String(),
                'result' => match ($run->status) {
                    AutomationRunStatus::AwaitingApproval => 'draft',
                    AutomationRunStatus::Sent => 'sent',
                    AutomationRunStatus::Failed => 'failed',
                    default => 'skipped',
                },
                'workflow' => $run->rule?->name ?? __('automation.rule_fallback'),
                'kind' => 'message',
                'channel' => 'mail',
                'reason' => $run->error,
                'version' => null,
                'draftId' => $run->status === AutomationRunStatus::AwaitingApproval ? $run->public_id : null,
            ])
            ->all();
    }

    /** @return array<string, mixed>|null */
    private function node(WorkflowRun $run, string $nodeId): ?array
    {
        return collect($run->version->graph['nodes'])->firstWhere('id', $nodeId);
    }
}

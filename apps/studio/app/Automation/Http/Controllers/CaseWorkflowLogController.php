<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Models\WorkflowDefinition;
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
            ])->all()),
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
            'workflowsOn' => LiveUpdate::live(WorkflowDefinition::query()->where('mode', '!=', WorkflowMode::Off)->exists()),
            'paused' => LiveUpdate::live((bool) StudioSettings::current()->workflows_paused),
        ]);
    }

    /** @return array<string, mixed>|null */
    private function node(WorkflowRun $run, string $nodeId): ?array
    {
        return collect($run->version->graph['nodes'])->firstWhere('id', $nodeId);
    }
}

<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowRunLog;
use App\Automation\Support\WorkflowPlaceholders;
use App\Crm\Actions\DeriveCasePosition;
use App\Crm\Models\ClientCase;
use App\Crm\Screens\CaseHeaderData;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Support\LiveUpdate;
use Closure;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/** AURIC-143: the Verlauf tab of a case, every workflow step with its time, channel and result. */
class CaseWorkflowLogController extends Controller
{
    /** @var Closure(string): string */
    private Closure $fill;

    public function __invoke(ClientCase $case, DeriveCasePosition $position, WorkflowPlaceholders $placeholders): Response
    {
        $this->authorize('view', $case);
        $contact = $case->primaryContact();
        $this->fill = fn (string $text) => $placeholders->fill($text, $case, $contact)[0];

        $logs = WorkflowRunLog::query()
            ->whereIn('workflow_run_id', WorkflowRun::query()->where('case_id', $case->id)->select('id'))
            ->with(['run.definition', 'run.version'])
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(500)
            ->get();

        $drafts = WorkflowDraft::query()
            ->where('case_id', $case->id)
            ->get(['public_id', 'workflow_run_id', 'effect_key', 'status', 'subject', 'body', 'stale_reason']);

        $openDrafts = $drafts->where('status', 'open')->pluck('public_id', 'effect_key');
        $subjects = $drafts->whereNotNull('subject')->pluck('subject', 'effect_key');
        $redactedEffects = $drafts
            ->filter(fn (WorkflowDraft $draft) => in_array($draft->status, ['sent', 'discarded'], true)
                && (in_array($draft->stale_reason, [WorkflowReason::ContactErased, WorkflowReason::ContactErasedUnnamed], true)
                    || ($draft->subject === null && $draft->body === '')))
            ->pluck('effect_key')
            ->flip();
        $unnamedRuns = $logs
            ->where('reason_code', WorkflowReason::ContactErasedUnnamed->value)
            ->pluck('workflow_run_id')
            ->merge($drafts->where('stale_reason', WorkflowReason::ContactErasedUnnamed)->pluck('workflow_run_id'))
            ->unique()
            ->flip();
        $erasedNodes = $logs
            ->filter(fn (WorkflowRunLog $log) => in_array($log->reason_code, [WorkflowReason::ContactErased->value, WorkflowReason::ContactErasedUnnamed->value], true))
            ->map(fn (WorkflowRunLog $log) => "{$log->workflow_run_id}:{$log->node_id}")
            ->unique()
            ->flip();

        return Inertia::render('Projects/Workflows', [
            'header' => LiveUpdate::live(CaseHeaderData::fromCase($case->load(['contacts', 'shoots', 'primaryShoot']), $position($case))),
            'entries' => LiveUpdate::live($logs->map(fn (WorkflowRunLog $log) => [
                'id' => $log->public_id,
                'at' => $log->occurred_at->toIso8601String(),
                'result' => $log->result->value,
                'source' => 'workflow',
                'workflow' => $unnamedRuns->has($log->workflow_run_id) ? null : $log->run->definition->name,
                'step' => ($erasedNodes->has("{$log->workflow_run_id}:{$log->node_id}") || ($log->effect_key !== null && $redactedEffects->has($log->effect_key)))
                    ? null
                    : $this->label($this->node($log->run, $log->node_id), $subjects->get($log->effect_key)),
                'takenOver' => $this->takenOver($log->run),
                'kind' => ((array) ($this->node($log->run, $log->node_id)['params'] ?? []))['kind'] ?? null,
                'wait' => $this->wait($log->run, $this->node($log->run, $log->node_id)),
                'channel' => $log->channel,
                'reason' => $log->reason_text,
                'reasonCode' => $log->reason_code,
                'version' => $log->version,
                'draftId' => $log->effect_key === null ? null : $openDrafts->get($log->effect_key),
            ])->concat($this->reminderEntries($case))->sortByDesc('at')->values()->all()),
            'planned' => LiveUpdate::live(WorkflowRun::query()
                ->where('case_id', $case->id)
                ->where('status', WorkflowRunStatus::Waiting)
                ->with(['definition', 'version'])
                ->orderBy('wake_at')
                ->get()
                ->map(fn (WorkflowRun $run) => [
                    'workflow' => $unnamedRuns->has($run->id) ? null : $run->definition->name,
                    'step' => $this->label($this->nextAction($run)),
                    'wait' => $this->wait($run, $this->node($run, $run->current_node_id)),
                    'takenOver' => $this->takenOver($run),
                    'at' => $run->wake_at?->toIso8601String(),
                    'event' => $run->wait_event['event'] ?? null,
                ])
                ->all()),
            'workflowsOn' => LiveUpdate::live(WorkflowDraftController::anyOn()),
            'paused' => LiveUpdate::live((bool) StudioSettings::current()->workflows_paused),
        ]);
    }

    /** AURIC-185: the payment reminders of this case, beside its workflow steps. */
    private function reminderEntries(ClientCase $case): array
    {
        return AutomationRun::query()
            ->forCase($case)
            ->where('status', '!=', AutomationRunStatus::Pending)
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
                'source' => 'reminder',
                'workflow' => $run->label(),
                'step' => $run->subject,
                'takenOver' => false,
                'kind' => 'message',
                'wait' => null,
                'channel' => 'mail',
                'reason' => $run->error,
                'reasonCode' => null,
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

    /**
     * The params of a wait node, a recurring date resolved to the date the yearly trigger counts from.
     *
     * @param  array<string, mixed>|null  $node
     * @return array<string, mixed>|null
     */
    private function wait(WorkflowRun $run, ?array $node): ?array
    {
        if (($node['type'] ?? null) !== 'wait') {
            return null;
        }

        $params = $node['params'];
        $trigger = collect($run->version->graph['nodes'])->firstWhere('type', 'trigger');

        if (($params['anchor'] ?? null) === 'recurring_date' && ($trigger['params']['kind'] ?? null) === 'yearly') {
            $params['anchor'] = $trigger['params']['anchor'];
        }

        return $params;
    }

    private function takenOver(WorkflowRun $run): bool
    {
        return str_starts_with($run->dedupe_key, 'legacy:');
    }

    /** The first action after the wait that is switched on, unless a branch comes first. */
    private function nextAction(WorkflowRun $run): ?array
    {
        $node = $this->node($run, $run->current_node_id);

        for ($hops = count($run->version->graph['nodes']); $hops > 0 && $node !== null; $hops--) {
            $next = $node['next'] ?? null;
            $node = $next === null ? null : $this->node($run, $next);

            if (($node['type'] ?? null) === 'action' && ($node['params']['off'] ?? false) !== true) {
                return $node;
            }
        }

        return null;
    }

    /** @param  array<string, mixed>|null  $node */
    private function label(?array $node, ?string $subject = null): ?string
    {
        $params = (array) ($node['params'] ?? []);
        $text = match ($params['kind'] ?? null) {
            'message' => $subject ?? $params['subject'] ?? null,
            'task' => $params['title'] ?? null,
            'manual_send' => $params['title'] ?? $params['body'] ?? null,
            'notify_team', 'note' => $params['text'] ?? null,
            default => null,
        };

        return $text === null ? null : (Str::of(($this->fill)($text))->before("\n")->trim()->toString() ?: null);
    }
}

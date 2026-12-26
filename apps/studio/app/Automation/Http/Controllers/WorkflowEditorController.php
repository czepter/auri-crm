<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Actions\ChangeWorkflowMode;
use App\Automation\Actions\PublishWorkflowVersion;
use App\Automation\Actions\SaveWorkflowDraft;
use App\Automation\Actions\SimulateWorkflow;
use App\Automation\Actions\StartYearlyWorkflows;
use App\Automation\Actions\Workflow\MessageAction;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowVersion;
use App\Automation\Support\WorkflowActions;
use App\Automation\Support\WorkflowAnchors;
use App\Automation\Support\WorkflowGraphCheck;
use App\Automation\Support\WorkflowPlaceholders;
use App\Automation\Support\WorkflowStepChanges;
use App\Automation\Support\WorkflowTemplates;
use App\Crm\Enums\StageAnchor;
use App\Crm\Enums\StagePipeline;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ProjectType;
use App\Crm\Models\Stage;
use App\Crm\Support\CrmVocabulary;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Integration\Enums\IntegrationKind;
use App\Integration\Enums\IntegrationStatus;
use App\Integration\Http\Controllers\StudioIntegrationController;
use App\Integration\Models\StudioIntegration;
use App\Models\StudioSettings;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** AURIC-169: the owner's canvas for a workflow's draft; AURIC-171 publishes it from there. */
class WorkflowEditorController extends Controller
{
    public function show(WorkflowDefinition $workflowDefinition, CrmVocabulary $vocabulary, WorkflowTemplates $templates): Response
    {
        $this->authorizeOwner();

        $draft = $this->draft($workflowDefinition);
        $published = $workflowDefinition->published;
        $sample = $this->sampleCase();

        return Inertia::render('Settings/WorkflowEditor', [
            'workflow' => [
                'id' => $workflowDefinition->public_id,
                'name' => $workflowDefinition->name,
                'mode' => $workflowDefinition->mode->value,
                'stopped' => $workflowDefinition->stopped_at !== null,
                'resettable' => $workflowDefinition->source_template_key !== null,
                'publishedVersion' => $published?->version,
                'draftVersion' => $draft?->version,
                'revision' => $workflowDefinition->baseRevision(),
                // Each save's revision under the id its tab sent: another tab's save may land between a save and its redirect.
                'savedRevisions' => (object) session('workflow_saves', []),
                'graph' => ($draft ?? $published)?->graph,
                'update' => $templates->update($workflowDefinition),
            ],
            'workflowsPaused' => StudioSettings::current()->workflows_paused,
            'versions' => $workflowDefinition->versions()
                ->withCount(['runs as running_count' => fn ($query) => $query->whereIn('status', [WorkflowRunStatus::Running, WorkflowRunStatus::Waiting])])
                ->orderByDesc('version')
                ->get()
                ->map(fn (WorkflowVersion $version) => [
                    'version' => $version->version,
                    'status' => $version->status->value,
                    'publishedAt' => $version->published_at?->toIso8601String(),
                    'runningCount' => (int) $version->running_count,
                    'restoredFrom' => $version->restored_from,
                ])
                ->all(),
            'autoSend' => (bool) config('automation.workflow_auto_send'),
            'studio' => [
                'channels' => $this->channels(),
                'ai' => StudioIntegrationController::aiStatus()->active,
                'projectTypes' => ProjectType::query()->active()->orderBy('sort_order')->pluck('key')->all(),
                'shortNoticeDays' => StudioSettings::current()->short_notice_days,
                'stages' => $vocabulary->ordered(StagePipeline::Lead)
                    ->filter(fn (Stage $stage) => $stage->is_active && $stage->anchor !== StageAnchor::Won)
                    ->map(fn (Stage $stage) => ['key' => $stage->key, 'name' => $stage->name])
                    ->values()
                    ->all(),
                'sampleCase' => $sample === null ? null : ['id' => $sample->public_id, 'label' => $sample->name],
                'testCases' => ClientCase::query()->latest('id')->limit(50)->get(['public_id', 'name'])
                    ->map(fn (ClientCase $case) => ['id' => $case->public_id, 'label' => $case->name])
                    ->all(),
            ],
        ]);
    }

    public function saveDraft(Request $request, WorkflowDefinition $workflowDefinition, SaveWorkflowDraft $save): RedirectResponse
    {
        $this->authorizeOwner();

        $input = $request->validate([
            'graph' => ['required', 'array'],
            'expected_revision' => ['present', 'nullable', 'string'],
            'save_id' => ['nullable', 'string', 'max:64'],
        ]);
        $request->validate(WorkflowGraphCheck::AMOUNT_RULES, WorkflowGraphCheck::AMOUNT_MESSAGES);

        $before = null;

        $revision = DB::transaction(function () use ($workflowDefinition, $input, $save, &$before) {
            if (! $workflowDefinition->lockAtRevision($input['expected_revision'])) {
                return null;
            }

            $before = WorkflowStepChanges::base($workflowDefinition);

            return $save($workflowDefinition, $input['graph'])->fresh()->revision();
        });

        if ($revision === null) {
            return back()->withErrors(['revision' => __('settings.workflow_stale')]);
        }

        AuditLogger::record(event: 'workflow.draft_saved', actor: auth('staff')->user(), context: WorkflowStepChanges::context($before, $input['graph']), subject: $workflowDefinition->public_id);

        if (isset($input['save_id'])) {
            session(['workflow_saves' => array_slice([...session('workflow_saves', []), $input['save_id'] => $revision], -20, preserve_keys: true)]);
        }

        return back();
    }

    public function publish(Request $request, WorkflowDefinition $workflowDefinition, PublishWorkflowVersion $publish, ChangeWorkflowMode $change): RedirectResponse
    {
        $this->authorizeOwner();

        $input = $request->validate([
            'mode' => ['required', Rule::in([WorkflowMode::Draft->value, WorkflowMode::Automatic->value])],
            'expected_revision' => ['present', 'nullable', 'string'],
        ]);
        $mode = WorkflowMode::from($input['mode']);

        if ($mode === WorkflowMode::Automatic && ! config('automation.workflow_auto_send')) {
            return back()->withErrors(['mode' => __('settings.workflow_auto_locked')]);
        }

        $actor = auth('staff')->user();

        $before = $workflowDefinition->published?->graph;

        $version = DB::transaction(function () use ($workflowDefinition, $publish, $change, $mode, $actor, $input) {
            if (! $workflowDefinition->lockAtRevision($input['expected_revision'])) {
                return null;
            }

            $version = $publish($workflowDefinition);
            $change($workflowDefinition, $mode, $actor);

            return $version;
        });

        if ($version === null) {
            return back()->withErrors(['revision' => __('settings.workflow_stale')]);
        }

        AuditLogger::record(event: 'workflow.published', actor: $actor, context: ['version' => $version->version, 'mode' => $mode->value, ...WorkflowStepChanges::context($before, $version->graph)], subject: $workflowDefinition->public_id);

        return back();
    }

    /** Only the open draft goes; published and archived versions stay. */
    public function discardDraft(Request $request, WorkflowDefinition $workflowDefinition): RedirectResponse
    {
        $this->authorizeOwner();

        $expected = $request->validate(['expected_revision' => ['present', 'nullable', 'string']])['expected_revision'];

        $draft = DB::transaction(function () use ($workflowDefinition, $expected) {
            if (! $workflowDefinition->lockAtRevision($expected)) {
                return false;
            }

            $draft = $this->draft($workflowDefinition);
            $draft?->delete();

            return $draft;
        });

        if ($draft === false) {
            return back()->withErrors(['revision' => __('settings.workflow_stale')]);
        }

        if ($draft !== null) {
            AuditLogger::record(event: 'workflow.draft_discarded', actor: auth('staff')->user(), context: ['version' => $draft->version], subject: $workflowDefinition->public_id);
        }

        return back();
    }

    /** A dry run of the editor's graph on a real case. Nothing is sent. */
    public function testRun(Request $request, WorkflowDefinition $workflowDefinition, SimulateWorkflow $simulate, WorkflowGraphCheck $check, WorkflowAnchors $anchors, StartYearlyWorkflows $yearly, WorkflowActions $actions): JsonResponse
    {
        $this->authorizeOwner();

        $input = $request->validate([
            'graph' => ['required', 'array'],
            'case' => ['nullable', 'string'],
        ]);

        $case = isset($input['case'])
            ? ClientCase::query()->where('public_id', $input['case'])->firstOrFail()
            : $this->sampleCase();

        abort_if($case === null, 422);

        $errors = $check->errors($input['graph']);

        if ($errors !== []) {
            return response()->json([
                'message' => __('settings.workflow_invalid'),
                'errors' => array_map(fn (array $error) => ['nodeId' => $error['node_id'], 'code' => $error['code'], 'message' => $error['message']], $errors),
            ], 422);
        }

        $result = $simulate($input['graph'], $case, [], WorkflowMode::Draft);
        $trigger = collect($input['graph']['nodes'])->firstWhere('type', 'trigger');
        // A recurring date is the occurrence of the yearly trigger's date, so that date is what the case must carry.
        $occursOn = $trigger['params']['kind'] === 'yearly' ? $trigger['params']['anchor'] : null;
        $dated = collect($input['graph']['nodes'])
            ->filter(fn (array $node) => $node['type'] === 'wait' && $node['params']['kind'] === 'relative_date')
            ->pluck('params.anchor')
            ->map(fn (string $anchor) => $anchor === 'recurring_date' ? $occursOn ?? $anchor : $anchor)
            ->unique();
        $known = [...WorkflowAnchors::FROM_CASE, 'campaign_date', ...($occursOn === null ? [] : [$occursOn])];
        $params = collect($input['graph']['nodes'])->pluck('params', 'id');

        return response()->json([
            'case' => ['id' => $case->public_id, 'label' => $case->name],
            'steps' => array_map(fn ($step) => [
                'nodeId' => $step->nodeId,
                'at' => $step->at->toIso8601String(),
                'result' => $step->result?->value,
                'reason' => $step->reason?->label(),
                'until' => $step->until?->toIso8601String(),
                'calendar' => $step->calendar,
                'facts' => $step->reason === WorkflowReason::MissingFacts ? $actions->for($params[$step->nodeId]['kind'])?->missingFacts($params[$step->nodeId], $case) ?? [] : [],
                'anchor' => $step->reason === WorkflowReason::AnchorMissing
                    ? ($params[$step->nodeId]['anchor'] === 'recurring_date' ? $occursOn ?? 'recurring_date' : $params[$step->nodeId]['anchor'])
                    : null,
            ], $result->steps),
            'missing' => $dated->intersect($known)
                ->filter(fn (string $anchor) => $anchor === $occursOn ? $yearly->occurrence($anchor, $case) === null : $anchors->date($anchor, $case) === null)
                ->values()
                ->all(),
            'unsupported' => $dated->diff($known)->values()->all(),
        ]);
    }

    /** The text of one message block filled from a real case. Nothing is sent. */
    public function preview(Request $request, WorkflowDefinition $workflowDefinition, WorkflowPlaceholders $placeholders, MessageAction $message): JsonResponse
    {
        $this->authorizeOwner();

        $input = $request->validate([
            'subject' => ['nullable', 'string'],
            'body' => ['required', 'string'],
            'case' => ['nullable', 'string'],
        ]);

        $case = isset($input['case'])
            ? ClientCase::query()->where('public_id', $input['case'])->firstOrFail()
            : $this->sampleCase();

        abort_if($case === null, 422);

        if (isset($input['subject'])) {
            $mail = $message->write(['subject' => $input['subject'], 'body' => $input['body']], $case);
            [$subject, $body, $missing] = [$mail['subject'], $mail['body'], $mail['missing']];
        } else {
            [$body, $missing] = $placeholders->fill($input['body'], $case, $case->primaryContact());
            $subject = null;
        }

        return response()->json([
            'case' => ['id' => $case->public_id, 'label' => $case->name],
            'subject' => $subject,
            'body' => $body,
            'missing' => $missing,
        ]);
    }

    private function sampleCase(): ?ClientCase
    {
        return ClientCase::query()->latest('id')->first();
    }

    /** @return list<string> */
    private function channels(): array
    {
        $whatsapp = StudioIntegration::query()
            ->where('kind', IntegrationKind::WhatsappZernio)
            ->where('enabled', true)
            ->where('status', IntegrationStatus::Connected)
            ->exists();

        return ['mail', ...($whatsapp ? ['whatsapp'] : [])];
    }

    private function draft(WorkflowDefinition $definition): ?WorkflowVersion
    {
        return $definition->versions()->where('status', WorkflowVersionStatus::Draft)->first();
    }

    private function authorizeOwner(): void
    {
        abort_unless(auth('staff')->user()?->role === StaffRole::Admin, 404);
    }
}

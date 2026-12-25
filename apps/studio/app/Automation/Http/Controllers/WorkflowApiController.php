<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Actions\ChangeWorkflowMode;
use App\Automation\Actions\PublishWorkflowVersion;
use App\Automation\Actions\SaveWorkflowDraft;
use App\Automation\Actions\SimulateWorkflow;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowRunLog;
use App\Automation\Models\WorkflowVersion;
use App\Automation\Support\WorkflowGraphCheck;
use App\Automation\Support\WorkflowStepChanges;
use App\Crm\Models\ClientCase;
use App\Http\Controllers\Controller;
use App\Integration\Models\ApiToken;
use App\Models\StudioSettings;
use App\Models\User;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * AURIC-166: the api surface's workflow endpoints, which the MCP tools call.
 * Every caller here is a token, so every caller counts as an agent: it may
 * stop things but never start sending on its own. Automatic mode and lifting
 * the global pause stay with the owner's screen.
 */
class WorkflowApiController extends Controller
{
    public function __construct(private readonly WorkflowGraphCheck $check) {}

    public function index(): JsonResponse
    {
        $definitions = WorkflowDefinition::query()
            ->with(['published', 'versions' => fn ($query) => $query->where('status', WorkflowVersionStatus::Draft)])
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $definitions->map(fn (WorkflowDefinition $definition) => [
                'id' => $definition->public_id,
                'key' => $definition->key,
                'name' => $definition->name,
                'mode' => $definition->mode->value,
                'publishedVersion' => $definition->published?->version,
                'draftVersion' => $definition->versions->first()?->version,
            ])->all(),
            'paused' => StudioSettings::current()->workflows_paused,
        ]);
    }

    /** The graph's JSON Schema and each action's placeholders, exported by resources/js/lib/workflow/validate.test.ts. */
    public function schema(): JsonResponse
    {
        return response()->json([
            'data' => [
                ...json_decode((string) file_get_contents(resource_path('workflow/contract.json')), true),
                'modes' => array_column(WorkflowMode::cases(), 'value'),
            ],
        ]);
    }

    public function store(Request $request, SaveWorkflowDraft $save): JsonResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'key' => ['sometimes', 'string', 'max:80', 'alpha_dash:ascii', Rule::unique('workflow_definitions', 'key')->where('tenant_id', config('tenancy.tenant_id'))],
            'graph' => ['sometimes', 'array'],
        ]);

        $definition = DB::transaction(function () use ($input, $save) {
            $definition = WorkflowDefinition::create([
                'key' => $input['key'] ?? $this->freeKey($input['name']),
                'name' => $input['name'],
                'mode' => WorkflowMode::Off,
            ]);

            if (isset($input['graph'])) {
                $save($definition, $input['graph']);
            }

            return $definition;
        });

        AuditLogger::record(event: 'workflow.created', actor: $this->actor(), context: $this->agentContext(), subject: $definition->public_id);

        return response()->json(['data' => $this->detail($definition)], 201);
    }

    public function show(WorkflowDefinition $workflow): JsonResponse
    {
        return response()->json(['data' => $this->detail($workflow)]);
    }

    public function duplicate(Request $request, WorkflowDefinition $workflow, SaveWorkflowDraft $save): JsonResponse
    {
        $name = $request->validate(['name' => ['sometimes', 'string', 'max:120']])['name'] ?? $workflow->name.' (Kopie)';
        $graph = ($this->draft($workflow) ?? $workflow->published)?->graph;

        $copy = DB::transaction(function () use ($workflow, $name, $graph, $save) {
            $copy = WorkflowDefinition::create([
                'key' => $this->freeKey($name),
                'name' => $name,
                'mode' => WorkflowMode::Off,
                'source_template_key' => $workflow->source_template_key,
                'source_template_version' => $workflow->source_template_version,
            ]);

            if ($graph !== null) {
                $save($copy, $graph);
            }

            return $copy;
        });

        AuditLogger::record(event: 'workflow.created', actor: $this->actor(), context: [...$this->agentContext(), 'duplicate_of' => $workflow->public_id], subject: $copy->public_id);

        return response()->json(['data' => $this->detail($copy)], 201);
    }

    /** Saving keeps an invalid graph; only publishing refuses one. */
    public function saveDraft(Request $request, WorkflowDefinition $workflow, SaveWorkflowDraft $save): JsonResponse
    {
        $input = $request->validate([
            'graph' => ['required', 'array'],
            'expected_revision' => ['present', 'nullable', 'string'],
        ]);
        $request->validate(WorkflowGraphCheck::AMOUNT_RULES, WorkflowGraphCheck::AMOUNT_MESSAGES);

        $before = null;

        $saved = DB::transaction(function () use ($workflow, $input, $save, &$before) {
            WorkflowDefinition::query()->whereKey($workflow->getKey())->lockForUpdate()->first();

            $draft = $this->draft($workflow);

            if ($draft?->revision() !== $input['expected_revision']) {
                return false;
            }

            $before = WorkflowStepChanges::base($workflow);
            $save($workflow, $input['graph']);

            return true;
        });

        abort_unless($saved, 409, 'Der Entwurf wurde inzwischen geändert. Lies ihn neu und speichere dann.');

        AuditLogger::record(event: 'workflow.draft_saved', actor: $this->actor(), context: [...$this->agentContext(), ...WorkflowStepChanges::context($before, $input['graph'])], subject: $workflow->public_id);

        return response()->json(['data' => $this->detail($workflow)]);
    }

    public function validateGraph(Request $request, WorkflowDefinition $workflow): JsonResponse
    {
        $graph = $request->validate(['graph' => ['sometimes', 'array']])['graph']
            ?? $this->draft($workflow)?->graph
            ?? abort(422, 'Kein Entwurf vorhanden.');

        $errors = $this->errors($graph);

        return response()->json(['data' => ['valid' => $errors === [], 'errors' => $errors]]);
    }

    public function publish(WorkflowDefinition $workflow, PublishWorkflowVersion $publish): JsonResponse
    {
        abort_if($workflow->mode === WorkflowMode::Automatic, 403, 'Einen automatischen Workflow veröffentlicht nur der Inhaber in Auri. Stell ihn vorher auf draft.');

        $draft = $this->draft($workflow) ?? abort(422, 'Kein Entwurf vorhanden.');
        $errors = $this->errors($draft->graph);

        if ($errors !== []) {
            return response()->json(['message' => 'Der Entwurf hat Fehler.', 'errors' => $errors], 422);
        }

        $before = $workflow->published?->graph;
        $version = $publish($workflow);

        AuditLogger::record(event: 'workflow.published', actor: $this->actor(), context: [...$this->agentContext(), 'version' => $version->version, ...WorkflowStepChanges::context($before, $version->graph)], subject: $workflow->public_id);

        return response()->json(['data' => $this->detail($workflow)]);
    }

    public function mode(Request $request, WorkflowDefinition $workflow, ChangeWorkflowMode $change): JsonResponse
    {
        $mode = WorkflowMode::from($request->validate([
            'mode' => ['required', Rule::enum(WorkflowMode::class)],
        ])['mode']);

        abort_if($mode === WorkflowMode::Automatic, 403, 'Automatisch stellt nur der Inhaber in Auri ein.');
        abort_if($mode === WorkflowMode::Draft && $workflow->published === null, 422, 'Erst veröffentlichen.');

        $change($workflow, $mode, $this->actor(), $this->agentContext());

        return response()->json(['data' => $this->detail($workflow)]);
    }

    public function pause(Request $request, UpdateStudioSetting $settings): JsonResponse
    {
        $paused = $request->validate(['paused' => ['required', 'boolean']])['paused'];

        abort_unless($paused, 403, 'Die Pause hebt nur der Inhaber auf.');

        $settings('workflows_paused', true, $this->actor(), $this->agentContext());

        return response()->json(['data' => ['paused' => true]]);
    }

    public function runs(WorkflowDefinition $workflow): JsonResponse
    {
        return $this->runList($workflow->runs());
    }

    public function caseRuns(ClientCase $case): JsonResponse
    {
        return $this->runList(WorkflowRun::query()->where('case_id', $case->id));
    }

    public function run(WorkflowRun $run): JsonResponse
    {
        $run->load(['definition', 'version', 'case', 'logs' => fn ($query) => $query->orderBy('occurred_at')->orderBy('id')]);

        return response()->json(['data' => [
            ...$this->runSummary($run),
            'log' => $run->logs->map(fn (WorkflowRunLog $log) => [
                'nodeId' => $log->node_id,
                'occurredAt' => $log->occurred_at->toIso8601String(),
                'result' => $log->result->value,
                'reasonCode' => $log->reason_code,
                'reasonText' => $log->reason_text,
                'channel' => $log->channel,
                'version' => $log->version,
            ])->all(),
        ]]);
    }

    /** A dry run on the draft, or on a graph sent along, for one real case. */
    public function simulate(Request $request, WorkflowDefinition $workflow, SimulateWorkflow $simulate): JsonResponse
    {
        $input = $request->validate([
            'case' => ['required', 'string'],
            'graph' => ['sometimes', 'array'],
            'mode' => ['sometimes', Rule::in([WorkflowMode::Draft->value, WorkflowMode::Automatic->value])],
            'events' => ['sometimes', 'array'],
            'events.*.at' => ['required', 'date'],
            'events.*.event' => ['required', 'string'],
        ]);

        $case = ClientCase::query()->where('public_id', $input['case'])->firstOrFail();
        $graph = $input['graph'] ?? ($this->draft($workflow) ?? $workflow->published)?->graph ?? abort(422, 'Kein Entwurf vorhanden.');
        $errors = $this->errors($graph);

        if ($errors !== []) {
            return response()->json(['message' => 'Der Entwurf hat Fehler.', 'errors' => $errors], 422);
        }

        $result = $simulate($graph, $case, $input['events'] ?? [], WorkflowMode::from($input['mode'] ?? WorkflowMode::Draft->value));

        return response()->json(['data' => [
            'status' => $result->status->value,
            'steps' => array_map(fn ($step) => [
                'nodeId' => $step->nodeId,
                'type' => $step->type,
                'at' => $step->at->toIso8601String(),
                'result' => $step->result?->value,
                'reason' => $step->reason?->value,
                'until' => $step->until?->toIso8601String(),
            ], $result->steps),
        ]]);
    }

    /** @return array<string, mixed> */
    private function detail(WorkflowDefinition $definition): array
    {
        $definition = $definition->fresh(['published']);
        $draft = $this->draft($definition);

        return [
            'id' => $definition->public_id,
            'key' => $definition->key,
            'name' => $definition->name,
            'mode' => $definition->mode->value,
            'sourceTemplateKey' => $definition->source_template_key,
            'published' => $definition->published === null ? null : [
                'version' => $definition->published->version,
                'publishedAt' => $definition->published->published_at->toIso8601String(),
                'graph' => $definition->published->graph,
            ],
            'draft' => $draft === null ? null : [
                'version' => $draft->version,
                'revision' => $draft->revision(),
                'graph' => $draft->graph,
                'errors' => $this->errors($draft->graph),
            ],
        ];
    }

    private function draft(WorkflowDefinition $definition): ?WorkflowVersion
    {
        return $definition->versions()->where('status', WorkflowVersionStatus::Draft)->first();
    }

    /**
     * @param  array<string, mixed>  $graph
     * @return list<array{nodeId: ?string, code: string, message: string}>
     */
    private function errors(array $graph): array
    {
        return array_map(fn (array $error) => [
            'nodeId' => $error['node_id'],
            'code' => $error['code'],
            'message' => $error['message'],
        ], $this->check->errors($graph));
    }

    private function freeKey(string $name): string
    {
        $base = Str::slug($name) ?: 'workflow';
        $key = $base;

        for ($n = 2; WorkflowDefinition::query()->where('key', $key)->exists(); $n++) {
            $key = "{$base}-{$n}";
        }

        return $key;
    }

    /** @param  Relation<WorkflowRun>|Builder<WorkflowRun>  $query */
    private function runList($query): JsonResponse
    {
        $runs = $query->with(['definition', 'version', 'case'])->latest('id')->limit(100)->get();

        return response()->json(['data' => $runs->map($this->runSummary(...))->all()]);
    }

    /** @return array<string, mixed> */
    private function runSummary(WorkflowRun $run): array
    {
        return [
            'id' => $run->public_id,
            'workflow' => $run->definition->public_id,
            'workflowName' => $run->definition->name,
            'case' => $run->case->public_id,
            'version' => $run->version->version,
            'status' => $run->status->value,
            'currentNodeId' => $run->current_node_id,
            'wakeAt' => $run->wake_at?->toIso8601String(),
            'waitDeadline' => $run->wait_deadline?->toIso8601String(),
            'startedAt' => $run->created_at->toIso8601String(),
        ];
    }

    private function actor(): ?User
    {
        $principal = request()->user('api');

        return $principal instanceof User ? $principal : null;
    }

    /** @return array<string, string> */
    private function agentContext(): array
    {
        $principal = request()->user('api');

        return ['via' => 'agent', ...$principal instanceof ApiToken ? ['api_token' => $principal->public_id] : []];
    }
}

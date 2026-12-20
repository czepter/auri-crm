<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Actions\SaveWorkflowDraft;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowVersion;
use App\Automation\Support\WorkflowPlaceholders;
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
use App\Integration\Models\StudioIntegration;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** AURIC-169: the owner's canvas for a workflow's draft. Publishing comes later. */
class WorkflowEditorController extends Controller
{
    public function show(WorkflowDefinition $workflowDefinition, CrmVocabulary $vocabulary): Response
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
                'publishedVersion' => $published?->version,
                'draftVersion' => $draft?->version,
                'revision' => $draft?->revision(),
                'graph' => ($draft ?? $published)?->graph,
            ],
            'studio' => [
                'channels' => $this->channels(),
                'projectTypes' => ProjectType::query()->active()->orderBy('sort_order')->pluck('key')->all(),
                'stages' => $vocabulary->ordered(StagePipeline::Lead)
                    ->filter(fn (Stage $stage) => $stage->is_active && $stage->anchor !== StageAnchor::Won)
                    ->map(fn (Stage $stage) => ['key' => $stage->key, 'name' => $stage->name])
                    ->values()
                    ->all(),
                'sampleCase' => $sample === null ? null : ['id' => $sample->public_id, 'label' => $sample->name],
            ],
        ]);
    }

    public function saveDraft(Request $request, WorkflowDefinition $workflowDefinition, SaveWorkflowDraft $save): RedirectResponse
    {
        $this->authorizeOwner();

        $input = $request->validate([
            'graph' => ['required', 'array'],
            'expected_revision' => ['present', 'nullable', 'string'],
        ]);

        $saved = DB::transaction(function () use ($workflowDefinition, $input, $save) {
            WorkflowDefinition::query()->whereKey($workflowDefinition->getKey())->lockForUpdate()->first();

            if ($this->draft($workflowDefinition)?->revision() !== $input['expected_revision']) {
                return false;
            }

            $save($workflowDefinition, $input['graph']);

            return true;
        });

        if (! $saved) {
            return back()->withErrors(['graph' => __('settings.workflow_stale')]);
        }

        AuditLogger::record(event: 'workflow.draft_saved', actor: auth('staff')->user(), subject: $workflowDefinition->public_id);

        return back();
    }

    /** The text of one message block filled from a real case. Nothing is sent. */
    public function preview(Request $request, WorkflowDefinition $workflowDefinition, WorkflowPlaceholders $placeholders): JsonResponse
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

        $contact = $case->primaryContact();
        [$body, $missingBody] = $placeholders->fill($input['body'], $case, $contact);
        [$subject, $missingSubject] = $placeholders->fill($input['subject'] ?? '', $case, $contact);

        return response()->json([
            'case' => ['id' => $case->public_id, 'label' => $case->name],
            'subject' => isset($input['subject']) ? $subject : null,
            'body' => $body,
            'missing' => array_values(array_unique([...$missingSubject, ...$missingBody])),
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

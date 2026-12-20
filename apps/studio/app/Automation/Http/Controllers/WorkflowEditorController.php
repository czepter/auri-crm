<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Actions\SaveWorkflowDraft;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowVersion;
use App\Crm\Models\ProjectType;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Integration\Enums\IntegrationKind;
use App\Integration\Enums\IntegrationStatus;
use App\Integration\Models\StudioIntegration;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** AURIC-169: the owner's canvas for a workflow's draft. Publishing and the block forms come later. */
class WorkflowEditorController extends Controller
{
    public function show(WorkflowDefinition $workflowDefinition): Response
    {
        $this->authorizeOwner();

        $draft = $this->draft($workflowDefinition);
        $published = $workflowDefinition->published;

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

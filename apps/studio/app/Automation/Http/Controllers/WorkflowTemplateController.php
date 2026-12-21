<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Actions\CreateBlankWorkflow;
use App\Automation\Actions\DuplicateWorkflow;
use App\Automation\Actions\PublishWorkflowVersion;
use App\Automation\Actions\ResetWorkflowToTemplate;
use App\Automation\Actions\SaveWorkflowDraft;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WorkflowTemplateController extends Controller
{
    public function store(Request $request, CreateBlankWorkflow $create): RedirectResponse
    {
        $this->authorizeOwner();
        $input = $request->validate(['name' => ['required', 'string', 'max:120']]);

        return to_route('workflows.edit', $create($input['name']));
    }

    public function duplicate(Request $request, WorkflowDefinition $workflowDefinition, DuplicateWorkflow $duplicate): RedirectResponse
    {
        $this->authorizeOwner();
        $copy = $duplicate($workflowDefinition);

        return $request->boolean('to_editor') ? to_route('workflows.edit', $copy) : back();
    }

    public function reset(WorkflowDefinition $workflowDefinition, ResetWorkflowToTemplate $reset): RedirectResponse
    {
        $this->authorizeOwner();
        $reset($workflowDefinition);

        return back();
    }

    public function applyStandard(WorkflowDefinition $workflowDefinition, ResetWorkflowToTemplate $reset, PublishWorkflowVersion $publish): RedirectResponse
    {
        $this->authorizeOwner();

        $version = DB::transaction(function () use ($workflowDefinition, $reset, $publish) {
            $reset($workflowDefinition);

            return $publish($workflowDefinition);
        });

        AuditLogger::record(event: 'workflow.published', actor: auth('staff')->user(), context: ['version' => $version->version, 'standard' => true], subject: $workflowDefinition->public_id);

        return back();
    }

    public function restore(WorkflowDefinition $workflowDefinition, int $version, SaveWorkflowDraft $save, PublishWorkflowVersion $publish): RedirectResponse
    {
        $this->authorizeOwner();

        $old = $workflowDefinition->versions()->where('version', $version)->where('status', WorkflowVersionStatus::Archived)->firstOrFail();

        $published = DB::transaction(function () use ($workflowDefinition, $old, $save, $publish) {
            $save($workflowDefinition, $old->graph)->update(['source_template_version' => $old->source_template_version, 'restored_from' => $old->version]);

            $workflowDefinition->update(['source_template_version' => $old->source_template_version ?? 0]);

            return $publish($workflowDefinition);
        });

        AuditLogger::record(event: 'workflow.restored', actor: auth('staff')->user(), context: ['version' => $published->version, 'from' => $old->version], subject: $workflowDefinition->public_id);

        return back();
    }

    public function destroy(WorkflowDefinition $workflowDefinition): RedirectResponse
    {
        $this->authorizeOwner();

        // Runs pin their version with ON DELETE RESTRICT, so they go before the versions the cascade removes.
        DB::transaction(function () use ($workflowDefinition) {
            $workflowDefinition->runs()->delete();
            $workflowDefinition->delete();
        });

        AuditLogger::record(event: 'workflow.deleted', actor: auth('staff')->user(), context: ['name' => $workflowDefinition->name], subject: $workflowDefinition->public_id);

        return to_route('automations.index');
    }

    private function authorizeOwner(): void
    {
        abort_unless(auth('staff')->user()?->role === StaffRole::Admin, 404);
    }
}

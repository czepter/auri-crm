<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Actions\CreateBlankWorkflow;
use App\Automation\Actions\DuplicateWorkflow;
use App\Automation\Actions\ResetWorkflowToTemplate;
use App\Automation\Models\WorkflowDefinition;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class WorkflowTemplateController extends Controller
{
    public function store(CreateBlankWorkflow $create): RedirectResponse
    {
        $this->authorizeOwner();

        return to_route('workflows.edit', $create());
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

    private function authorizeOwner(): void
    {
        abort_unless(auth('staff')->user()?->role === StaffRole::Admin, 404);
    }
}

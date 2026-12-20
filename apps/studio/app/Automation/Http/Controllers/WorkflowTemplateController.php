<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Actions\DuplicateWorkflow;
use App\Automation\Actions\ResetWorkflowToTemplate;
use App\Automation\Models\WorkflowDefinition;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

class WorkflowTemplateController extends Controller
{
    public function duplicate(WorkflowDefinition $workflowDefinition, DuplicateWorkflow $duplicate): RedirectResponse
    {
        $this->authorizeOwner();
        $duplicate($workflowDefinition);

        return back();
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

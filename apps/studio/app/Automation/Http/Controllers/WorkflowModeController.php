<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Actions\ChangeWorkflowMode;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\WorkflowDefinition;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Only the owner decides what runs on its own and when everything stops. */
class WorkflowModeController extends Controller
{
    public function pause(Request $request, UpdateStudioSetting $settings): RedirectResponse
    {
        $this->authorizeOwner();

        $paused = $request->validate(['paused' => ['required', 'boolean']])['paused'];
        $settings('workflows_paused', $paused, auth('staff')->user());

        return back()->with('status', __($paused ? 'settings.workflows_paused' : 'settings.workflows_resumed'));
    }

    public function update(Request $request, WorkflowDefinition $workflowDefinition, ChangeWorkflowMode $change): RedirectResponse
    {
        $this->authorizeOwner();

        $mode = WorkflowMode::from($request->validate([
            'mode' => ['required', Rule::enum(WorkflowMode::class)],
        ])['mode']);

        $change($workflowDefinition, $mode, auth('staff')->user());

        return back();
    }

    private function authorizeOwner(): void
    {
        abort_unless(auth('staff')->user()?->role === StaffRole::Admin, 404);
    }
}

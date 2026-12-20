<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\WorkflowDefinition;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Only the owner decides what runs on its own and when everything stops. */
class WorkflowModeController extends Controller
{
    public function pause(Request $request, UpdateStudioSetting $settings): RedirectResponse
    {
        $this->authorizeOwner();

        $settings('workflows_paused', $request->validate(['paused' => ['required', 'boolean']])['paused'], auth('staff')->user());

        return back();
    }

    public function update(Request $request, WorkflowDefinition $workflowDefinition): RedirectResponse
    {
        $this->authorizeOwner();

        $mode = WorkflowMode::from($request->validate([
            'mode' => ['required', Rule::enum(WorkflowMode::class)],
        ])['mode']);

        $old = $workflowDefinition->mode;
        $workflowDefinition->update(['mode' => $mode]);

        if ($old !== $mode) {
            AuditLogger::record(
                event: 'workflow.mode_changed',
                actor: auth('staff')->user(),
                context: ['old' => $old->value, 'new' => $mode->value],
                subject: $workflowDefinition->public_id,
            );
        }

        return back();
    }

    private function authorizeOwner(): void
    {
        abort_unless(auth('staff')->user()?->role === StaffRole::Admin, 404);
    }
}

<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Actions\ChangeWorkflowMode;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\WorkflowDefinition;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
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

    /** AURIC-149: the studio chooses the legal basis of its care mails and words its own objection notice. */
    public function careMails(Request $request, UpdateStudioSetting $settings): RedirectResponse
    {
        $this->authorizeOwner();

        $validated = $request->validate([
            'basis' => ['required', 'in:opt_out,opt_in'],
            'notice' => ['nullable', 'string', 'max:2000'],
        ]);

        $notice = trim($validated['notice'] ?? '');
        $default = StudioSettings::defaultCareMailNotice(StudioSettings::current()->client_register);

        $settings('care_mail_basis', $validated['basis'], auth('staff')->user());
        // The unchanged standard text stays unset, so it keeps following the studio's Du or Sie.
        $settings('care_mail_notice', $notice === '' || $notice === $default ? null : $notice, auth('staff')->user());

        return back();
    }

    /** AURIC-148: how far ahead a free requested date still counts as short notice. */
    public function shortNotice(Request $request, UpdateStudioSetting $settings): RedirectResponse
    {
        $this->authorizeOwner();

        $days = (int) $request->validate(['days' => ['required', 'integer', 'min:0', 'max:365']])['days'];
        $settings('short_notice_days', $days, auth('staff')->user());

        return back();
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

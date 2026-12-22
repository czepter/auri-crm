<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Actions\CreateBlankWorkflow;
use App\Automation\Actions\DuplicateWorkflow;
use App\Automation\Actions\PublishWorkflowVersion;
use App\Automation\Actions\ResetWorkflowToTemplate;
use App\Automation\Actions\SaveWorkflowDraft;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Support\WorkflowTemplates;
use App\Concerns\AuthorizesStaffSettings;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Support\AuditLogger;
use App\Support\LiveUpdate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class WorkflowTemplateController extends Controller
{
    use AuthorizesStaffSettings;

    public function index(WorkflowTemplates $workflowTemplates): Response
    {
        $this->authorizeSettings();
        $templates = array_column($workflowTemplates->all(), 'version', 'key');
        $zone = StudioSettings::current()->localTimezone();

        $definitions = WorkflowDefinition::query()->with('versions:id,workflow_definition_id,version,status')->orderBy('name')->get();
        $lastRuns = WorkflowRun::query()
            ->selectRaw('distinct on (workflow_definition_id) workflow_runs.*')
            ->whereIn('workflow_definition_id', $definitions->modelKeys())
            ->orderBy('workflow_definition_id')
            ->orderByDesc('updated_at')
            ->with('case:id,public_id')
            ->get()
            ->keyBy('workflow_definition_id');

        return Inertia::render('Settings/Automations', [
            'notSent' => $this->notSent($zone),
            'timezone' => LiveUpdate::live($zone),
            'workflows' => $definitions
                ->sortBy(fn (WorkflowDefinition $workflow) => $workflow->source_template_key === null ? PHP_INT_MAX : (int) array_search($workflow->source_template_key, array_keys($templates), true))
                ->values()
                ->map(fn (WorkflowDefinition $workflow) => [
                    'id' => $workflow->public_id,
                    'name' => $workflow->name,
                    'mode' => $workflow->mode->value,
                    'stopped' => $workflow->stopped_at === null ? null : ['reason' => $workflow->stopped_reason, 'failures' => $workflow->consecutive_failures],
                    'resettable' => $workflow->source_template_key !== null,
                    'update' => $workflowTemplates->update($workflow),
                    'draftVersion' => $draft = $workflow->versions->firstWhere('status', WorkflowVersionStatus::Draft)?->version,
                    'nextVersion' => $draft ?? (int) $workflow->versions->max('version') + 1,
                    'lastRun' => ($run = $lastRuns->get($workflow->id)) === null ? null : [
                        'at' => $run->updated_at->setTimezone($zone)->toIso8601String(),
                        'failed' => $run->status === WorkflowRunStatus::Failed,
                        'status' => $run->status->value,
                        'case' => $run->case?->public_id,
                    ],
                ])
                ->all(),
            'workflowsPaused' => StudioSettings::current()->workflows_paused,
            'careMails' => [
                'basis' => StudioSettings::current()->care_mail_basis,
                'notice' => StudioSettings::current()->care_mail_notice,
                'defaultNotice' => StudioSettings::defaultCareMailNotice(StudioSettings::current()->client_register),
            ],
            'canManageWorkflows' => auth('staff')->user()?->role === StaffRole::Admin,
            'autoSend' => (bool) config('automation.workflow_auto_send'),
        ]);
    }

    /**
     * What the switch to workflows found already past its day and sent to nobody.
     *
     * @return list<array{id: string, case: ?array{id: string, name: string}, rule: ?string, date: string}>
     */
    private function notSent(string $zone): array
    {
        return AutomationRun::query()
            ->where('error', AutomationRun::OVERDUE)
            ->with('anchorable')
            ->orderBy('fired_at')
            ->get()
            ->map(function (AutomationRun $run) use ($zone) {
                $case = $run->anchorable === null ? null : AutomationRun::projectOf($run->anchorable);

                return [
                    'id' => $run->public_id,
                    'case' => $case === null ? null : ['id' => $case->public_id, 'name' => $case->name],
                    'rule' => $run->subject,
                    'date' => $run->fired_at->setTimezone($zone)->format('d.m.Y'),
                ];
            })
            ->all();
    }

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

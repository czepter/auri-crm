<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Actions\FireAutomationRule;
use App\Automation\Actions\TakeOverLegacyInstances;
use App\Automation\Data\AutomationRuleData;
use App\Automation\Data\AutomationRunData;
use App\Automation\Enums\AutomationAction;
use App\Automation\Enums\AutomationAnchor;
use App\Automation\Enums\AutomationCondition;
use App\Automation\Enums\AutomationOffsetDirection;
use App\Automation\Enums\AutomationRecipient;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\AutomationTriggerType;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\AutomationRule;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Notifications\AutomationReminder;
use App\Automation\Support\WorkflowTemplates;
use App\Catalog\Support\InquiryMergeData;
use App\Concerns\AuthorizesStaffSettings;
use App\Crm\Events\LeadCaptured;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ProjectType;
use App\Documents\Support\DocumentMergeData;
use App\Documents\Support\MergeFieldResolver;
use App\Documents\Support\MergeFieldVocabulary;
use App\Enums\SchedulingEngine;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Models\User;
use App\Notifications\Support\MailPreview;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Support\InvoiceMergeData;
use App\Portal\Support\ClientAudience;
use App\Support\AuditLogger;
use App\Support\LiveUpdate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Visus\Cuid2\Cuid2;

/**
 * E-14: the screen E-08's rules never had. Until this controller they could
 * only be created by SeedDefaultAutomationRulesCommand, which meant a studio
 * could read its own automation in config and nowhere else.
 */
class AutomationRuleController extends Controller
{
    use AuthorizesStaffSettings;

    public function index(WorkflowTemplates $workflowTemplates): Response
    {
        $this->authorizeSettings();
        $templates = array_column($workflowTemplates->all(), 'version', 'key');

        $engine = StudioSettings::current()->scheduling_engine === SchedulingEngine::Engine;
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
            // After the cutover the old rules are read-only history, shown nowhere.
            ...($engine ? [] : ['rules' => LiveUpdate::live(AutomationRuleData::collect(
                AutomationRule::query()->withCount(['runs as drafts_count' => fn ($runs) => $runs->where('status', AutomationRunStatus::AwaitingApproval)])->orderBy('name')->get()->map(AutomationRuleData::fromModel(...))
            ))]),
            'notSent' => $engine ? $this->notSent($zone) : [],
            // Der Sweep laeuft in Studiozeit, nicht in Containerzeit. Wer
            // die Spalte "letzter Lauf" liest, liest sie auf dieser Uhr.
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
     * What the cutover found already past its day and sent to nobody.
     *
     * @return list<array{id: string, case: ?array{id: string, name: string}, rule: ?string, date: string}>
     */
    private function notSent(string $zone): array
    {
        return AutomationRun::query()
            ->where('error', TakeOverLegacyInstances::OVERDUE)
            ->with(['rule', 'anchorable'])
            ->orderBy('fired_at')
            ->get()
            ->map(function (AutomationRun $run) use ($zone) {
                $case = $run->anchorable === null ? null : FireAutomationRule::projectOf($run->anchorable);

                return [
                    'id' => $run->public_id,
                    'case' => $case === null ? null : ['id' => $case->public_id, 'name' => $case->name],
                    'rule' => $run->rule?->name,
                    'date' => $run->fired_at->setTimezone($zone)->format('d.m.Y'),
                ];
            })
            ->all();
    }

    private function authorizeRules(): void
    {
        $this->authorizeSettings();
        abort_if(StudioSettings::current()->scheduling_engine === SchedulingEngine::Engine, 404);
    }

    public function edit(AutomationRule $automationRule): Response
    {
        $this->authorizeRules();
        $automationRule->loadCount(['runs as drafts_count' => fn ($runs) => $runs->where('status', AutomationRunStatus::AwaitingApproval)]);

        return Inertia::render('Settings/AutomationRule', [
            'rule' => LiveUpdate::live(AutomationRuleData::fromModel($automationRule)),
            'eventClause' => $automationRule->event_class === null ? null : __('settings.event_clauses.'.class_basename($automationRule->event_class)),
            'anchors' => array_map(
                fn (AutomationAnchor $anchor) => [...$this->options([$anchor])[0], 'noun' => $anchor->noun(), 'at' => $anchor->at(), 'canBefore' => $anchor->canBefore()],
                AutomationAnchor::cases(),
            ),
            'recipients' => LiveUpdate::live($this->options(array_values(array_filter(
                AutomationRecipient::cases(),
                fn (AutomationRecipient $case) => $case !== AutomationRecipient::Crew || ! User::soloStudio(),
            )))),
            'conditions' => array_map(
                fn (AutomationCondition $condition) => [...$this->options([$condition])[0], 'clause' => $condition->clause()],
                AutomationCondition::cases(),
            ),
            // A client rule is always a draft; only the studio side has a choice.
            'actions' => $this->options([AutomationAction::Notice, AutomationAction::Task]),
            'projectTypes' => LiveUpdate::live(ProjectType::query()->active()->orderBy('sort_order')->get()
                ->map(fn (ProjectType $type) => ['value' => $type->key, 'label' => $type->name])
                ->all()),
            // The same vocabulary and the same sample values the document
            // templates show, so a field means one thing in both places.
            'mergeFields' => self::mergeFields($automationRule),
            'previewProjects' => $this->previewProjects($automationRule->project_type, $automationRule->anchor === AutomationAnchor::InstallmentDue),
            'testRecipient' => auth('staff')->user()->email,
            'runs' => LiveUpdate::live(AutomationRunData::collect(
                $automationRule->runs()->with('anchorable')->latest('fired_at')->limit(20)->get()
                    ->map(AutomationRunData::fromModel(...))
            )),
        ]);
    }

    public function store(): RedirectResponse
    {
        $this->authorizeRules();

        $informal = StudioSettings::current()->client_register === 'informal';

        $rule = AutomationRule::create([
            'name' => 'Neue Regel',
            'anchor' => AutomationAnchor::PrimaryShoot,
            'offset_days' => 7,
            'direction' => AutomationOffsetDirection::Before,
            'recipient_type' => AutomationRecipient::Client,
            'action' => AutomationAction::MailDraft,
            'is_active' => false,
            'notification_subject' => 'Wir sehen uns am {{ shoot.date }}',
            'notification_body' => ($informal ? 'Hallo' : 'Guten Tag')." {{ contact.name }},\n\nam {{ shoot.date }} ist es so weit, und wir freuen uns schon darauf.",
            // The key is the seeder's join column, never a studio's to pick.
            'key' => 'custom-'.(new Cuid2(12)),
            'trigger_type' => AutomationTriggerType::DateOffset,
        ]);

        AuditLogger::record('automation_rule.created', auth('staff')->user(), ['name' => $rule->name], $rule->key);

        return redirect("/workflows/regeln/{$rule->public_id}");
    }

    public function update(Request $request, AutomationRule $automationRule): RedirectResponse
    {
        $this->authorizeRules();

        $live = $automationRule->is_active && $automationRule->recipient_type === AutomationRecipient::Client;
        $confirmed = $request->boolean('previewed');
        $automationRule->fill($this->validated($request, $automationRule));

        if ($automationRule->is_active && ! $live && ! $confirmed && $automationRule->awaitsPreview()) {
            throw ValidationException::withMessages(['is_active' => __('settings.preview_missing')]);
        }

        $automationRule->save();

        // A second write: the first one clears the confirmation of a changed text.
        if ($confirmed) {
            $automationRule->forceFill(['previewed_at' => now(), 'previewed_by_id' => auth('staff')->id()])->save();
        }

        AuditLogger::record('automation_rule.updated', auth('staff')->user(), ['name' => $automationRule->name], $automationRule->key);

        return back();
    }

    public function preview(Request $request, AutomationRule $automationRule, DocumentMergeData $merge, ClientAudience $clients): JsonResponse
    {
        $this->authorizeRules();

        $validator = Validator::make($request->query(), [
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['nullable', 'string', 'max:5000'],
            'project' => ['nullable', 'string', Rule::exists(ClientCase::class, 'public_id')],
            'anchor' => ['nullable', Rule::enum(AutomationAnchor::class)],
            'project_type' => ['nullable', 'string', Rule::exists(ProjectType::class, 'key')],
            'q' => ['nullable', 'string', 'max:100'],
            'recipient' => ['nullable', Rule::enum(AutomationRecipient::class)],
        ], [], __('settings.fields'));

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $input = $validator->validated();
        $data = $this->previewData($automationRule, $input, $merge);
        $reminder = $this->reminder($input, $data);
        $recipient = AutomationRecipient::tryFrom($input['recipient'] ?? '') ?? $automationRule->recipient_type;

        return response()->json([
            'draft' => $recipient === AutomationRecipient::Client,
            'to' => $recipient === AutomationRecipient::Client
                ? $this->clientNames($automationRule, $input['project'] ?? null, $data, $clients)
                : $recipient->label(),
            'subject' => $reminder->subject(),
            'html' => MailPreview::html($reminder, (object) []),
            'samples' => collect(self::mergeFields($automationRule))
                ->mapWithKeys(fn (array $field) => [$field['path'] => data_get($data, $field['path'])])
                ->filter(fn ($value) => $value !== null)
                ->map(fn ($value) => (string) $value)
                ->all(),
            ...($request->query->has('project_type') || $request->query->has('anchor')
                ? ['projects' => $this->previewProjects($input['project_type'] ?? null, ($input['anchor'] ?? null) === AutomationAnchor::InstallmentDue->value, $input['q'] ?? null, $input['project'] ?? null)]
                : []),
        ]);
    }

    public function testMail(Request $request, AutomationRule $automationRule, DocumentMergeData $merge): RedirectResponse
    {
        $this->authorizeRules();

        $knownFields = $this->knownFields($automationRule, $request->input('anchor') === AutomationAnchor::InstallmentDue->value);
        $input = $request->validate([
            'subject' => ['required', 'string', 'max:255', $knownFields],
            'body' => ['required', 'string', 'max:5000', $knownFields],
            'project' => ['nullable', 'string', Rule::exists(ClientCase::class, 'public_id')],
            'anchor' => ['nullable', Rule::enum(AutomationAnchor::class)],
            'project_type' => ['nullable', 'string', Rule::exists(ProjectType::class, 'key')],
        ], [], __('settings.fields'));
        $user = auth('staff')->user();

        // Straight to the mail channel: a test is neither held back by the
        // user's notification preferences nor an entry in their inbox.
        Notification::sendNow($user, $this->reminder($input, $this->previewData($automationRule, $input, $merge)), ['mail']);

        return back()->with('status', __('settings.test_mail_sent', ['email' => $user->email]));
    }

    public function destroy(AutomationRule $automationRule): RedirectResponse
    {
        $this->authorizeRules();

        $automationRule->delete();

        AuditLogger::record('automation_rule.deleted', auth('staff')->user(), ['name' => $automationRule->name], $automationRule->key);

        return redirect('/workflows');
    }

    /**
     * An event rule carries no anchor and no offset — AutomationRule::booted()
     * refuses one that does, so requiring them here would make the seeded
     * Buchungsbestaetigung unsaveable from its own screen.
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request, AutomationRule $rule): array
    {
        $dated = $rule->trigger_type === AutomationTriggerType::DateOffset;
        $knownFields = $this->knownFields($rule, $dated && $request->input('anchor') === AutomationAnchor::InstallmentDue->value);

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'anchor' => ['nullable', Rule::requiredIf($dated), Rule::enum(AutomationAnchor::class)],
            'offset_days' => ['nullable', Rule::requiredIf($dated), 'integer', 'between:0,365'],
            'direction' => ['nullable', Rule::requiredIf($dated), Rule::enum(AutomationOffsetDirection::class), function (string $attribute, mixed $value, \Closure $fail) use ($request) {
                $anchor = AutomationAnchor::tryFrom((string) $request->input('anchor'));

                if ($anchor && ! $anchor->canBefore() && $value === AutomationOffsetDirection::Before->value && (int) $request->input('offset_days') > 0) {
                    $fail(__('settings.anchor_only_after', ['noun' => $anchor->noun()]));
                }
            }],
            'recipient_type' => ['required', Rule::enum(AutomationRecipient::class)],
            'action' => ['sometimes', Rule::enum(AutomationAction::class)],
            'condition' => ['nullable', Rule::enum(AutomationCondition::class)],
            'project_type' => ['nullable', 'string', Rule::exists(ProjectType::class, 'key')],
            'notification_subject' => ['required', 'string', 'max:255', $knownFields],
            'notification_body' => ['required', 'string', 'max:5000', $knownFields],
            'is_active' => ['required', 'boolean'],
        ]);
    }

    private function knownFields(AutomationRule $rule, bool $invoiceAllowed): \Closure
    {
        $known = array_column(self::mergeFields($rule), 'path');
        $name = function (string $path): string {
            return Lang::has("settings.merge_fields.{$path}") ? __("settings.merge_fields.{$path}") : $path;
        };
        $list = fn (array $paths) => rtrim(implode(', ', array_map($name, array_values(array_unique($paths)))), '.');

        return function (string $attribute, mixed $value, \Closure $fail) use ($known, $invoiceAllowed, $list) {
            if ($unknown = MergeFieldVocabulary::unknownPathsIn((string) $value, $known)) {
                return $fail(__('settings.unknown_merge_fields', ['fields' => $list($unknown)]));
            }

            $unavailable = array_filter(
                MergeFieldVocabulary::pathsIn((string) $value),
                fn (string $path) => ! $invoiceAllowed && str_starts_with($path, 'invoice.'),
            );

            if ($unavailable) {
                $fail(__('settings.unavailable_merge_fields', ['fields' => $list($unavailable)]));
            }
        };
    }

    /**
     * @param  array{project?: ?string, anchor?: ?string, project_type?: ?string}  $input
     * @return array<string, mixed>
     */
    private function previewData(AutomationRule $rule, array $input, DocumentMergeData $merge): array
    {
        $invoiceAllowed = ($input['anchor'] ?? null) === AutomationAnchor::InstallmentDue->value;
        $data = MergeFieldVocabulary::sample();
        // Header and footer render the real studio; the body must agree.
        $data['studio'] = array_replace($data['studio'], $merge->forStudio()['studio']);

        if ($type = ProjectType::query()->where('key', $input['project_type'] ?? null)->value('name')) {
            $data['project']['name'] = str_replace($data['project']['type'], $type, $data['project']['name']);
            $data['project']['type'] = $type;
        }

        $project = ClientCase::query()->where('public_id', $input['project'] ?? null)
            ->when($input['project_type'] ?? null, fn ($query, string $type) => $query->where('type', $type))
            ->first();

        if ($project) {
            // forCase() blanks the invoice block; an instalment anchor gets
            // the project's next open invoice, as FireAutomationRule does.
            $invoice = $invoiceAllowed
                ? $project->paymentPlan?->installments()
                    ->whereIn('status', [PaymentInstallmentStatus::Scheduled, PaymentInstallmentStatus::Invoiced])
                    ->whereNotNull('invoice_id')->orderBy('due_on')->first()?->invoice
                : null;
            $data = $invoice ? app(InvoiceMergeData::class)->forInvoice($invoice) : $merge->forCase($project);
            $invoiceAllowed = $invoice !== null;
        }

        // Unset, not blanked: keepUnknown then leaves the field standing so
        // the editor can mark what this trigger cannot fill.
        if (! $invoiceAllowed) {
            unset($data['invoice']);
        }

        if ($rule->event_class === LeadCaptured::class) {
            $data = [...$data, ...($project
                ? app(InquiryMergeData::class)->forCase($project)
                : Arr::undot(MergeFieldVocabulary::INQUIRY))];
        }

        return $data;
    }

    /** The picked project's reachable client contacts, the sample contact without one. */
    private function clientNames(AutomationRule $rule, ?string $project, array $data, ClientAudience $clients): ?string
    {
        if ($project === null) {
            return $data['contact']['name'];
        }

        $case = ClientCase::query()->where('public_id', $project)->first();
        $recipients = $rule->event_class === LeadCaptured::class && $case !== null
            ? $clients->inquirer($case)
            : $clients->forCase($case);

        return $recipients->pluck('name')->join(', ') ?: null;
    }

    /** @param  array{subject?: ?string, body?: ?string}  $input */
    private function reminder(array $input, array $data): AutomationReminder
    {
        return new AutomationReminder(
            MergeFieldResolver::resolve($input['subject'] ?? '', $data, keepUnknown: true),
            MergeFieldResolver::resolve($input['body'] ?? '', $data, keepUnknown: true),
        );
    }

    /** @return list<array{value: string, label: string}> */
    private function previewProjects(?string $type, bool $withOpenInvoice, ?string $search = null, ?string $picked = null): array
    {
        $matching = fn () => ClientCase::query()
            ->when($type, fn ($query, string $type) => $query->where('type', $type))
            ->when($withOpenInvoice, fn ($query) => $query->whereHas('paymentPlan.installments', fn ($installments) => $installments
                ->whereIn('status', [PaymentInstallmentStatus::Scheduled, PaymentInstallmentStatus::Invoiced])
                ->whereNotNull('invoice_id')));

        $cases = $matching()
            ->when($search, fn ($query, string $term) => $query->where('name', 'ilike', "%{$term}%"))
            ->latest()->limit(10)->get();

        // The picked project outlives the search and the latest ten, or the
        // next refresh would drop the project the person is looking at.
        if ($picked && ! $cases->contains('public_id', $picked) && $case = $matching()->where('public_id', $picked)->first()) {
            $cases->prepend($case);
        }

        return [
            ['value' => '', 'label' => __('settings.preview_sample')],
            ...$cases->map(fn (ClientCase $case) => ['value' => $case->public_id, 'label' => $case->name])->all(),
        ];
    }

    /**
     * Everything FireAutomationRule can resolve; no credit note ever reaches
     * a rule. `needsPayment` marks the fields only a payment instalment's
     * anchor carries.
     *
     * @return list<array{path: string, sample: string, group: string, label: string, needsPayment: bool}>
     */
    private static function mergeFields(AutomationRule $rule): array
    {
        $studio = app(DocumentMergeData::class)->forStudio()['studio'];
        $inquiry = $rule->event_class === LeadCaptured::class ? MergeFieldVocabulary::INQUIRY : [];

        return collect([...MergeFieldVocabulary::samples(), ...$inquiry])
            ->reject(fn (string $sample, string $path) => str_starts_with($path, 'creditNote.') || $path === 'studio.logoPath')
            ->map(fn (string $sample, string $path) => [
                'path' => $path,
                'sample' => str_starts_with($path, 'studio.') ? (string) ($studio[substr($path, 7)] ?? $sample) : $sample,
                'group' => __('settings.merge_groups.'.strtok($path, '.')),
                'label' => Lang::has("settings.merge_fields.{$path}") ? __("settings.merge_fields.{$path}") : $path,
                'needsPayment' => str_starts_with($path, 'invoice.'),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  list<AutomationAnchor|AutomationRecipient|AutomationCondition|AutomationAction>  $cases
     * @return list<array{value: string, label: string}>
     */
    private function options(array $cases): array
    {
        return array_map(fn ($case) => ['value' => $case->value, 'label' => $case->label()], $cases);
    }
}

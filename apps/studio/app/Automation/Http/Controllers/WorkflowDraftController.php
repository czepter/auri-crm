<?php

namespace App\Automation\Http\Controllers;

use App\Automation\Actions\Workflow\MessageAction;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Automation\Notifications\AutomationReminder;
use App\Automation\Support\WorkflowConditions;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\Capability;
use App\Http\Controllers\Controller;
use App\Integration\Http\Controllers\StudioIntegrationController;
use App\Models\User;
use App\Notifications\NotificationService;
use App\Notifications\Support\NotificationPreferences;
use App\Support\DraftImprover;
use App\Support\LiveUpdate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/** AURIC-143: the Entwürfe tab of the Posteingang, where workflow mails are checked, changed, sent or discarded. */
class WorkflowDraftController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizeInbox();

        $user = auth('staff')->user();

        // AURIC-185: a payment reminder draft (AutomationRun) is a draft to the studio as much as a workflow's.
        $drafts = self::open($user)->with(['run.definition', 'case'])->limit(200)->get()
            ->map(fn (WorkflowDraft $draft) => $this->row($draft))
            ->concat(AutomationRun::awaitingFor($user)->take(100)->map(fn (AutomationRun $run) => $this->reminderRow($run)))
            ->sortBy('createdAt');

        return Inertia::render('Automation/Drafts', [
            'drafts' => LiveUpdate::live($drafts->values()->all()),
            'openId' => (string) $request->query('entwurf', '') ?: null,
            'workflowsOn' => LiveUpdate::live(self::anyOn()),
            'nextStep' => LiveUpdate::live($this->nextStep()),
            'aiActive' => StudioIntegrationController::aiStatus()->active,
        ]);
    }

    public function send(Request $request, WorkflowDraft $workflowDraft, NotificationService $notifications, NotificationPreferences $preferences, WorkflowConditions $conditions): RedirectResponse
    {
        $this->authorizeOpenDraft($workflowDraft);

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:20000'],
            'reviewed' => ['boolean'],
        ]);

        $reviewed = (bool) ($validated['reviewed'] ?? false);

        if ($workflowDraft->stale_at !== null && ! $reviewed) {
            throw ValidationException::withMessages(['body' => __('automation.draft_stale')]);
        }

        $recipients = $workflowDraft->contacts()->reject(fn (Contact $contact) => $preferences->unsubscribed($contact))->values();

        if ($recipients->isEmpty()) {
            throw ValidationException::withMessages(['body' => WorkflowReason::NoRecipient->label()]);
        }

        // AURIC-149: an opt-in withdrawn after the draft was written still holds it back.
        $node = collect($workflowDraft->run->version->graph['nodes'])->firstWhere('id', $workflowDraft->node_id);

        if (($node['params']['sales'] ?? false) && ! $conditions->salesAllowed($workflowDraft->case)) {
            throw ValidationException::withMessages(['body' => WorkflowReason::NoConsent->label()]);
        }

        $user = auth('staff')->user();

        // Claimed before sending: a second click or a concurrent stale transition finds nothing left to send.
        $claimed = WorkflowDraft::query()
            ->whereKey($workflowDraft->getKey())
            ->where('status', 'open')
            ->when(! $reviewed, fn (Builder $query) => $query->whereNull('stale_at'))
            ->update([
                'status' => 'sent',
                'subject' => $validated['subject'],
                'body' => $validated['body'],
                'sent_unchanged' => $validated['subject'] === $workflowDraft->subject && $validated['body'] === $workflowDraft->body,
                'decided_by' => $user->id,
                'decided_at' => now(),
            ]);

        if ($claimed === 0) {
            $workflowDraft->refresh();

            if ($workflowDraft->status === 'open' && $workflowDraft->stale_at !== null && ! $reviewed) {
                throw ValidationException::withMessages(['body' => __('automation.draft_stale')]);
            }

            self::gone();
        }

        try {
            foreach ($recipients as $contact) {
                $notifications->send($contact, new AutomationReminder($validated['subject'], $validated['body']));
            }
        } catch (Throwable $e) {
            $workflowDraft->forceFill(['status' => 'open', 'sent_unchanged' => null, 'decided_by' => null, 'decided_at' => null])->save();

            throw ValidationException::withMessages(['body' => __('automation.draft_send_failed', ['error' => $e->getMessage()])]);
        }

        $workflowDraft->run->log($workflowDraft->node_id, WorkflowStepResult::Sent, channel: $workflowDraft->channel, text: __('automation.draft_approved_by', ['name' => $user->name]));
        LiveUpdate::publish();

        return redirect('/posteingang/entwuerfe')->with('status', __('automation.draft_sent'));
    }

    public function discard(WorkflowDraft $workflowDraft): RedirectResponse
    {
        $this->authorizeOpenDraft($workflowDraft);

        $user = auth('staff')->user();

        $claimed = WorkflowDraft::query()
            ->whereKey($workflowDraft->getKey())
            ->where('status', 'open')
            ->update(['status' => 'discarded', 'decided_by' => $user->id, 'decided_at' => now()]);

        if ($claimed === 0) {
            self::gone();
        }

        $workflowDraft->run->log(
            $workflowDraft->node_id,
            WorkflowStepResult::Skipped,
            WorkflowReason::Discarded,
            $workflowDraft->channel,
            text: __('automation.draft_discarded_by', ['name' => $user->name]),
        );
        LiveUpdate::publish();

        return redirect('/posteingang/entwuerfe')->with('status', __('automation.draft_discarded'));
    }

    /** "Text neu aus Vorlage": the step's own template, filled from the case as it stands now. */
    public function renew(WorkflowDraft $workflowDraft, MessageAction $message): RedirectResponse
    {
        return $this->rewrite($workflowDraft, $message, null);
    }

    /** AURIC-174: as renew, with the template improved first, so the provider never sees the case. */
    public function improve(WorkflowDraft $workflowDraft, MessageAction $message, DraftImprover $improve): RedirectResponse
    {
        return $this->rewrite($workflowDraft, $message, $improve);
    }

    private function rewrite(WorkflowDraft $workflowDraft, MessageAction $message, ?DraftImprover $improve): RedirectResponse
    {
        $this->authorizeOpenDraft($workflowDraft);

        $node = collect($workflowDraft->run->version->graph['nodes'])->firstWhere('id', $workflowDraft->node_id);
        abort_if($node === null, 404);

        $params = $node['params'];
        $improvement = $improve === null ? null : $improve(config('tenancy.tenant_id'), $params['body']);
        $params['body'] = $improvement?->text ?? $params['body'];

        $mail = $message->write($params, $workflowDraft->case);

        $workflowDraft->fill([
            'subject' => $mail['subject'],
            'body' => $mail['body'],
            'contact_ids' => $mail['recipients']->pluck('id')->all(),
            'missing' => $mail['missing'],
            'stale_at' => null,
            'stale_reason' => null,
            'ai_used' => $improvement?->aiUsed ?? false,
            'ai_notice' => $improvement?->notice,
        ]);

        // Only while still open: the template and the improvement take time, and another tab may decide meanwhile.
        $rewritten = WorkflowDraft::query()->whereKey($workflowDraft->getKey())->where('status', 'open')->update($workflowDraft->getDirty());

        if ($rewritten === 0) {
            self::gone();
        }

        LiveUpdate::publish();

        return redirect('/posteingang/entwuerfe?entwurf='.$workflowDraft->public_id);
    }

    /** @return Builder<WorkflowDraft> the open drafts on cases this person may see */
    public static function open(User $user): Builder
    {
        return WorkflowDraft::query()
            ->where('status', 'open')
            ->whereIn('case_id', ClientCase::query()->visibleTo($user)->select('cases.id'));
    }

    /** The badge on the Posteingang and its Entwürfe tab: both kinds of draft. */
    public static function count(User $user): int
    {
        return self::open($user)->count() + AutomationRun::awaitingFor($user)->count();
    }

    public static function anyOn(): bool
    {
        return WorkflowDefinition::query()->where('mode', '!=', WorkflowMode::Off)->exists();
    }

    private function row(WorkflowDraft $draft): array
    {
        $contacts = $draft->contacts();
        $case = $draft->case;

        return [
            'id' => $draft->public_id,
            'source' => 'workflow',
            'workflow' => $draft->run->definition->name,
            'channel' => $draft->channel,
            'subject' => $draft->subject,
            'body' => $draft->body,
            'to' => $contacts->pluck('name')->join(', '),
            'addresses' => $contacts->map(fn (Contact $contact) => "{$contact->name} <{$contact->email}>")->join(', '),
            'caseName' => $case->name,
            'caseHref' => $case->isBooked() ? "/auftraege/{$case->public_id}" : "/anfragen/{$case->public_id}",
            'createdAt' => $draft->created_at->toIso8601String(),
            'stale' => $draft->stale_reason?->label() ?? ($draft->stale_at === null ? null : WorkflowReason::Rescheduled->label()),
            'missing' => $draft->missing,
            'aiUsed' => $draft->ai_used,
            'aiNotice' => $draft->ai_notice,
        ];
    }

    private function reminderRow(AutomationRun $run): array
    {
        $contacts = $run->contacts();
        $case = $run->anchorable === null ? null : AutomationRun::projectOf($run->anchorable);

        return [
            'id' => $run->public_id,
            'source' => 'reminder',
            'workflow' => $run->label(),
            'channel' => 'mail',
            'subject' => $run->subject,
            'body' => $run->body ?? '',
            'to' => $contacts->pluck('name')->join(', '),
            'addresses' => $contacts->map(fn (Contact $contact) => "{$contact->name} <{$contact->email}>")->join(', '),
            'caseName' => $case?->name,
            'caseHref' => $case === null ? null : ($case->isBooked() ? "/auftraege/{$case->public_id}" : "/anfragen/{$case->public_id}"),
            'createdAt' => $run->fired_at->toIso8601String(),
            'stale' => null,
            'missing' => [],
        ];
    }

    /** @return array{workflow: string, caseName: string, at: string}|null */
    private function nextStep(): ?array
    {
        $run = WorkflowRun::query()
            ->where('status', WorkflowRunStatus::Waiting)
            ->whereNotNull('wake_at')
            ->whereIn('case_id', ClientCase::query()->visibleTo(auth('staff')->user())->select('cases.id'))
            ->with(['definition', 'case'])
            ->orderBy('wake_at')
            ->first();

        return $run === null ? null : [
            'workflow' => $run->definition->name,
            'caseName' => $run->case->name,
            'at' => $run->wake_at->toIso8601String(),
        ];
    }

    private function authorizeOpenDraft(WorkflowDraft $draft): void
    {
        $this->authorizeInbox();
        $this->authorize('manageMessages', $draft->case);

        if ($draft->status !== 'open') {
            self::gone();
        }
    }

    /**
     * AURIC-385: a draft sent, discarded or deleted from another tab. Back to
     * the list, which then shows the draft as gone, rather than an error page.
     */
    public static function gone(): never
    {
        throw ValidationException::withMessages(['draft' => __('automation.draft_gone')]);
    }

    private function authorizeInbox(): void
    {
        abort_unless(auth('staff')->user()?->can(Capability::ManageMessages->value) ?? false, 403);
    }
}

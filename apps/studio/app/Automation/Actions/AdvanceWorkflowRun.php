<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowRunLog;
use App\Automation\Notifications\AutomationReminder;
use App\Automation\Support\RetryableStepFailure;
use App\Automation\Support\WishDateCalendar;
use App\Automation\Support\WorkflowActions;
use App\Automation\Support\WorkflowAnchors;
use App\Automation\Support\WorkflowClock;
use App\Automation\Support\WorkflowConditions;
use App\Automation\Support\WorkflowStep;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Voucher;
use App\Crm\Support\StudioAudience;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\WorkflowEvent;
use App\Notifications\NotificationService;
use App\Notifications\Support\NotificationPreferences;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Walks a running run node by node until it waits, ends, stops or fails.
 *
 * Every move is a compare-and-swap on (id, current_node_id, status, lease
 * owner): a second worker, a stop from outside, or a stale lease all lose
 * it and touch nothing. An action marks effect_node_id before its side
 * effect and clears it in the transaction that writes its log row; a run
 * found with the mark still set crashed mid-step, and since nobody can tell
 * whether the mail left, it fails instead of sending again.
 */
class AdvanceWorkflowRun
{
    public const LEASE_SECONDS = 300;

    /** Claims of an expired lease (a crash, or a RetryableStepFailure) before the run fails. */
    public const MAX_FAILURES = 3;

    /** Action kinds that only touch the studio's own side. */
    private const INTERNAL = ['task', 'notify_team', 'note'];

    private bool $dry = false;

    /** @var (Closure(string): void)|null */
    private ?Closure $trace = null;

    public function __construct(
        private readonly WorkflowActions $actions,
        private readonly WorkflowConditions $conditions,
        private readonly NotificationPreferences $preferences,
        private readonly NotificationService $notifications,
        private readonly StudioAudience $audience,
        private readonly WorkflowClock $clock,
        private readonly WorkflowAnchors $anchors,
        private readonly WishDateCalendar $calendar,
        private readonly CountWorkflowFailure $failures,
    ) {}

    /**
     * A copy for SimulateWorkflow: it logs what an action would do instead
     * of running its handler, notifies nobody, and reports every node it
     * enters to $trace.
     *
     * @param  Closure(string): void  $trace
     */
    public function dryRun(Closure $trace): self
    {
        $dry = clone $this;
        $dry->dry = true;
        $dry->trace = $trace;

        return $dry;
    }

    public function __invoke(WorkflowRun $run): WorkflowRun
    {
        $owner = (string) Str::uuid();

        if (! $this->claim($run, $owner)) {
            return $run->refresh();
        }

        $run->refresh();

        try {
            match (true) {
                $run->effect_node_id !== null => $this->fail($run, $owner, $run->effect_node_id, WorkflowReason::Interrupted),
                $run->failures >= self::MAX_FAILURES => $this->fail($run, $owner, $run->current_node_id, WorkflowReason::TooManyFailures),
                default => $this->walk($run, $owner),
            };
        } catch (RetryableStepFailure) {
            // The lease runs out instead of being released: the next claim counts it as a failure.
            $this->guarded($run, $owner)->update(['effect_node_id' => null]);

            return $run->refresh();
        }

        $this->guarded($run, $owner)->update(['lease_owner' => null, 'leased_until' => null]);

        return $run->refresh();
    }

    private function claim(WorkflowRun $run, string $owner): bool
    {
        return WorkflowRun::query()
            ->whereKey($run->getKey())
            ->where('status', WorkflowRunStatus::Running)
            ->where(fn ($query) => $query->whereNull('leased_until')->orWhere('leased_until', '<', now()))
            ->update([
                'lease_owner' => $owner,
                'leased_until' => now()->addSeconds(self::LEASE_SECONDS),
                'failures' => DB::raw('failures + CASE WHEN leased_until IS NULL THEN 0 ELSE 1 END'),
            ]) === 1;
    }

    private function guarded(WorkflowRun $run, string $owner, ?string $nodeId = null)
    {
        return WorkflowRun::query()
            ->whereKey($run->getKey())
            ->where('status', WorkflowRunStatus::Running)
            ->where('lease_owner', $owner)
            ->when($nodeId !== null, fn ($query) => $query->where('current_node_id', $nodeId));
    }

    private function walk(WorkflowRun $run, string $owner): void
    {
        $nodes = collect($run->version->graph['nodes'])->keyBy('id');
        $case = $run->case;

        while (true) {
            $node = $nodes->get($run->current_node_id);

            if ($node === null) {
                $this->fail($run, $owner, $run->current_node_id, WorkflowReason::NodeMissing);

                return;
            }

            $this->trace?->__invoke($node['id']);

            if (! $this->dry && $run->definition->mode === WorkflowMode::Off) {
                $this->finish($run, $owner, $node['id'], WorkflowRunStatus::Stopped, WorkflowReason::ModeOff);

                return;
            }

            if (! $this->dry && $run->definition->stopped_at !== null) {
                $this->finish($run, $owner, $node['id'], WorkflowRunStatus::Stopped, WorkflowReason::ErrorStop);

                return;
            }

            if ($case->isClosed()) {
                $this->finish($run, $owner, $node['id'], WorkflowRunStatus::Stopped, WorkflowReason::CaseClosed);

                return;
            }

            if ($case->isBooked() && $run->isLeadPhase()) {
                $this->finish($run, $owner, $node['id'], WorkflowRunStatus::Stopped, WorkflowReason::CaseBooked);

                return;
            }

            $next = match ($node['type']) {
                'trigger' => $node['next'],
                'action' => $this->action($run, $owner, $node, $case),
                'branch' => $this->branch($run, $owner, $node, $case),
                'calendar' => $this->calendarCheck($run, $owner, $node, $case),
                'wait' => $this->onlySwitchedOffAhead($node, $nodes)
                    ? $this->finish($run, $owner, $node['id'], WorkflowRunStatus::Done, WorkflowReason::StepOff, WorkflowStepResult::Skipped)
                    : $this->wait($run, $owner, $node, $case),
                'end' => $this->finish($run, $owner, $node['id'], WorkflowRunStatus::Done),
            };

            if ($next === null || ! $this->move($run, $owner, $node['id'], $next)) {
                return;
            }

            $run->current_node_id = $next;
        }
    }

    /**
     * True when the steps behind a wait are all switched off, so waiting
     * would only delay the end. Branches, calendar checks and further waits
     * are passed through; a wait with no step behind it still waits.
     *
     * @param  array<string, mixed>  $wait
     * @param  Collection<string, array<string, mixed>>  $nodes
     */
    private function onlySwitchedOffAhead(array $wait, $nodes): bool
    {
        $queue = $this->edgesOf($wait);
        $seen = [];
        $actions = 0;

        while ($queue !== []) {
            $id = array_shift($queue);
            $node = $nodes->get($id);

            if ($node === null || isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;

            if ($node['type'] === 'action') {
                if (($node['params']['off'] ?? false) !== true) {
                    return false;
                }

                $actions++;
            }

            array_push($queue, ...$this->edgesOf($node));
        }

        return $actions > 0;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return list<string>
     */
    private function edgesOf(array $node): array
    {
        return array_values(array_filter(
            array_map(fn (string $edge) => $node[$edge] ?? null, ['next', 'then', 'else', 'on_event', 'on_timeout', 'free', 'booked', 'short_notice']),
        ));
    }

    private function move(WorkflowRun $run, string $owner, string $from, string $to): bool
    {
        return $this->guarded($run, $owner, $from)->update(['current_node_id' => $to]) === 1;
    }

    /**
     * Ends the run where it stands. A stop or failure writes its log row in
     * the same transaction, so the reason is never missing from the history.
     */
    private function finish(WorkflowRun $run, string $owner, string $nodeId, WorkflowRunStatus $status, ?WorkflowReason $reason = null, ?WorkflowStepResult $result = null): null
    {
        $finished = DB::transaction(function () use ($run, $owner, $nodeId, $status, $reason, $result) {
            $finished = $this->guarded($run, $owner)->update([
                'status' => $status,
                'current_node_id' => $nodeId,
                'effect_node_id' => null,
                'lease_owner' => null,
                'leased_until' => null,
            ]) === 1;

            if ($finished && $reason !== null) {
                $run->log($nodeId, $result ?? ($status === WorkflowRunStatus::Failed ? WorkflowStepResult::Failed : WorkflowStepResult::Stopped), $reason);
            }

            return $finished;
        });

        if ($finished && ! $this->dry) {
            match ($status) {
                WorkflowRunStatus::Failed => $this->failures->failed($run),
                WorkflowRunStatus::Done => $this->failures->done($run),
                default => null,
            };
        }

        return null;
    }

    private function fail(WorkflowRun $run, string $owner, string $nodeId, WorkflowReason $reason): null
    {
        $this->finish($run, $owner, $nodeId, WorkflowRunStatus::Failed, $reason);

        if ($this->dry) {
            return null;
        }

        $name = $run->definition->name;
        $notice = new AutomationReminder(
            "Workflow „{$name}“ fehlgeschlagen",
            "„{$name}“ läuft im Fall „{$run->case->name}“ nicht weiter: {$reason->label()}.",
        );

        foreach ($this->audience->forCase($run->case) as $user) {
            $this->notifications->send($user, $notice);
        }

        return null;
    }

    /** @param  array<string, mixed>  $node */
    private function branch(WorkflowRun $run, string $owner, array $node, ClientCase $case): ?string
    {
        $holds = $this->conditions->holds($node['params']['match'], $node['params']['rules'], $case, $run->created_at, $run);

        if ($holds === null) {
            return $this->finish($run, $owner, $node['id'], WorkflowRunStatus::Stopped, WorkflowReason::ConditionUnknown);
        }

        return $holds ? $node['then'] : $node['else'];
    }

    /** @param  array<string, mixed>  $node */
    private function calendarCheck(WorkflowRun $run, string $owner, array $node, ClientCase $case): ?string
    {
        $check = $this->calendar->check($case, ((array) $node['params'])['short_notice_days'] ?? null);

        if ($check === null) {
            return $this->finish($run, $owner, $node['id'], WorkflowRunStatus::Stopped, WorkflowReason::NoWishDate);
        }

        $run->log($node['id'], WorkflowStepResult::Checked, text: $check[1]);

        return $node[$check[0]];
    }

    /**
     * A relative date already past is still written as wake_at: the next
     * tick wakes the run at once, and the steps after it go out or are
     * skipped as late by the studio's grace, as after an outage. A rate still
     * waiting for its invoice parks the run without a wake_at (AURIC-326).
     *
     * @param  array<string, mixed>  $node
     */
    private function wait(WorkflowRun $run, string $owner, array $node, ClientCase $case): null
    {
        $params = $node['params'];
        $now = now();

        $wake = $params['kind'] === 'relative_date' ? $this->anchors->wake($params, $case, $run) : null;

        if ($params['kind'] === 'relative_date' && $wake === null && ! $this->anchors->awaited($params['anchor'], $case)) {
            return $this->finish($run, $owner, $node['id'], WorkflowRunStatus::Stopped, WorkflowReason::AnchorMissing);
        }

        $until = match ($params['kind']) {
            'duration' => ['wake_at' => $this->clock->offset($now, $params['amount'], $params['unit'], $params['time'] ?? null)],
            'relative_date' => ['wake_at' => $wake, 'wait_anchor' => $params['anchor']],
            'event' => [
                // The due time of an earlier wait would read as this wait's timer to the tick.
                'wake_at' => null,
                'wait_event' => ['event' => $params['event'], 'since' => $now->utc()->toIso8601String()],
                'wait_deadline' => isset($params['timeout'])
                    ? $this->clock->offset($now, $params['timeout']['amount'], $params['timeout']['unit'])
                    : null,
            ],
            default => null,
        };

        if ($until === null) {
            return $this->finish($run, $owner, $node['id'], WorkflowRunStatus::Stopped, WorkflowReason::WaitUnsupported);
        }

        $this->guarded($run, $owner, $node['id'])->update($until + [
            'status' => WorkflowRunStatus::Waiting,
            'lease_owner' => null,
            'leased_until' => null,
        ]);

        return null;
    }

    /** @param  array<string, mixed>  $node */
    private function action(WorkflowRun $run, string $owner, array $node, ClientCase $case): ?string
    {
        $params = $node['params'];

        // AURIC-153: WhatsApp without a provider key or the customer's opt-in becomes a task to send by hand. No opt-in is stored yet (AURIC-154), so for now every WhatsApp step does.
        if ($params['kind'] === 'message' && $params['channel'] === 'whatsapp') {
            $params = ['kind' => 'manual_send', 'channel' => 'whatsapp', 'body' => $params['body'], 'stop_on_reply' => $params['stop_on_reply']];
        }

        $effectKey = $run->effectKey($node['id']);
        $channel = $params['kind'] === 'message' ? $params['channel'] : null;

        if (WorkflowRunLog::query()->where('effect_key', $effectKey)->exists()) {
            return $node['next'];
        }

        if (($node['params']['off'] ?? false) === true) {
            $run->log($node['id'], WorkflowStepResult::Skipped, WorkflowReason::StepOff, $channel, $effectKey);

            return $node['next'];
        }

        if ($this->bookingConfirmationHandled($run, $node, $case)) {
            $run->log($node['id'], WorkflowStepResult::Skipped, WorkflowReason::BookingConfirmed, $channel, $effectKey);

            return $node['next'];
        }

        // AURIC-816: two-stage reminders and the payment thank-you mail replace the legacy zahlungen dunning and confirmation nodes in already-published graphs.
        if (in_array($node['id'], ['bestaetigung', 'klaeren', 'ueberfaellig'], true)
            && ($run->definition->source_template_key === 'zahlungen' || $run->definition->key === 'zahlungen')) {
            $run->log($node['id'], WorkflowStepResult::Skipped, WorkflowReason::StepOff, $channel, $effectKey);

            return $node['next'];
        }

        $reply = ($params['stop_on_reply'] ?? false) && ! $this->answersReply($run, $node['id'])
            ? $this->conditions->reply($case, $run->created_at)
            : null;

        if ($reply !== null) {
            $run->log($node['id'], WorkflowStepResult::Stopped, WorkflowReason::forReply($reply), $channel, $effectKey);

            return $node['next'];
        }

        // wake_at is the due time of the steps after a wait, kept until the next wait.
        if ($run->wake_at !== null && $this->clock->late($run->wake_at)) {
            $run->log($node['id'], WorkflowStepResult::Skipped, WorkflowReason::Late, $channel, $effectKey);

            return $node['next'];
        }

        $guard = $this->guardrail($run, $params['kind'], $channel, $case, $params['sales'] ?? false);

        if ($guard === WorkflowReason::Unsubscribed) {
            return $this->finish($run, $owner, $node['id'], WorkflowRunStatus::Stopped, $guard);
        }

        if ($guard !== null) {
            $run->log($node['id'], WorkflowStepResult::Skipped, $guard, $channel, $effectKey);

            return $node['next'];
        }

        $handler = $this->actions->for($params['kind']);

        if ($handler === null) {
            return $this->finish($run, $owner, $node['id'], WorkflowRunStatus::Stopped, WorkflowReason::ActionUnavailable);
        }

        $missing = $handler->missingFacts($params, $case);
        $wantsSend = $run->definition->mode === WorkflowMode::Automatic && $missing === [];
        $locked = $wantsSend && $channel !== null && ! config('automation.workflow_auto_send');
        // A message that failed once may have reached a first recipient already, so its retry is only a draft.
        $retried = $wantsSend && $channel !== null && $run->logs()->where('node_id', $node['id'])->where('result', WorkflowStepResult::Failed)->exists();
        $send = $wantsSend && ! $locked && ! $retried;
        $reason = match (true) {
            $missing !== [] => WorkflowReason::MissingFacts,
            $locked => WorkflowReason::AutoSendLocked,
            $retried => WorkflowReason::Retried,
            default => null,
        };
        $sendable = $send && $channel !== null ? $this->clock->sendable(now()) : null;

        if ($sendable?->isFuture()) {
            $this->guarded($run, $owner, $node['id'])->update([
                'status' => WorkflowRunStatus::Waiting,
                'wake_at' => $sendable,
                'lease_owner' => null,
                'leased_until' => null,
            ]);

            return null;
        }

        if ($this->dry) {
            $run->log($node['id'], $send ? WorkflowStepResult::Sent : WorkflowStepResult::Draft, $reason, $channel, $effectKey);

            return $node['next'];
        }

        if ($this->guarded($run, $owner, $node['id'])->whereNull('effect_node_id')->update(['effect_node_id' => $node['id']]) !== 1) {
            return null;
        }

        $step = new WorkflowStep($run, $case, $node['id'], $effectKey, $send);

        try {
            $result = $handler->run($params, $step);
        } catch (RetryableStepFailure $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return $this->fail($run, $owner, $node['id'], WorkflowReason::StepFailed);
        }

        $text = implode(' · ', array_filter([$reason?->label(), $step->note->text()])) ?: null;

        DB::transaction(function () use ($run, $node, $result, $reason, $channel, $effectKey, $text, $step) {
            $run->log($node['id'], $result, $reason, $channel, $effectKey, $text, $step->note->ai?->aiUsed ?? false);
            WorkflowRun::query()->whereKey($run->getKey())->update(['effect_node_id' => null]);
        });

        return $node['next'];
    }

    /**
     * AURIC-815: prevents a second booking confirmation mail from workflow node `danke`
     * when the one-step booking flow already handled (or explicitly deferred) it.
     *
     * @param  array<string, mixed>  $node
     */
    private function bookingConfirmationHandled(WorkflowRun $run, array $node, ClientCase $case): bool
    {
        if (($node['id'] ?? null) !== 'danke' || ($node['params']['kind'] ?? null) !== 'message') {
            return false;
        }

        $trigger = collect($run->version->graph['nodes'] ?? [])->firstWhere('type', 'trigger');

        if (($trigger['params']['event'] ?? null) !== 'case_booked') {
            return false;
        }

        $event = WorkflowEvent::query()->where('public_id', $run->dedupe_key)->first();

        if (($event?->payload['confirmation_handled'] ?? false) === true) {
            return true;
        }

        return AuditLog::query()
            ->where('case_id', $case->id)
            ->where('event', 'project.booking_confirmation_sent')
            ->exists();
    }

    /** A step on the on_event side of a wait for the reply exists because of that reply, which therefore cannot stop it. */
    private function answersReply(WorkflowRun $run, string $nodeId): bool
    {
        $nodes = $run->version->graph['nodes'];
        $parents = collect($nodes)->filter(fn (array $node) => in_array($nodeId, array_filter([
            $node['next'] ?? null, $node['then'] ?? null, $node['else'] ?? null, $node['on_event'] ?? null, $node['on_timeout'] ?? null,
            $node['free'] ?? null, $node['booked'] ?? null, $node['short_notice'] ?? null,
        ]), true));

        // A join shared with other paths exists without the reply, so every parent has to answer it.
        return $parents->isNotEmpty() && $parents->every(
            fn (array $parent) => ($parent['type'] === 'wait' && ($parent['params']['event'] ?? null) === 'customer_replied' && ($parent['on_event'] ?? null) === $nodeId)
                || $this->answersReply($run, $parent['id']),
        );
    }

    /**
     * What the graph cannot switch off: the definition's mode, the studio's
     * pause switch, and consent before any customer channel. Only a customer
     * channel obeys the pause: a task, a hint to the team and a note run while
     * all workflows are paused. An off workflow stops its runs before any step
     * (walk); only a simulation still reaches the mode here. A skip lets the
     * run go on to its next node; an unsubscribe ends it. A message marked as
     * selling never goes out without opt-in (AURIC-149), whatever the graph's
     * branches say, and a yearly run's mail needs care consent and the
     * quarter's quota.
     */
    private function guardrail(WorkflowRun $run, string $kind, ?string $channel, ClientCase $case, bool $sales): ?WorkflowReason
    {
        $mode = $run->definition->mode;

        if ($mode === WorkflowMode::Off) {
            return WorkflowReason::ModeOff;
        }

        $internal = in_array($kind, self::INTERNAL, true);

        if (StudioSettings::current()->workflows_paused && ! $internal) {
            return WorkflowReason::StudioPaused;
        }

        if ($channel === null) {
            return null;
        }

        // No WhatsApp opt-in is stored yet (AURIC-154), so none can be assumed.
        if ($channel !== 'mail') {
            return WorkflowReason::NoConsent;
        }

        $recipients = $case->mailContacts();

        if ($recipients->isEmpty()) {
            return WorkflowReason::NoRecipient;
        }

        if ($recipients->every(fn (Contact $contact) => $this->preferences->unsubscribed($contact))) {
            return WorkflowReason::Unsubscribed;
        }

        if ($sales && ! $this->conditions->salesAllowed($case)) {
            return WorkflowReason::NoConsent;
        }

        if ($run->occurs_on === null) {
            return null;
        }

        if (! $this->conditions->careMailAllowed($case)) {
            return WorkflowReason::NoConsent;
        }

        return $this->careMailThisQuarter($case) ? WorkflowReason::CareMailQuota : null;
    }

    /**
     * AURIC-150: one care mail per contact and quarter across every yearly
     * workflow. A draft counts as written, since nobody can tell yet whether
     * the studio sends it.
     */
    private function careMailThisQuarter(ClientCase $case): bool
    {
        $contacts = $case->clientContacts()->select('contacts.id');

        return WorkflowRunLog::query()
            ->where('channel', 'mail')
            ->whereIn('result', [WorkflowStepResult::Sent, WorkflowStepResult::Draft])
            ->where('occurred_at', '>=', now(StudioSettings::current()->localTimezone())->startOfQuarter())
            ->whereHas('run', fn ($query) => $query->whereNotNull('occurs_on')
                ->whereHas('case.contacts', fn ($query) => $query->whereIn('contacts.id', $contacts)
                    ->where('case_contacts.role', '!=', Voucher::RECIPIENT_ROLE)))
            ->exists();
    }
}

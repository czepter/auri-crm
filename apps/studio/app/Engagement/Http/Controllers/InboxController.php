<?php

namespace App\Engagement\Http\Controllers;

use App\Automation\Http\Controllers\WorkflowDraftController;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Engagement\Actions\AttachThreadToCase;
use App\Engagement\Actions\PostMessage;
use App\Engagement\Enums\InboundMessageState;
use App\Engagement\Models\InboundMessage;
use App\Engagement\Models\Thread;
use App\Engagement\Support\InboundAddress;
use App\Enums\Capability;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Models\User;
use App\Settings\Actions\RotateInboundSecret;
use App\Support\LiveUpdate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * E-12's one screen: everything that arrived and did not thread itself, plus
 * the two addresses the studio hands out.
 *
 * The triage tray is the point. A mail that reached us and matched nothing is
 * the case this whole design exists to make visible — the alternative is an
 * ingest that silently drops what it cannot place, and "the client says they
 * replied and we never saw it" with nowhere to look.
 *
 * The catch-all address is shown; the secret behind it never is. Rotation
 * lives here as a control, but the authority check is in
 * RotateInboundSecret itself — a gate on a screen is not a gate on an
 * operation.
 */
class InboxController extends Controller
{
    /** The three groups, in the order the day is worked. */
    private const STATES = ['unbeantwortet', 'wartet', 'erledigt'];

    public function index(Request $request): Response
    {
        $this->authorizeInbox();

        $secret = StudioSettings::current()->inbound_secret;
        $user = auth('staff')->user();
        $visible = fn ($query) => $query->whereNull('case_id')
            ->orWhereIn('case_id', ClientCase::query()->visibleTo($user)->select('cases.id'));

        $threads = Thread::query()
            ->visible()
            ->where($visible)
            ->with(['case.primaryShoot', 'latestMessage', 'participants.contact', 'participants.user', 'participants.gaps'])
            ->withExists(['messages as from_mail' => fn ($query) => $query->whereNotNull('contact_id')])
            ->latest()
            ->limit(200)
            ->get();

        $open = $this->open($request, $threads);

        return Inertia::render('Posteingang', [
            // C-14 (#250): conversations, grouped by working state. An inbox
            // sorted by clock time hides exactly what it is opened for.
            'groups' => LiveUpdate::live(collect(self::STATES)->map(fn (string $state) => [
                'key' => $state,
                'rows' => $threads
                    ->filter(fn (Thread $thread) => $thread->workState() === $state)
                    ->map(fn (Thread $thread) => $this->row($thread))
                    ->values()
                    ->all(),
            ])->all()),
            'open' => LiveUpdate::live($open === null ? null : $this->conversation($open)),
            'staffOptions' => LiveUpdate::live(User::query()->orderBy('name')->get()
                ->map(fn (User $user) => ['value' => $user->public_id, 'label' => $user->name])
                ->all()),
            'configured' => InboundAddress::configured(),
            // The studio's own name in the address, not a generic handle:
            // this is the one inbound address a studio prints on a website
            // or reads out over the phone.
            'catchAll' => LiveUpdate::live($secret === null
                ? null
                : InboundAddress::catchAll(StudioSettings::current()->display_name ?? '', $secret)),
            'canRotate' => $user?->can(Capability::ManageSettings->value) ?? false,
            'pending' => LiveUpdate::live(InboundMessage::query()
                ->whereIn('state', [InboundMessageState::Triage, InboundMessageState::Quarantined])
                ->where(fn ($query) => $query->whereNull('thread_id')->orWhereHas('thread', $visible))
                ->with('thread.case')
                ->latest()
                ->limit(100)
                ->get()
                ->map(fn (InboundMessage $row) => [
                    'id' => $row->public_id,
                    'from' => $row->from_address,
                    'to' => $row->to_address,
                    'subject' => $row->subject,
                    'body' => $row->body,
                    'state' => $row->state->value,
                    'stateLabel' => $row->state->label(),
                    'reason' => $row->reason,
                    'receivedAt' => $row->created_at->toIso8601String(),
                    'projectName' => $row->thread?->case?->name,
                ])
                ->all()),
            // P-04 (#223): conversations a client started without naming a
            // booking. They belong in the same tray as an unplaced mail — a
            // thing that arrived and has not been filed — and for the same
            // reason: the alternative is a conversation nobody at the studio
            // ever finds because no project screen lists it.
            'unfiled' => LiveUpdate::live(Thread::query()
                ->visible()
                ->whereNull('case_id')
                ->with('latestMessage')
                ->latest()
                ->limit(100)
                ->get()
                ->map(fn (Thread $thread) => [
                    'id' => $thread->public_id,
                    'subject' => $thread->subject,
                    'snippet' => $thread->latestMessage?->body,
                    'startedAt' => $thread->created_at->toIso8601String(),
                ])
                ->all()),
            'workflowDrafts' => LiveUpdate::live(WorkflowDraftController::count($user)),
            'projects' => LiveUpdate::live(ClientCase::query()
                ->visibleTo($user)
                ->latest()
                ->limit(200)
                ->get()
                ->map(fn (ClientCase $project) => ['id' => $project->public_id, 'label' => $project->name])
                ->all()),
            // Only threads a staff member could plausibly attach to: the ones
            // with a client on them. A thread with no contact participant has
            // nobody the mail could have come from.
            'threads' => LiveUpdate::live(Thread::query()
                ->visible()
                ->where($visible)
                ->whereHas('participants', fn ($query) => $query->active()->whereNotNull('contact_id'))
                ->with('case')
                ->latest()
                ->limit(100)
                ->get()
                ->map(fn (Thread $thread) => [
                    'id' => $thread->public_id,
                    'label' => ($thread->case?->name ?? '—').' · '.$thread->subject,
                ])
                ->all()),
        ]);
    }

    /** The conversation the screen is showing: what was asked for, else the first unanswered one. */
    private function open(Request $request, $threads): ?Thread
    {
        $asked = (string) $request->query('unterhaltung', '');

        return $threads->firstWhere('public_id', $asked)
            ?? $threads->first(fn (Thread $thread) => $thread->workState() === 'unbeantwortet')
            ?? $threads->first();
    }

    /**
     * One line in the queue. The project name stands under the sender rather
     * than the mail address: threads hang off a project, and which booking a
     * message is about is the thing a studio triages on.
     */
    private function row(Thread $thread): array
    {
        $latest = $thread->latestMessage;

        return [
            'id' => $thread->public_id,
            'who' => $thread->participants
                ->filter(fn ($participant) => $participant->contact_id !== null && $participant->isActive())
                ->map(fn ($participant) => $participant->contact?->name)
                ->filter()
                ->join(', ') ?: ($thread->case?->name ?? ''),
            'project' => $thread->case?->name,
            'subject' => $thread->subject,
            'snippet' => $latest?->body,
            // Waiting time, in days. The screen decides when it is long
            // enough to colour — this only states it.
            'waitingDays' => $latest === null ? null : (int) $latest->created_at->diffInDays(now()),
            'origin' => $thread->from_mail ? 'mail' : 'portal',
        ];
    }

    /** The thread itself, its people and what the trace shows beside it. */
    private function conversation(Thread $thread): array
    {
        $thread->load(['messages.contact', 'messages.author']);

        return [
            'id' => $thread->public_id,
            'subject' => $thread->subject,
            'state' => $thread->workState(),
            'task' => $this->task($thread),
            'projectId' => $thread->case?->public_id,
            'projectName' => $thread->case?->name,
            'shootDate' => $thread->case?->primaryShoot?->date?->format('Y-m-d'),
            'origin' => $thread->from_mail ? 'mail' : 'portal',
            'people' => $thread->participants
                ->filter(fn ($participant) => $participant->user_id !== null || $participant->isActive())
                ->map(fn ($participant) => $participant->contact?->name ?? $participant->user?->name)
                ->filter()
                ->values()
                ->all(),
            'messages' => $thread->messages
                ->reject(fn ($message) => $message->delivery_state === 'sending')
                ->values()
                ->map(fn ($message) => [
                    'id' => $message->public_id,
                    'who' => $message->contact?->name ?? $message->author?->name ?? '',
                    'own' => $message->contact_id === null,
                    'body' => $message->body,
                    'at' => $message->created_at->toIso8601String(),
                ])->all(),
        ];
    }

    /** The earliest open task made from this conversation. */
    private function task(Thread $thread): ?array
    {
        $task = $thread->tasks()->open()->byDueDate()->first();

        return $task === null ? null : ['dueOn' => $task->due_on?->format('Y-m-d')];
    }

    /**
     * A conversation nobody has to answer any more. Not derivable — one that
     * needs no reply looks exactly like one waiting for it — so it is a
     * decision, and a new message from the client undoes it.
     */
    public function close(Request $request, Thread $thread): RedirectResponse
    {
        $this->authorizeThread($thread);
        abort_if($thread->isUnsentOnly(), 404);

        // The undo toast reopens explicitly: a toggle would close a message the client sent in between.
        $reopen = $request->boolean('reopen') || $thread->workState() === 'erledigt';

        $thread->forceFill([
            'closed_message_id' => $reopen ? null : $thread->latestMessage?->id,
        ])->save();

        return back();
    }

    /** The studio's own reply, from the screen the conversation is read on. */
    public function reply(Request $request, Thread $thread, PostMessage $post): RedirectResponse
    {
        $this->authorizeThread($thread);
        abort_if($thread->isUnsentOnly(), 404);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:20000'],
        ]);

        if (! $thread->participants()->active()->whereNotNull('contact_id')->exists()) {
            throw ValidationException::withMessages(['body' => 'Keine aktiven Empfänger.']);
        }

        $post($thread, auth('staff')->user(), $validated['body']);

        return back();
    }

    /**
     * The deliberate attach the ingest refused to make on its own. A human
     * decides which conversation this belongs on, which is the whole reason
     * the automatic path insists on all three of its conditions.
     */
    public function attach(Request $request, InboundMessage $inboundMessage, PostMessage $post): RedirectResponse
    {
        $this->authorizeInbox();
        if ($inboundMessage->thread !== null) {
            $this->authorizeThread($inboundMessage->thread);
        }

        $validated = $request->validate(['thread' => ['required', 'string']]);

        $thread = Thread::query()->where('public_id', $validated['thread'])->firstOrFail();
        $this->authorizeThread($thread);
        abort_if($thread->isUnsentOnly(), 404);

        $activeContacts = $thread->participants()
            ->active()
            ->whereNotNull('contact_id')
            ->with('contact')
            ->get()
            ->pluck('contact')
            ->filter();

        // A known sender or address belonging to an inactive/other contact must not be re-attributed to an active one.
        $fromAddress = mb_strtolower(trim((string) $inboundMessage->from_address));
        $matchedActive = $inboundMessage->contact_id !== null
            ? $activeContacts->firstWhere('id', $inboundMessage->contact_id)
            : $activeContacts->first(fn ($contact) => mb_strtolower(trim((string) $contact->email)) === $fromAddress);

        $belongsToOtherContact = $inboundMessage->contact_id !== null
            || ($fromAddress !== '' && (
                $thread->participants()
                    ->whereNotNull('contact_id')
                    ->whereHas('contact', fn ($q) => $q->whereRaw('lower(trim(email)) = ?', [$fromAddress]))
                    ->exists()
                || Contact::query()
                    ->whereRaw('lower(trim(email)) = ?', [$fromAddress])
                    ->whereNotIn('id', $activeContacts->pluck('id'))
                    ->exists()
            ));

        $contact = $matchedActive ?? ($belongsToOtherContact ? null : $activeContacts->first());

        abort_if($contact === null, 422);

        $message = $post($thread, $contact, $inboundMessage->body);

        $inboundMessage->update([
            'state' => InboundMessageState::Threaded,
            'reason' => null,
            'thread_id' => $thread->id,
            'contact_id' => $contact->id,
            'message_id_ref' => $message->id,
        ]);

        return back();
    }

    /**
     * P-04 (#223): the same movement one row up, for a thread rather than a
     * mail. AttachThreadToCase refuses to re-point one that already names
     * a booking — see its own doc comment.
     */
    public function file(Request $request, Thread $thread, AttachThreadToCase $attach): RedirectResponse
    {
        $this->authorizeThread($thread);
        abort_if($thread->isUnsentOnly(), 404);

        $validated = $request->validate(['project' => ['required', 'string']]);

        $project = ClientCase::query()->where('public_id', $validated['project'])->firstOrFail();
        $this->authorize('manageMessages', $project);

        $attach($thread, $project);

        return back();
    }

    public function rotate(RotateInboundSecret $rotate): RedirectResponse
    {
        // No capability check here on purpose — the action holds it, so a
        // second caller cannot arrive ungated. See its own doc comment.
        $rotate(auth('staff')->user());

        return back();
    }

    /** Wie ThreadController: ein Thread mit Projekt gehört dessen Crew. */
    private function authorizeThread(Thread $thread): void
    {
        $this->authorizeInbox();

        if ($thread->case !== null) {
            $this->authorize('manageMessages', $thread->case);
        }
    }

    private function authorizeInbox(): void
    {
        abort_unless(
            auth('staff')->user()?->can(Capability::ManageMessages->value) ?? false,
            403,
        );
    }
}

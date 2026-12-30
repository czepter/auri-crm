<?php

namespace App\Integration\Http\Controllers;

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Engagement\Actions\AttachThreadToCase;
use App\Engagement\Actions\PostMessage;
use App\Engagement\Data\MessageData;
use App\Engagement\Enums\InboundMessageState;
use App\Engagement\Models\InboundMessage;
use App\Engagement\Models\Thread;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureApiTokenScope;
use App\Models\User;
use App\Support\LiveUpdate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * The api surface's half of E-12/P-04 — the same PostMessage, AttachThreadToCase
 * and workState() the admin Posteingang (App\Engagement\Http\Controllers\InboxController)
 * uses, reused rather than duplicated.
 */
class InboxController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = EnsureApiTokenScope::userOf($request->user('api'));

        $threads = Thread::query()
            ->visible()
            ->when($user !== null, fn ($query) => $query->where(
                fn ($visible) => $visible->whereDoesntHave('case')
                    ->orWhereHas('case', fn ($case) => $case->visibleTo($user))
            ))
            ->with(['case', 'latestMessage', 'participants.contact', 'participants.gaps'])
            ->withExists(['messages as from_mail' => fn ($query) => $query->whereNotNull('contact_id')])
            ->latest()
            ->limit(100)
            ->get();

        return response()->json(['data' => $threads->map(fn (Thread $thread) => $this->row($thread))->values()]);
    }

    public function reply(Request $request, Thread $thread, PostMessage $post): JsonResponse
    {
        abort_if($thread->isUnsentOnly(), 404);

        $validated = $request->validate(['body' => ['required', 'string', 'max:20000']]);

        $actor = $this->actor($request);

        if ($actor === null) {
            throw ValidationException::withMessages(['actor' => 'Nachrichten senden braucht einen Zugang mit Mitarbeiter.']);
        }

        if (! $thread->participants()->active()->whereNotNull('contact_id')->exists()) {
            throw ValidationException::withMessages(['body' => 'Keine aktiven Empfänger.']);
        }

        $message = $post($thread, $actor, $validated['body']);

        LiveUpdate::publish();

        return response()->json(MessageData::fromModel($message->load('author')), 201);
    }

    public function close(Thread $thread): JsonResponse
    {
        abort_if($thread->isUnsentOnly(), 404);

        $thread->forceFill([
            'closed_message_id' => $thread->workState() === 'erledigt' ? null : $thread->latestMessage?->id,
        ])->save();

        return response()->json(['id' => $thread->public_id, 'state' => $thread->fresh()->workState()]);
    }

    public function attach(Request $request, InboundMessage $inboundMessage, PostMessage $post): JsonResponse
    {
        $validated = $request->validate(['thread' => ['required', 'string']]);

        $thread = Thread::query()->where('public_id', $validated['thread'])->firstOrFail();

        abort_if($thread->isUnsentOnly(), 404);

        $user = EnsureApiTokenScope::userOf($request->user('api'));

        abort_if($thread->case && $user !== null && ! $user->can('view', $thread->case), 403);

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

        LiveUpdate::publish();

        return response()->json(MessageData::fromModel($message->load('contact')), 201);
    }

    public function file(Request $request, Thread $thread, AttachThreadToCase $attach): JsonResponse
    {
        abort_if($thread->isUnsentOnly(), 404);

        $validated = $request->validate(['case' => ['required', 'string']]);

        $project = ClientCase::query()->where('public_id', $validated['case'])->firstOrFail();

        $user = EnsureApiTokenScope::userOf($request->user('api'));

        abort_if($user !== null && ! $user->can('view', $project), 403);

        try {
            $attach($thread, $project);
        } catch (LogicException $e) {
            throw ValidationException::withMessages(['thread' => $e->getMessage()]);
        }

        return response()->json(['id' => $thread->public_id, 'projectId' => $project->public_id]);
    }

    /** Mirrors the admin Posteingang's own row — see its doc comment. */
    private function row(Thread $thread): array
    {
        $latest = $thread->latestMessage;

        return [
            'id' => $thread->public_id,
            'projectId' => $thread->case?->public_id,
            'projectName' => $thread->case?->name,
            'subject' => $thread->subject,
            'who' => $thread->participants
                ->filter(fn ($participant) => $participant->contact_id !== null && $participant->isActive())
                ->map(fn ($participant) => $participant->contact?->name)
                ->filter()
                ->join(', ') ?: ($thread->case?->name ?? ''),
            'snippet' => $latest?->body,
            'state' => $thread->workState(),
            'waitingDays' => $latest === null ? null : (int) $latest->created_at->diffInDays(now()),
            'origin' => $thread->from_mail ? 'mail' : 'portal',
        ];
    }

    /** N-04: the consenting staff member behind an OAuth token, null for a machine one. */
    private function actor(Request $request): ?User
    {
        $principal = $request->user('api');

        return $principal instanceof User ? $principal : null;
    }
}

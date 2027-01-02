<?php

namespace App\Portal\Http\Controllers;

use App\Crm\Models\ClientCase;
use App\Engagement\Actions\PostMessage;
use App\Engagement\Actions\StartThread;
use App\Engagement\Data\ThreadData;
use App\Engagement\Models\Thread;
use App\Engagement\Models\ThreadParticipant;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Portal\Support\PortalSettings;
use App\Support\LiveUpdate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * P-04 (#223). One mailbox, not one per booking.
 *
 * A client writes to the studio, not to an order. Which booking a
 * conversation is about is something the thread carries — visibly, as its
 * own line — and something it may not carry at all, because the question
 * that comes before the booking ("do you still have anything free in
 * autumn?") is the one a per-project inbox makes impossible to ask.
 *
 * Every read is scoped through Contact::threads() (the thread_participants
 * join), never through the project. A thread with no project is reachable
 * exactly the same way as one with; a thread the contact is not a
 * participant on is a 404 either way.
 *
 * No read state: nothing in the schema records what a client has opened. The
 * rail's dot answers a question the data can answer instead — is the newest
 * line the studio's — which is what the header badge has always counted.
 */
class MailboxController extends Controller
{
    public function index(Request $request, PortalSettings $settings): Response
    {
        $contact = auth('portal')->user();

        $threads = $this->threads($request, $contact)
            ->with('case')
            ->get();

        $participants = ThreadParticipant::query()
            ->where('contact_id', $contact->id)
            ->whereIn('thread_id', $threads->pluck('id'))
            ->with('gaps')
            ->get()
            ->keyBy('thread_id');

        $latestByThread = $threads->mapWithKeys(fn (Thread $thread) => [
            $thread->id => $participants->get($thread->id)?->latestVisibleMessage(),
        ]);

        $threads = $threads
            ->sortByDesc(fn (Thread $thread) => $latestByThread->get($thread->id)?->created_at ?? $thread->created_at)
            ->values();

        // ?unterhaltung= names the thread to open; without one the newest is open,
        // which is where a client arriving from a notification mail expects
        // to land. ?betrifft= only preselects the compose field — it is the
        // link a booking screen points at, not a filter.
        $open = $request->query('unterhaltung') === null
            ? $threads->first()
            : $threads->firstWhere('public_id', $request->query('unterhaltung'));

        $openParticipant = $open === null ? null : $participants->get($open->id);
        $openCanReply = $openParticipant?->isActive() ?? false;

        if ($open !== null && $openParticipant !== null) {
            $open->setRelation(
                'messages',
                $open->messages()
                    ->visibleToParticipant($openParticipant)
                    ->with(['contact', 'author'])
                    ->get(),
            );
        }

        return Inertia::render('Threads/Index', [
            'contact' => ['name' => $contact->name],
            'live' => LiveUpdate::subscribePortal($contact->public_id),
            'studioName' => StudioSettings::current()->display_name,
            'showSwitcher' => $contact->visibleProjects()->count() > 1,
            'threads' => LiveUpdate::liveForContact($threads->map(function (Thread $thread) use ($participants, $latestByThread) {
                $participant = $participants->get($thread->id);
                $latest = $latestByThread->get($thread->id);

                return [
                    'id' => $thread->public_id,
                    'subject' => $thread->subject,
                    'reference' => $thread->case?->name,
                    'snippet' => $latest?->body,
                    'lastAt' => ($latest?->created_at ?? $thread->created_at)->toIso8601String(),
                    // The same question HandleInertiaRequests::portalNav() counts
                    // for the header badge, per row: whoever wrote the newest line
                    // owes the next one.
                    'waiting' => ($participant?->isActive() ?? false)
                        && $latest !== null
                        && $latest->contact_id === null,
                ];
            })->all(), $contact->public_id),
            'openThread' => LiveUpdate::liveForContact($open === null ? null : ThreadData::fromModel($open), $contact->public_id),
            'openCanReply' => LiveUpdate::liveForContact($openCanReply, $contact->public_id),
            'openReference' => $open?->case?->name,
            'bookings' => $this->bookings($contact, $this->scope($request)),
            'preselected' => $request->query('betrifft'),
            // P-09 (#228): messaging is three states. `booking` means every
            // thread must name one, so the "Allgemein" choice is not offered
            // — and store() refuses it, not just the form.
            'generalAllowed' => $settings->generalThreadsAllowed($contact) && $this->scope($request) === null,
        ]);
    }

    /**
     * A new conversation. `project` is optional and, when given, has to be
     * one of this contact's own visible bookings — the same
     * visibleProjects() question every other portal controller asks, so a
     * booking they are not on fails here as it does everywhere else.
     */
    public function store(Request $request, StartThread $start, PortalSettings $settings): RedirectResponse
    {
        $contact = auth('portal')->user();

        $data = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:5000'],
            'project' => [$settings->generalThreadsAllowed($contact) && $this->scope($request) === null ? 'nullable' : 'required', 'string'],
        ]);

        $project = ($data['project'] ?? '') === ''
            ? null
            : $contact->visibleProjects()->where('cases.public_id', $data['project'])
                ->when($this->scope($request), fn ($query, $scope) => $query->where('cases.public_id', $scope))
                ->firstOrFail();

        $thread = $start($project, $contact, $data['subject'], $data['body']);

        return redirect("/nachrichten?unterhaltung={$thread->public_id}");
    }

    public function reply(Request $request, string $thread, PostMessage $post): RedirectResponse
    {
        $contact = auth('portal')->user();

        $found = $this->threads($request, $contact)->where('threads.public_id', $thread)->firstOrFail();
        $participant = $found->participants()->where('contact_id', $contact->id)->firstOrFail();

        abort_unless($participant->isActive(), 403);

        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);

        $post($found, $contact, $data['body']);

        return back();
    }

    /** The "Betrifft" choices: this contact's visible bookings, newest first. */
    private function bookings($contact, ?string $scope): array
    {
        return $contact->visibleProjects()
            ->when($scope, fn ($query) => $query->where('cases.public_id', $scope))
            ->with('primaryShoot')
            ->get()
            ->map(fn (ClientCase $project) => [
                'id' => $project->public_id,
                'label' => $project->primaryShoot?->date === null
                    ? $project->name
                    : $project->name.' · '.$project->primaryShoot->date->format('d.m.Y'),
            ])
            ->all();
    }

    /** A session a mail link opened sees the conversations of its one project. */
    private function scope(Request $request): ?string
    {
        return $request->session()->get('portal_scope_case');
    }

    private function threads(Request $request, $contact)
    {
        return $contact->threads()
            ->visible()
            ->when($this->scope($request), fn ($query, $scope) => $query->whereHas('case', fn ($case) => $case->where('public_id', $scope)));
    }
}

<?php

namespace App\Crm\Http\Controllers;

use App\Crm\Actions\AttachCaseContact;
use App\Crm\Actions\BuildThread;
use App\Crm\Actions\CheckDateAvailability;
use App\Crm\Actions\DeriveCasePosition;
use App\Crm\Actions\OpenLeads;
use App\Crm\Actions\UpdateContact;
use App\Crm\Data\CasePersonData;
use App\Crm\Data\ShootData;
use App\Crm\Data\TaskRowData;
use App\Crm\Enums\CaptureChannel;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadSource;
use App\Crm\Enums\StagePipeline;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Crm\Models\ProjectType;
use App\Crm\Models\Shoot;
use App\Crm\Models\Stage;
use App\Crm\Screens\CaseHeaderData;
use App\Crm\Screens\ReadBookingPreview;
use App\Crm\Support\CrmVocabulary;
use App\Crm\Support\MailRecipient;
use App\Crm\Support\OtherSuggestions;
use App\Documents\Data\MailTemplateData;
use App\Documents\Support\DocumentMergeData;
use App\Engagement\Actions\ReplyToInquiry;
use App\Engagement\Data\ThreadData;
use App\Engagement\Exceptions\InquiryReplyDeliveryException;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
use App\Engagement\Notifications\StaffReplyPosted;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Quotes\Actions\ReadCaseQuote;
use App\Quotes\Screens\ReadQuoteList;
use App\Settings\Rules\ValidFormat;
use App\Support\LiveUpdate;
use App\Support\RecordVisit;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * C-08 (#243): one inquiry, beside the queue it came from.
 *
 * An inquiry and a project are the same record in two phases, so they are the
 * same screen with the sections that exist in that phase. This one is the
 * inquiry's: what they wrote, when they want it, what has been offered, what
 * is owed, what has been said.
 *
 * The queue groups by working state — unanswered, offer out, accepted — not
 * by the six funnel stages. Six stages are the view of the funnel; three
 * groups are the view of the day. And it stays on screen, because response
 * time is the lever: eight days of silence happen when every step costs a
 * page load.
 *
 * The head carries identity and nothing else. The phase line the draft
 * started with ("Neu seit heute 09:05 · kein Angebot · Termin nicht
 * bestätigt") stood in full twenty pixels further down — `angefragt` on the
 * shoot row, the packages under Angebot, the group in the queue. State
 * belongs where it is touched.
 */
class LeadCaseController extends Controller
{
    public function __construct(
        private readonly CheckDateAvailability $availability,
        private readonly OpenLeads $leads,
        private readonly BuildThread $thread,
    ) {}

    public function show(ClientCase $case, string $tab = 'overview'): Response|RedirectResponse
    {
        $this->authorize('view', $case);

        // A booked inquiry lives on as the project's overview.
        if ($case->isBooked()) {
            request()->session()->reflash();

            return redirect("/auftraege/{$case->public_id}");
        }

        $lead = $case->lead()->firstOrFail();

        RecordVisit::record(
            $case->isBooked() ? 'projekt' : 'anfrage',
            $case->public_id,
            $case->name,
        );

        $case->load(['contacts', 'shoots.crew.user', 'primaryShoot', 'tasks.case', 'tasks.assignee', 'notes.author']);
        $primary = $case->primaryShoot;
        $activeConversation = $case->visibleActiveThread();
        $conversation = $activeConversation
            ?? $case->threads()->visible()->reorder('id', 'desc')->first();
        $conversation?->load(['messages.contact', 'messages.author']);

        $targetThread = $activeConversation ?? $case->activeThread()->first();

        $oldToken = request()->old('send_token');
        $errors = request()->session()->get('errors');
        $isPartialChangeError = $errors?->first('reply') === __('crm.replyPartialChanged');

        $latestVisibleId = $conversation?->messages
            ?->reject(fn (Message $message) => $message->delivery_state === 'sending')
            ->last()?->id;

        $findIncomplete = function (mixed $token) use ($targetThread): ?Message {
            if (! is_string($token) || $token === '' || $targetThread === null) {
                return null;
            }

            return Message::query()
                ->where('thread_id', $targetThread->id)
                ->whereNotNull('author_id')
                ->whereIn('delivery_state', ['sending', 'failed'])
                ->whereJsonContains('send_tokens', $token)
                ->latest('id')
                ->first();
        };

        $retryToken = null;

        if ($errors !== null && $errors->has('mail') && is_string($oldToken) && $oldToken !== '') {
            $retryToken = $oldToken;
        } elseif ($isPartialChangeError && $findIncomplete($oldToken) !== null) {
            $retryToken = $oldToken;
        } elseif ($errors !== null && $errors->hasAny(['subject', 'body'])) {
            $incomplete = $findIncomplete($oldToken);

            if ($incomplete !== null && ($latestVisibleId === null || $latestVisibleId <= $incomplete->id)) {
                $retryToken = $oldToken;
            }
        }

        return Inertia::render('Leads/Show', [
            'tab' => $tab,
            'header' => LiveUpdate::live(CaseHeaderData::fromCase($case, app(DeriveCasePosition::class)($case), queue: false)),
            'conversation' => LiveUpdate::live($conversation === null ? null : ThreadData::fromModel($conversation)),
            ...array_map(LiveUpdate::live(...), $tab === 'quotes' ? app(ReadQuoteList::class)($case) : ['quotes' => [], 'payments' => null]),
            'queue' => LiveUpdate::live($this->leads->forViewer(auth('staff')->user())->queue($lead)),
            'lead' => LiveUpdate::live([
                'id' => $case->public_id,
                'projectId' => $case->public_id,
                'name' => $case->name,
                'type' => $case->type->key,
                'typeOther' => $case->type_other,
                'typeLabel' => $case->typeLabel(),
                'source' => $lead->source?->value,
                'sourceOther' => $lead->source_other,
                'sourceLabel' => $lead->sourceLabel(),
                'stage' => $lead->stage->key,
                'stageLabel' => $lead->stage->name,
                'inquiryText' => $lead->inquiry_text,
                'capturedVia' => $lead->captured_via === CaptureChannel::Other && $lead->captured_via_other === null
                    ? null
                    : $lead->capturedViaLabel(),
                'capturedAt' => $lead->captured_at->toIso8601String(),
                'waitingDays' => (int) $lead->stage_entered_at->startOfDay()->diffInDays(now()->startOfDay()),
                'waitingForReply' => $this->leads->needsStudioReply($lead),
                'lostReason' => $case->close_reason,
                'outcomeLabel' => $case->closeLabel(),
            ]),
            // The contact column stands beside the quote, not small underneath
            // it: the phone number is the reason the screen is open.
            'people' => LiveUpdate::live(CasePersonData::collect(
                $case->contacts->map(CasePersonData::fromContact(...))
            )),
            'shoots' => LiveUpdate::live(ShootData::collect(
                $case->shoots->map(fn (Shoot $shoot) => ShootData::fromShoot($shoot))
            )),
            ...array_map(LiveUpdate::live(...), app(ReadCaseQuote::class)($case)),
            'tasks' => LiveUpdate::live(TaskRowData::collect(
                $case->tasks->sortBy('due_on')->values()->map(TaskRowData::fromTask(...))
            )),
            'thread' => LiveUpdate::live(($this->thread)($case)),
            // C-10 (#245): the fixed value lists the edit state offers. Same
            // button rows the capture screen uses.
            'types' => LiveUpdate::live(app(CrmVocabulary::class)->types()
                ->filter(fn (ProjectType $type) => $type->is_active)
                ->map(fn (ProjectType $type) => ['value' => $type->key, 'label' => $type->name])->values()->all()),
            'sources' => collect(LeadSource::cases())
                ->map(fn (LeadSource $source) => ['value' => $source->value, 'label' => $source->label()])->all(),
            'presets' => [
                'type' => OtherSuggestions::for('type'),
                'source' => OtherSuggestions::for('source'),
            ],
            'week' => LiveUpdate::live($this->week($case, $primary?->date?->format('Y-m-d'))),
            'conflicts' => LiveUpdate::live($this->availability->forDate($primary?->date?->format('Y-m-d'), $case, auth('staff')->user())),
            'stages' => LiveUpdate::live(app(CrmVocabulary::class)->ordered(StagePipeline::Lead)
                ->filter(fn (Stage $stage) => $stage->is_active)
                ->map(fn (Stage $stage) => ['value' => $stage->key, 'label' => $stage->name, 'anchor' => $stage->anchor?->value])->values()->all()),
            'mailTemplates' => LiveUpdate::live(MailTemplateData::forCompose(
                $primary?->kind,
                app(DocumentMergeData::class)->forCase($case),
            )),
            'replyToken' => is_string($retryToken) && $retryToken !== '' ? $retryToken : (string) Str::uuid(),
            'partialReply' => $this->openPartialReply($targetThread),
            'replyPartialPending' => $isPartialChangeError,
            'replyLatestMessageId' => LiveUpdate::live($activeConversation?->latestMessage()->first()?->public_id),
            'replyBlocker' => LiveUpdate::live(MailRecipient::primaryOf($case, StaffReplyPosted::class)->blocker),
            'booking' => LiveUpdate::live(
                auth('staff')->user()?->can('book', $case)
                    ? app(ReadBookingPreview::class)($case)
                    : null
            ),
        ]);
    }

    public function replyPreview(Request $request, ClientCase $case): JsonResponse
    {
        $this->authorize('view', $case);
        abort_if($case->isBooked(), 404);

        $lead = $case->lead()->firstOrFail();
        $case->load(['contacts', 'shoots', 'primaryShoot']);
        $primary = $case->primaryShoot;
        $viewer = $request->user('staff');

        $activeConversation = $case->visibleActiveThread();
        $targetThread = $activeConversation ?? $case->activeThread()->first();

        $primaryContact = $case->primaryContact();
        if ($primaryContact !== null && $primaryContact->isDsgvoErased()) {
            $primaryContact = null;
        }

        $timezone = StudioSettings::current()->localTimezone();
        $waitingDays = max(0, (int) $lead->stage_entered_at->copy()->setTimezone($timezone)->startOfDay()->diffInDays(now($timezone)->startOfDay()));

        return response()->json([
            'lead' => [
                'id' => $case->public_id,
                'projectId' => $case->public_id,
                'name' => $case->name,
                'typeLabel' => $case->typeLabel(),
                'sourceLabel' => $lead->sourceLabel(),
                'inquiryText' => $lead->inquiry_text,
                'outcomeLabel' => $case->closeLabel(),
                'waitingDays' => $waitingDays,
            ],
            'primaryDate' => $primary?->date?->format('Y-m-d'),
            'primaryVenue' => $primary?->venue(),
            'primaryContact' => $primaryContact === null ? null : [
                'id' => $primaryContact->public_id,
                'name' => $primaryContact->name,
                'email' => $primaryContact->email,
                'phone' => $primaryContact->phone,
            ],
            'conflicts' => array_map(
                fn ($conflict) => $conflict->toArray(),
                $this->availability->forDate($primary?->date?->format('Y-m-d'), $case, $viewer),
            ),
            'week' => $this->week($case, $primary?->date?->format('Y-m-d')),
            'mailTemplates' => array_map(
                fn (MailTemplateData $template) => $template->toArray(),
                MailTemplateData::forCompose($primary?->kind, app(DocumentMergeData::class)->forCase($case)),
            ),
            'replyToken' => (string) Str::uuid(),
            'partialReply' => $this->openPartialReply($targetThread),
            'replyBlocker' => MailRecipient::primaryOf($case, StaffReplyPosted::class)->blocker,
            'latestMessageId' => $activeConversation?->latestMessage()->first()?->public_id,
            'canManageMessages' => $viewer->can('manageMessages', $case) && $viewer->can('update', $lead),
            'canManageQuotes' => $viewer->can('manageQuotes', $case),
            'canManageShoots' => $viewer->can('manageShoots', $case),
        ]);
    }

    public function reply(Request $request, ClientCase $case, ReplyToInquiry $reply): RedirectResponse
    {
        $lead = $case->lead()->firstOrFail();
        $this->authorize('manageMessages', $case);
        $this->authorize('update', $lead);

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255', 'not_regex:/\{\{.*\}\}/s'],
            'body' => ['required', 'string', 'max:5000', 'not_regex:/\{\{.*\}\}/s'],
            'send_token' => ['nullable', 'string', 'max:64'],
            'expected_latest_message_id' => ['nullable', 'string', 'max:64'],
            'then' => ['nullable', Rule::in(['create_quote', 'decline'])],
            'decline_reason' => ['nullable', 'string', 'max:255'],
        ], [
            'subject.not_regex' => 'Der Betreff enthält ein nicht aufgelöstes Feld.',
            'body.not_regex' => 'Die Nachricht enthält ein nicht aufgelöstes Feld.',
        ]);

        try {
            $reply(
                $case,
                auth('staff')->user(),
                $validated['subject'],
                $validated['body'],
                $validated['send_token'] ?? null,
                $request->exists('expected_latest_message_id'),
                $validated['expected_latest_message_id'] ?? null,
                ($validated['then'] ?? null) === 'decline',
                $validated['decline_reason'] ?? null,
            );
        } catch (InquiryReplyDeliveryException $e) {
            throw ValidationException::withMessages(['mail' => $e->getMessage()]);
        } catch (ValidationException $e) {
            if (($e->errors()['reply'][0] ?? null) === __('crm.replyPartialChanged')) {
                throw ValidationException::withMessages([
                    'reply' => __('crm.replyPartialChanged'),
                    'reply_partial' => '1',
                ]);
            }

            throw $e;
        }

        if (($validated['then'] ?? null) === 'create_quote' && auth('staff')->user()->can('manageQuotes', $case)) {
            return redirect("/angebote/neu?projekt={$case->public_id}");
        }

        return redirect("/anfragen/{$case->public_id}");
    }

    /**
     * C-10 (#245): editing is a state of this view, not a second screen and
     * not a route of its own. What it changes is the case's own fields —
     * occasion, source, the people, the inquiry text, the shoot rows.
     *
     * Quote, tasks and notes are untouched: they have their own actions and
     * their own rules. A quote is changed in the quote.
     *
     * Editability follows the phase. While it is an inquiry nothing is
     * reserved and nothing is signed, so date and place stand open. From
     * booked they are contract content and simply do not arrive here — the
     * read view keeps them, and changing them is a request (P-07), not an
     * edit. Refused rather than silently dropped: a save that reports success
     * and changes nothing is worse than one that says no.
     */
    public function update(Request $request, ClientCase $case, UpdateContact $updateContact, AttachCaseContact $attach): RedirectResponse
    {
        $lead = $case->lead()->firstOrFail();
        // The same authority that moves a shoot: the case's own fields are
        // the inquiry's substance, and ManageShoots is the capability that
        // already governs it. No new ability for the same decision.
        $this->authorize('manageShoots', $case);

        // Jede Karte des Falls schickt ihre eigene Teilmenge, seit es keinen
        // Bearbeiten-Modus über den ganzen Bildschirm mehr gibt: wer die
        // Kontakte speichert, hat den Anfragetext nicht in der Hand und darf
        // ihn nicht mitschicken müssen.
        $validated = $request->validate([
            'type' => ['sometimes', 'required', Rule::exists('project_types', 'key')->where('is_active', true)],
            'type_other' => ['nullable', 'string', 'max:120'],
            'source' => ['sometimes', 'nullable', Rule::enum(LeadSource::class)],
            'source_other' => ['nullable', 'string', 'max:120'],
            'inquiry_text' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'people' => ['array'],
            'people.*.id' => ['required', 'string', 'size:24'],
            'people.*.name' => ['required', 'string', 'max:255'],
            'people.*.email' => ['nullable', 'email', 'max:255'],
            'people.*.phone' => ['nullable', 'string', 'max:64', new ValidFormat('phone')],
            // Freitext: „Trauredner" ist eine Rolle, die in keiner Aufzählung
            // steht. CaseContactRole bleibt die Liste der Vorschläge.
            'people.*.role' => ['nullable', 'string', 'max:60'],
            'shoots' => ['array'],
            'shoots.*.id' => ['required', 'string', 'size:24'],
            'shoots.*.date' => ['nullable', 'date_format:Y-m-d'],
            'shoots.*.venue_name' => ['nullable', 'string', 'max:255'],
            'shoots.*.venue_city' => ['nullable', 'string', 'max:255'],
            'shoots.*.call_time' => ['nullable', 'date_format:H:i'],
            'shoots.*.end_time' => ['nullable', 'date_format:H:i'],
            // Die neue Zeile der Kontaktkarte: mit den übrigen Kontakten
            // gespeichert oder gar nicht.
            ...($request->has('contact') ? LeadContactController::rules('contact.') : []),
        ]);

        DB::transaction(function () use ($case, $lead, $validated, $updateContact, $attach) {
            // Ein Termin verschiebt sich, auch nachdem gebucht wurde — das ist
            // der häufigste Vorgang überhaupt und war bis hierher ein 422.
            if (array_key_exists('type', $validated)) {
                $case->update([
                    'type' => $validated['type'],
                    'type_other' => $validated['type_other'] ?? null,
                ]);
            }

            $leadFields = array_intersect_key($validated, array_flip(['source', 'source_other', 'inquiry_text']));

            if ($leadFields !== []) {
                $lead->update($leadFields);
            }

            foreach ($validated['people'] ?? [] as $index => $person) {
                $contact = $case->contacts()->where('contacts.public_id', $person['id'])->first();

                if ($contact === null) {
                    continue;
                }

                $email = $person['email'] ?? null;

                // Die Adresse ist die Portal-Anmeldung dieses Kunden, nicht
                // Teil des Falls: dieselbe Hoheit wie im Adressbuch.
                if ($email !== $contact->email) {
                    $this->authorize('update', $contact);

                    if ($email !== null && Contact::query()->where('email', $email)->whereKeyNot($contact->id)->exists()) {
                        throw ValidationException::withMessages(['people' => __('validation.unique', ['attribute' => 'email'])]);
                    }
                }

                $updateContact($contact, [
                    'name' => $person['name'],
                    'email' => $email,
                    'phone' => $person['phone'] ?? null,
                ], auth('staff')->user());

                // Der Hauptkontakt behält seine Rolle: an ihr hängt der
                // partielle Unique-Index, und wer bucht, entscheidet die
                // Erfassung.
                if (filled($person['role'] ?? null) && $contact->pivot->role !== CaseContactRole::Primary->value) {
                    if (CaseContactRole::isPrimary($person['role'])) {
                        throw ValidationException::withMessages(["people.{$index}.role" => __('crm.primaryRole')]);
                    }

                    $case->setContactRole($contact, $person['role']);
                }
            }

            if (isset($validated['contact'])) {
                $attach($case, auth('staff')->user(), $validated['contact'], 'contact.');
            }

            foreach ($validated['shoots'] ?? [] as $row) {
                $case->shoots()
                    ->where('public_id', $row['id'])
                    ->first()
                    ?->update([
                        'date' => $row['date'] ?? null,
                        'venue_name' => $row['venue_name'] ?? null,
                        'venue_city' => $row['venue_city'] ?? null,
                        'call_time' => $row['call_time'] ?? null,
                        'end_time' => $row['end_time'] ?? null,
                    ]);
            }
        });

        return back();
    }

    // ponytail: resolves the lead ids /anfragen carried before #520; drop once
    // notifications and bookmarks holding them have aged out.
    public static function legacyRedirect(Request $request): RedirectResponse
    {
        $legacy = $request->route()->originalParameter('case');
        $case = Lead::query()->where('legacy_public_id', $legacy)->firstOrFail()->case;

        return redirect(str_replace($legacy, $case->public_id, $request->getRequestUri()), 301);
    }

    /** @return ?array{token: string, subject: string, body: string} */
    private function openPartialReply(?Thread $thread): ?array
    {
        if ($thread === null) {
            return null;
        }

        $latest = Message::query()
            ->where('thread_id', $thread->id)
            ->latest('id')
            ->first();

        if ($latest === null
            || $latest->author_id === null
            || ! in_array($latest->delivery_state, ['sending', 'failed'], true)
            || ($latest->send_tokens ?? []) === []
            || ! $latest->deliveries()->exists()) {
            return null;
        }

        return [
            'token' => $latest->send_tokens[0],
            'subject' => (string) $latest->subject,
            'body' => (string) $latest->body,
        ];
    }

    /**
     * The queue itself. Every open inquiry, so ↑↓ can walk it without the
     * screen having to fetch the next one.
     */
    /**
     * What lies around the requested day: every other project's shoots in
     * that week. A date is answered by what is already on it, not by a rule.
     *
     * @return list<array{date: string, what: string, projectId: string}>
     */
    private function week(ClientCase $case, ?string $date): array
    {
        if ($date === null) {
            return [];
        }

        $from = CarbonImmutable::parse($date)->subDays(3);
        $viewer = auth('staff')->user();

        return Shoot::query()
            ->with('case')
            ->whereKeyNot($case->shoots->pluck('id')->all() ?: [0])
            ->when($viewer !== null, fn ($q) => $q->whereHas('case', fn ($caseQuery) => $caseQuery->visibleTo($viewer)))
            ->uncancelled()
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $from->addDays(6)->toDateString())
            ->orderBy('date')
            ->get()
            ->map(fn (Shoot $shoot) => [
                'date' => $shoot->date->format('Y-m-d'),
                'what' => $shoot->case->name,
                'projectId' => $shoot->case->public_id,
            ])
            ->all();
    }
}

<?php

namespace App\Engagement\Actions;

use App\Crm\Actions\AdvanceLeadStage;
use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Enums\LeadOutcome;
use App\Crm\Enums\StageAnchor;
use App\Crm\Enums\StagePipeline;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Crm\Models\Stage;
use App\Crm\Support\CrmVocabulary;
use App\Crm\Support\MailRecipient;
use App\Engagement\Exceptions\InquiryReplyDeliveryException;
use App\Engagement\Models\Message;
use App\Engagement\Models\MessageDelivery;
use App\Engagement\Models\Thread;
use App\Engagement\Notifications\StaffReplyPosted;
use App\Engagement\Support\InboundAddress;
use App\Engagement\Support\MessageIdentifier;
use App\Enums\WorkflowEventType;
use App\Models\StudioSettings;
use App\Models\User;
use App\Models\WorkflowEvent;
use App\Notifications\NotificationService;
use App\Support\LiveUpdate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class ReplyToInquiry
{
    private const ADVISORY_LOCK_NAMESPACE = 718293;

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly IssueClientDeepLink $issueLink,
        private readonly AdvanceLeadStage $advance,
        private readonly CrmVocabulary $stages,
    ) {}

    public function __invoke(
        ClientCase $case,
        User $actor,
        string $subject,
        string $body,
        ?string $sendToken = null,
        bool $checkExpectedLatestMessage = false,
        ?string $expectedLatestMessageId = null,
        bool $decline = false,
        ?string $declineReason = null,
    ): ?Message {
        // Session advisory lock serializes concurrent clicks per case and is
        // released automatically by PostgreSQL if a worker dies mid-SMTP.
        DB::selectOne('select pg_advisory_lock(?, ?)', [self::ADVISORY_LOCK_NAMESPACE, $case->id]);

        try {
            return $this->send(
                $case,
                $actor,
                $subject,
                $body,
                $sendToken,
                $checkExpectedLatestMessage,
                $expectedLatestMessageId,
                $decline,
                $declineReason,
            );
        } finally {
            DB::selectOne('select pg_advisory_unlock(?, ?)', [self::ADVISORY_LOCK_NAMESPACE, $case->id]);
        }
    }

    private function send(
        ClientCase $case,
        User $actor,
        string $subject,
        string $body,
        ?string $sendToken,
        bool $checkExpectedLatestMessage,
        ?string $expectedLatestMessageId,
        bool $decline,
        ?string $declineReason,
    ): ?Message {
        try {
            [
                $locked,
                $lead,
                $thread,
                $message,
                $recipients,
                $createdThread,
                $resumed,
                $alreadyDeliveredIds,
            ] = DB::transaction(function () use (
                $case,
                $actor,
                $subject,
                $body,
                $sendToken,
                $checkExpectedLatestMessage,
                $expectedLatestMessageId,
            ) {
                $locked = ClientCase::query()->lockForUpdate()->findOrFail($case->id);
                $lead = $locked->lead()->first();

                if ($lead === null) {
                    throw ValidationException::withMessages(['reply' => __('crm.noInquiry')]);
                }

                $alreadySent = $sendToken !== null
                    ? Message::query()
                        ->whereHas('thread', fn (Builder $q) => $q->where('case_id', $locked->id))
                        ->where('delivery_state', 'sent')
                        ->whereJsonContains('send_tokens', $sendToken)
                        ->with('thread')
                        ->latest('id')
                        ->first()
                    : null;

                if ($alreadySent !== null) {
                    if ($alreadySent->subject === $subject && $alreadySent->body === $body) {
                        return [null, null, null, null, collect(), false, false, []];
                    }

                    throw ValidationException::withMessages(['reply' => __('crm.inquiryChanged')]);
                }

                if ($locked->isClosed()) {
                    throw ValidationException::withMessages(['reply' => __('crm.inquiryClosed')]);
                }

                if ($locked->isBooked()) {
                    throw ValidationException::withMessages(['reply' => __('crm.inquiryBooked')]);
                }

                $incomplete = $sendToken !== null
                    ? Message::query()
                        ->whereHas('thread', fn (Builder $q) => $q->where('case_id', $locked->id))
                        ->whereNotNull('author_id')
                        ->whereIn('delivery_state', ['sending', 'failed'])
                        ->whereJsonContains('send_tokens', $sendToken)
                        ->with('thread')
                        ->latest('id')
                        ->first()
                    : null;

                $thread = $incomplete?->thread
                    ?? $locked->visibleActiveThread()
                    ?? $locked->threads()->visible()->reorder('id', 'desc')->first()
                    ?? $locked->latestThread()->first();

                $latestVisible = $thread?->latestMessage()->first();

                if ($checkExpectedLatestMessage) {
                    $actualLatest = $latestVisible?->public_id;
                    $expected = $expectedLatestMessageId === '' ? null : $expectedLatestMessageId;
                    $beforeIncomplete = null;

                    if ($incomplete !== null && ($latestVisible === null || $latestVisible->id === $incomplete->id)) {
                        $beforeIncomplete = $thread->messages()
                            ->where('id', '<', $incomplete->id)
                            ->where(fn (Builder $q) => $q->whereNull('delivery_state')->orWhere('delivery_state', '!=', 'sending'))
                            ->latest('id')
                            ->value('public_id');
                    }

                    $matches = $actualLatest === $expected
                        || ($incomplete !== null
                            && ($latestVisible === null || $latestVisible->id === $incomplete->id)
                            && $expected === $beforeIncomplete);

                    if (! $matches) {
                        throw ValidationException::withMessages(['reply' => __('crm.inquiryChanged')]);
                    }
                }

                $primary = MailRecipient::primaryOf($locked, StaffReplyPosted::class)->orFail('recipient');

                if ($incomplete === null) {
                    $candidate = Message::query()
                        ->whereHas('thread', fn (Builder $q) => $q->where('case_id', $locked->id))
                        ->whereNotNull('author_id')
                        ->whereIn('delivery_state', ['sending', 'failed'])
                        ->whereNotNull('send_tokens')
                        ->where('subject', $subject)
                        ->where('body', $body)
                        ->whereHas('deliveries')
                        ->with('thread')
                        ->latest('id')
                        ->first();

                    if ($candidate !== null && ($candidate->send_tokens ?? []) !== []) {
                        $incomplete = $candidate;
                        $thread = $incomplete->thread;
                    }
                }

                if ($incomplete !== null) {
                    $alreadyDeliveredIds = $incomplete->deliveries()
                        ->pluck('contact_id')
                        ->map(fn ($id) => (int) $id)
                        ->all();

                    if ($alreadyDeliveredIds === [] && $latestVisible !== null && $latestVisible->id > $incomplete->id) {
                        $incomplete->delete();
                        $incomplete = null;
                    }
                }

                if ($incomplete !== null) {

                    $hasMailableParticipant = $thread->participants()
                        ->active()
                        ->whereNotNull('contact_id')
                        ->whereHas('contact', fn ($q) => $q->whereNull('dsgvo_erased_at')->whereNotNull('email'))
                        ->exists();

                    if (! $hasMailableParticipant) {
                        $thread->participants()->firstOrCreate(['contact_id' => $primary->id]);
                    }

                    if ($alreadyDeliveredIds !== [] && ($incomplete->subject !== $subject || $incomplete->body !== $body)) {
                        throw ValidationException::withMessages(['reply' => __('crm.replyPartialChanged')]);
                    }

                    if ($sendToken !== null && ! in_array($sendToken, $incomplete->send_tokens ?? [], true)) {
                        $incomplete->forceFill([
                            'send_tokens' => [...($incomplete->send_tokens ?? []), $sendToken],
                        ])->save();
                    }

                    if ($alreadyDeliveredIds === []) {
                        $incomplete->forceFill([
                            'subject' => $subject,
                            'body' => $body,
                            'delivery_state' => 'sending',
                        ])->save();
                    }

                    if ($thread->isUnsentOnly()) {
                        $thread->forceFill(['subject' => $subject])->save();
                    }

                    $thread->participants()->firstOrCreate(['user_id' => $actor->id]);

                    $recipients = $this->recipients($thread)
                        ->reject(fn (Contact $contact) => in_array($contact->id, $alreadyDeliveredIds, true))
                        ->values();

                    if ($recipients->isEmpty() && $alreadyDeliveredIds === []) {
                        throw ValidationException::withMessages(['recipient' => __('crm.noRecipient')]);
                    }

                    $incomplete->setRelation('thread', $thread);

                    return [$locked, $lead, $thread, $incomplete, $recipients, false, true, $alreadyDeliveredIds];
                }

                $createdThread = false;

                if ($thread === null) {
                    $thread = Thread::create([
                        'case_id' => $locked->id,
                        'subject' => $subject,
                    ]);
                    $createdThread = true;

                    $locked->clientContacts()
                        ->whereNull('contacts.dsgvo_erased_at')
                        ->get()
                        ->each(fn (Contact $contact) => $thread->participants()->firstOrCreate(['contact_id' => $contact->id]));
                } else {
                    if ($thread->isUnsentOnly()) {
                        $thread->forceFill(['subject' => $subject])->save();
                    }

                    $hasMailableParticipant = $thread->participants()
                        ->active()
                        ->whereNotNull('contact_id')
                        ->whereHas('contact', fn ($q) => $q->whereNull('dsgvo_erased_at')->whereNotNull('email'))
                        ->exists();

                    if (! $hasMailableParticipant) {
                        $thread->participants()->firstOrCreate(['contact_id' => $primary->id]);
                    }
                }

                $thread->participants()->firstOrCreate(['user_id' => $actor->id]);

                $recipients = $this->recipients($thread);

                if ($recipients->isEmpty()) {
                    throw ValidationException::withMessages(['recipient' => __('crm.noRecipient')]);
                }

                $message = $thread->messages()->create([
                    'author_id' => $actor->id,
                    'subject' => $subject,
                    'body' => $body,
                ]);

                $message->forceFill([
                    'email_message_id' => MessageIdentifier::for($message),
                    'delivery_state' => 'sending',
                    'send_tokens' => $sendToken !== null ? [$sendToken] : [],
                ])->save();

                return [$locked, $lead, $thread, $message, $recipients, $createdThread, false, []];
            });
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            throw new InquiryReplyDeliveryException(__('crm.replyDeliveryFailed'), previous: $e);
        }

        if ($locked === null) {
            return null;
        }

        if ($resumed && $recipients->isEmpty()) {
            if ($alreadyDeliveredIds === []) {
                throw ValidationException::withMessages(['recipient' => __('crm.noRecipient')]);
            }

            DB::transaction(function () use ($locked, $lead, $message, $actor, $decline, $declineReason) {
                $message->forceFill(['delivery_state' => 'sent'])->save();
                $this->recordStudioRepliedOnce($locked, $message);
                $this->finalizeLead($lead, $actor, $decline, $declineReason, deliveredAll: true);
            });

            LiveUpdate::publish();

            return $message;
        }

        // Mail leaves the building outside any DB transaction: each delivered
        // recipient is persisted immediately in message_deliveries so a crash
        // or retry never sends a duplicate mail.
        [$deliveredContacts, $deliveryError] = $this->deliver($message, $locked, $recipients);

        $hasAnyDelivery = $alreadyDeliveredIds !== [] || $deliveredContacts !== [];

        if (! $hasAnyDelivery) {
            DB::transaction(function () use ($message, $thread, $createdThread, $resumed) {
                $message->delete();

                if ($createdThread || $resumed) {
                    $lockedThread = Thread::query()->lockForUpdate()->find($thread->id);

                    if ($lockedThread !== null && ! $lockedThread->messages()->exists()) {
                        $lockedThread->delete();
                    }
                }
            });

            throw new InquiryReplyDeliveryException(__('crm.replyDeliveryFailed'), previous: $deliveryError);
        }

        DB::transaction(function () use ($locked, $lead, $message, $actor, $decline, $declineReason, $deliveryError) {
            $message->forceFill([
                'delivery_state' => $deliveryError === null ? 'sent' : 'failed',
            ])->save();

            $this->recordStudioRepliedOnce($locked, $message);
            $this->finalizeLead($lead, $actor, $decline, $declineReason, deliveredAll: $deliveryError === null);
        });

        LiveUpdate::publish();

        if ($deliveredContacts !== []) {
            LiveUpdate::publishToContacts(collect(array_column($deliveredContacts, 'public_id')));
        }

        if ($deliveryError !== null) {
            throw new InquiryReplyDeliveryException(__('crm.replyDeliveryFailed'), previous: $deliveryError);
        }

        return $message;
    }

    private function recordStudioRepliedOnce(ClientCase $case, Message $message): void
    {
        $exists = WorkflowEvent::query()
            ->where('type', WorkflowEventType::StudioReplied)
            ->where('case_id', $case->id)
            ->where('payload->message', $message->public_id)
            ->exists();

        if ($exists) {
            return;
        }

        WorkflowEvent::record(
            WorkflowEventType::StudioReplied,
            $case->id,
            ['message' => $message->public_id],
        );
    }

    private function finalizeLead(Lead $lead, User $actor, bool $decline, ?string $declineReason, bool $deliveredAll): void
    {
        $freshLead = $lead->fresh();

        if ($freshLead === null) {
            return;
        }

        if ($decline) {
            if ($deliveredAll) {
                $this->advance->markLost(
                    $freshLead,
                    filled($declineReason) ? $declineReason : __('crm.declineDefaultReason'),
                    $actor,
                    LeadOutcome::Declined,
                );
            }

            return;
        }

        $this->advanceIfNew($freshLead, $actor);
    }

    /** @return Collection<int, Contact> */
    private function recipients(Thread $thread): Collection
    {
        return $thread->participants()
            ->active()
            ->whereNotNull('contact_id')
            ->with('contact')
            ->get()
            ->pluck('contact')
            ->filter(fn (?Contact $contact) => $contact !== null && $contact->dsgvo_erased_at === null && filled($contact->email))
            ->unique('id')
            ->values();
    }

    /**
     * @param  Collection<int, Contact>  $recipients
     * @return array{0: list<array{id: int, public_id: string}>, 1: ?Throwable}
     */
    private function deliver(Message $message, ClientCase $case, Collection $recipients): array
    {
        $secret = StudioSettings::current()->inbound_secret;
        $replyTo = $secret === null ? null : InboundAddress::forThread($message->thread, $secret);
        $delivered = [];
        $firstError = null;

        foreach ($recipients as $contact) {
            $link = null;
            $sent = false;

            try {
                $link = $case->contacts()->whereKey($contact->id)->exists()
                    ? ($this->issueLink)($contact, $case, DeepLinkTarget::Message)
                    : null;

                $this->notifications->sendNow($contact, new StaffReplyPosted($message, $replyTo, $link));
                $sent = true;
            } catch (Throwable $e) {
                if ($link !== null && str_contains($link->url, '#')) {
                    $rawToken = explode('#', $link->url, 2)[1];
                    ClientDeepLink::query()->where('token_hash', ClientDeepLink::hash($rawToken))->delete();
                }

                report($e);
                $firstError ??= $e;
            }

            if (! $sent) {
                continue;
            }

            $delivered[] = ['id' => $contact->id, 'public_id' => $contact->public_id];

            try {
                MessageDelivery::query()->firstOrCreate(
                    ['message_id' => $message->id, 'contact_id' => $contact->id],
                    ['delivered_at' => now()],
                );
            } catch (Throwable $e) {
                report($e);
                $firstError ??= $e;
            }
        }

        return [$delivered, $firstError];
    }

    private function advanceIfNew(Lead $lead, User $actor): void
    {
        $current = $lead->stage;

        if ($current === null || $current->anchor !== StageAnchor::Entry) {
            return;
        }

        $quoteSent = $this->stages->anchored(StagePipeline::Lead, StageAnchor::QuoteSent);

        $next = $this->stages->ordered(StagePipeline::Lead)
            ->first(fn (Stage $stage) => $stage->is_active
                && $stage->sort_order > $current->sort_order
                && ($quoteSent === null || $stage->sort_order < $quoteSent->sort_order)
                && $stage->anchor !== StageAnchor::Won);

        if ($next === null) {
            return;
        }

        ($this->advance)($lead, $next, $actor);
    }
}

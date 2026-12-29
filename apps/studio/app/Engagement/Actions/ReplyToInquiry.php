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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class ReplyToInquiry
{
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
        $tokenKey = $sendToken === null ? null : "inquiry-reply-token:{$case->id}:{$sendToken}";

        if ($tokenKey !== null && ! Cache::add($tokenKey, true, now()->addMinutes(10))) {
            return null;
        }

        try {
            [$locked, $lead, $thread, $message, $recipients, $createdThread] = DB::transaction(function () use (
                $case,
                $actor,
                $subject,
                $body,
                $checkExpectedLatestMessage,
                $expectedLatestMessageId,
            ) {
                $locked = ClientCase::query()->lockForUpdate()->findOrFail($case->id);
                $lead = $locked->lead()->first();

                if ($lead === null) {
                    throw ValidationException::withMessages(['reply' => __('crm.noInquiry')]);
                }

                if ($locked->isClosed()) {
                    throw ValidationException::withMessages(['reply' => __('crm.inquiryClosed')]);
                }

                if ($locked->isBooked()) {
                    throw ValidationException::withMessages(['reply' => __('crm.inquiryBooked')]);
                }

                $thread = $locked->latestThread()->first();

                if ($checkExpectedLatestMessage) {
                    $actualLatest = $thread?->latestMessage()->first()?->public_id;
                    $expected = $expectedLatestMessageId === '' ? null : $expectedLatestMessageId;

                    if ($actualLatest !== $expected) {
                        throw ValidationException::withMessages(['reply' => __('crm.inquiryChanged')]);
                    }
                }

                $primary = MailRecipient::primaryOf($locked, StaffReplyPosted::class)->orFail('recipient');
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
                ])->save();

                return [$locked, $lead, $thread, $message, $recipients, $createdThread];
            });
        } catch (ValidationException $e) {
            if ($tokenKey !== null) {
                Cache::forget($tokenKey);
            }

            throw $e;
        } catch (Throwable $e) {
            if ($tokenKey !== null) {
                Cache::forget($tokenKey);
            }

            report($e);

            throw new InquiryReplyDeliveryException(__('crm.replyDeliveryFailed'), previous: $e);
        }

        // Mail leaves the building outside any DB transaction: an already-sent
        // message and its deep link cannot be rolled back.
        [$deliveredPublicIds, $deliveryError] = $this->deliver($message, $locked, $recipients);

        if ($deliveredPublicIds === []) {
            DB::transaction(function () use ($message, $thread, $createdThread) {
                $message->delete();

                if ($createdThread) {
                    $thread->delete();
                }
            });

            if ($tokenKey !== null) {
                Cache::forget($tokenKey);
            }

            throw new InquiryReplyDeliveryException(__('crm.replyDeliveryFailed'), previous: $deliveryError);
        }

        DB::transaction(function () use ($locked, $lead, $message, $actor, $decline, $declineReason, $deliveryError) {
            $message->forceFill([
                'delivery_state' => $deliveryError === null ? 'sent' : 'failed',
            ])->save();

            WorkflowEvent::record(
                WorkflowEventType::StudioReplied,
                $locked->id,
                ['message' => $message->public_id],
            );

            $freshLead = $lead->fresh();

            if ($freshLead === null) {
                return;
            }

            if ($decline) {
                $this->advance->markLost(
                    $freshLead,
                    filled($declineReason) ? $declineReason : __('crm.declineDefaultReason'),
                    $actor,
                    LeadOutcome::Declined,
                );
            } else {
                $this->advanceIfNew($freshLead, $actor);
            }
        });

        LiveUpdate::publish();
        LiveUpdate::publishToContacts(collect($deliveredPublicIds));

        if ($deliveryError !== null) {
            throw new InquiryReplyDeliveryException(__('crm.replyDeliveryFailed'), previous: $deliveryError);
        }

        return $message;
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
     * @return array{0: list<string>, 1: ?Throwable}
     */
    private function deliver(Message $message, ClientCase $case, Collection $recipients): array
    {
        $secret = StudioSettings::current()->inbound_secret;
        $replyTo = $secret === null ? null : InboundAddress::forThread($message->thread, $secret);
        $delivered = [];
        $firstError = null;

        foreach ($recipients as $contact) {
            $link = null;

            try {
                $link = $case->contacts()->whereKey($contact->id)->exists()
                    ? ($this->issueLink)($contact, $case, DeepLinkTarget::Message)
                    : null;

                $this->notifications->sendNow($contact, new StaffReplyPosted($message, $replyTo, $link));
                $delivered[] = $contact->public_id;
            } catch (Throwable $e) {
                if ($link !== null && str_contains($link->url, '#')) {
                    $rawToken = explode('#', $link->url, 2)[1];
                    ClientDeepLink::query()->where('token_hash', ClientDeepLink::hash($rawToken))->delete();
                }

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

<?php

namespace App\Quotes\Actions;

use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Support\MailRecipient;
use App\Models\User;
use App\Notifications\NotificationService;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Notifications\QuoteFollowUp;
use App\Support\AuditLogger;
use DomainException;
use Illuminate\Validation\ValidationException;

class FollowUpQuote
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly IssueClientDeepLink $issueLink,
    ) {}

    public function __invoke(Quote $quote, User $actor, string $subject, string $message): void
    {
        abort_if($quote->isImported(), 404);

        if ($quote->status !== QuoteStatus::Sent) {
            throw new DomainException("Quote {$quote->public_id} is {$quote->status->value}, only a sent quote can be followed up.");
        }

        $contact = MailRecipient::primaryOf($quote->case, QuoteFollowUp::class)->orFail('quote');

        if ($blocker = QuoteFollowUp::blocker($quote, $contact)) {
            throw ValidationException::withMessages(['quote' => $blocker]);
        }

        $link = ($this->issueLink)($contact, $quote->case, DeepLinkTarget::Quote);

        $this->notifications->send($contact, new QuoteFollowUp($quote, $subject, $message, $link));

        AuditLogger::record(
            event: 'quote.followed_up',
            actor: $actor,
            context: ['project' => $quote->case->public_id, 'number' => $quote->number],
            subject: $quote->public_id,
            projectId: $quote->case_id,
        );
    }
}

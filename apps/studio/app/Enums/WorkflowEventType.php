<?php

namespace App\Enums;

/** A domain event the outbox carries; the values are the trigger and wait events of resources/js/lib/workflow/registry.ts. */
enum WorkflowEventType: string
{
    case InquiryReceived = 'inquiry_received';
    case QuoteSent = 'quote_sent';
    case QuoteAccepted = 'quote_accepted';
    case PaymentReceived = 'payment_received';
    case QuestionnaireSubmitted = 'questionnaire_submitted';
    case ShootStatusChanged = 'shoot_status_changed';
    case ShootRescheduled = 'shoot_rescheduled';
    case GalleryPublished = 'gallery_published';
    case MessageReceived = 'message_received';
    case StudioReplied = 'studio_replied';
    case TaskCompleted = 'task_completed';
    case CaseClosed = 'case_closed';
    /** A note „Sache geklärt“: the matter was settled by phone or in person, and counts as the customer's reply. */
    case CaseSettled = 'case_settled';

    /** The name a wait node gives this event. */
    public function waitEvent(): string
    {
        return $this->isReply() ? 'customer_replied' : $this->value;
    }

    public function isReply(): bool
    {
        return $this === self::MessageReceived || $this === self::CaseSettled;
    }
}

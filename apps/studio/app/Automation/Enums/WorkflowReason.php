<?php

namespace App\Automation\Enums;

use App\Crm\Enums\HasLabel;
use App\Enums\WorkflowEventType;

/** The reason_code on a run log entry; label() is its reason_text. */
enum WorkflowReason: string implements HasLabel
{
    case ModeOff = 'mode_off';
    case ModePaused = 'mode_paused';
    case StudioPaused = 'studio_paused';
    case MissingFacts = 'missing_facts';
    case AutoSendLocked = 'auto_send_locked';
    case NoRecipient = 'no_recipient';
    case NoConsent = 'no_consent';
    case Unsubscribed = 'unsubscribed';
    case CaseClosed = 'case_closed';
    case CustomerReplied = 'customer_replied';
    case StudioReplied = 'studio_replied';
    case CaseSettled = 'case_settled';
    case ConditionUnknown = 'condition_unknown';
    case WaitUnsupported = 'wait_unsupported';
    case AnchorMissing = 'anchor_missing';
    case ActionUnavailable = 'action_unavailable';
    case NodeMissing = 'node_missing';
    case Interrupted = 'interrupted';
    case StepFailed = 'step_failed';
    case TooManyFailures = 'too_many_failures';
    case Late = 'late';
    case Rescheduled = 'rescheduled';
    case Discarded = 'discarded';
    case NoWishDate = 'no_wish_date';
    case CareMailQuota = 'care_mail_quota';
    case Rollback = 'rollback';
    case LegacySent = 'legacy_sent';
    case StepOff = 'step_off';
    case CaseBooked = 'case_booked';
    case BookingConfirmed = 'booking_confirmed';
    case Retried = 'retried';
    case ErrorStop = 'error_stop';
    case ContactErased = 'contact_erased';
    /** The same, where the workflow's own name carries the person's. */
    case ContactErasedUnnamed = 'contact_erased_unnamed';

    public static function forReply(WorkflowEventType $reply): self
    {
        return $reply === WorkflowEventType::CaseSettled ? self::CaseSettled : self::CustomerReplied;
    }

    public function label(): string
    {
        return match ($this) {
            self::ModeOff => 'Workflow aus',
            self::ModePaused => 'Workflow pausiert',
            self::StudioPaused => 'Alle Workflows pausiert',
            self::MissingFacts => 'Angaben fehlen',
            self::AutoSendLocked => 'Automatischer Versand gesperrt',
            self::NoRecipient => 'Kein Empfänger',
            self::NoConsent => 'Keine Einwilligung',
            self::Unsubscribed => 'Abgemeldet',
            self::CaseClosed => 'Fall geschlossen',
            self::CustomerReplied => 'Kunde hat geantwortet',
            self::StudioReplied => 'Studio hat geantwortet',
            self::CaseSettled => 'Sache geklärt',
            self::ConditionUnknown => 'Bedingung nicht prüfbar',
            self::WaitUnsupported => 'Warten nicht möglich',
            self::AnchorMissing => 'Datum fehlt',
            self::ActionUnavailable => 'Aktion nicht verfügbar',
            self::NodeMissing => 'Schritt fehlt',
            self::Interrupted => 'Abgebrochen',
            self::StepFailed => 'Fehler',
            self::TooManyFailures => 'Wiederholt fehlgeschlagen',
            self::Late => 'Verspätet',
            self::Rescheduled => 'Neu terminiert',
            self::Discarded => 'Verworfen',
            self::NoWishDate => 'Kein Wunschtermin',
            self::CareMailQuota => 'Quartal hat schon eine Pflege-Mail',
            self::Rollback => 'Umstellung zurückgenommen',
            self::LegacySent => 'Schon vom alten System erzeugt',
            self::StepOff => 'Schritt ausgeschaltet',
            self::CaseBooked => 'Projekt gebucht',
            self::BookingConfirmed => 'Buchungsbestätigung bereits über Buchung behandelt',
            self::Retried => 'Nach Fehler erneut ausgeführt',
            self::ErrorStop => 'Workflow wegen Fehlern gestoppt',
            self::ContactErased, self::ContactErasedUnnamed => 'Mit Kontakt gelöscht',
        };
    }
}

<?php

namespace App\Automation\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The date a legacy date-offset rule counted from. */
#[TypeScript]
enum AutomationAnchor: string
{
    case PerShoot = 'per_shoot';
    case PrimaryShoot = 'primary_shoot';
    case QuoteValidity = 'quote_validity';
    case InstallmentDue = 'installment_due';
    case GalleryExpiry = 'gallery_expiry';
    case QuestionnaireDue = 'questionnaire_due';
    case Delivered = 'delivered';
    case QuoteSent = 'quote_sent';
    case InquiryCaptured = 'inquiry_captured';
}

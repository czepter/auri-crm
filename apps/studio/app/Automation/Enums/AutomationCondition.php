<?php

namespace App\Automation\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The single state a step checks before it sends. */
#[TypeScript]
enum AutomationCondition: string
{
    case PaymentOpen = 'payment_open';
    case QuestionnaireOpen = 'questionnaire_open';
    case GalleryUnopened = 'gallery_unopened';
    case QuoteUnanswered = 'quote_unanswered';
}

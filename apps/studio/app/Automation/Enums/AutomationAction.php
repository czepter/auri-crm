<?php

namespace App\Automation\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** What a legacy rule did once it fired. */
#[TypeScript]
enum AutomationAction: string
{
    case Notice = 'notice';
    case Task = 'task';
    case MailDraft = 'mail_draft';
}

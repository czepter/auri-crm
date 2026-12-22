<?php

namespace App\Automation\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** Whom a legacy rule wrote to. */
#[TypeScript]
enum AutomationRecipient: string
{
    case Client = 'client';
    case Crew = 'crew';
    case Studio = 'studio';
}

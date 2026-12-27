<?php

namespace App\Automation\Enums;

enum LegacyRuleOutcome: string
{
    case Covered = 'covered';
    case Replaced = 'replaced';
    case Own = 'own';
    case Inactive = 'inactive';
    case Discarded = 'discarded';
    case Review = 'review';
}

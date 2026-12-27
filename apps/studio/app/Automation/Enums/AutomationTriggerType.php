<?php

namespace App\Automation\Enums;

/** What started a legacy rule. */
enum AutomationTriggerType: string
{
    case Event = 'event';
    case DateOffset = 'date_offset';
}

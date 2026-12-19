<?php

namespace App\Automation\Enums;

enum WorkflowMode: string
{
    case Off = 'off';
    case Draft = 'draft';
    case Automatic = 'automatic';
    case Paused = 'paused';
}

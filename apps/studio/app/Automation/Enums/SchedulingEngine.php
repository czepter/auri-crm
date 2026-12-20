<?php

namespace App\Automation\Enums;

enum SchedulingEngine: string
{
    case Legacy = 'legacy';
    case Shadow = 'shadow';
    case Engine = 'engine';
}

<?php

namespace App\Enums;

enum SchedulingEngine: string
{
    case Legacy = 'legacy';
    case Shadow = 'shadow';
    case Engine = 'engine';
}

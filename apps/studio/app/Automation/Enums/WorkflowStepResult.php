<?php

namespace App\Automation\Enums;

enum WorkflowStepResult: string
{
    case Sent = 'sent';
    case Draft = 'draft';
    case Skipped = 'skipped';
    case Stopped = 'stopped';
    case Failed = 'failed';
    case Rescheduled = 'rescheduled';
    case Checked = 'checked';
}

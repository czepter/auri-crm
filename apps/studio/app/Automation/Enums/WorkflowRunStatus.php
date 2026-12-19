<?php

namespace App\Automation\Enums;

enum WorkflowRunStatus: string
{
    case Running = 'running';
    case Waiting = 'waiting';
    case Done = 'done';
    case Stopped = 'stopped';
    case Failed = 'failed';
}

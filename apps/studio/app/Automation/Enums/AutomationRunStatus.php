<?php

namespace App\Automation\Enums;

enum AutomationRunStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Failed = 'failed';

    /**
     * #438: a draft the studio discarded, or an instance the switch to
     * workflows sent to nobody (AutomationRun::OVERDUE).
     */
    case Skipped = 'skipped';

    /** #438: a client mail drafted and waiting for the studio to send or discard it. */
    case AwaitingApproval = 'awaiting_approval';
}

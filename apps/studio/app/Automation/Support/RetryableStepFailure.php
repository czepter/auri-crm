<?php

namespace App\Automation\Support;

use RuntimeException;

/** The step did nothing and may be tried again, up to AdvanceWorkflowRun::MAX_FAILURES. */
class RetryableStepFailure extends RuntimeException {}

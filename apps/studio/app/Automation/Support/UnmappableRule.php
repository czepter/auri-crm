<?php

namespace App\Automation\Support;

use RuntimeException;

/** A legacy rule the workflows cannot express; the message is the reason shown in the migration report. */
class UnmappableRule extends RuntimeException {}

<?php

namespace App\Integration\Support;

use RuntimeException;

/** The code only, never the provider's body: a body may echo the key. */
class AiUnavailable extends RuntimeException {}

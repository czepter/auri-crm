<?php

namespace App\Integration\Support;

use RuntimeException;

class IntegrationsNotConfigured extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('INTEGRATIONS_KEK is not set.');
    }
}

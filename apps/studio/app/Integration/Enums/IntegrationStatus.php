<?php

namespace App\Integration\Enums;

enum IntegrationStatus: string
{
    case Off = 'off';
    case Connected = 'connected';
    case Error = 'error';
}

<?php

namespace App\Integration\Enums;

enum IntegrationKind: string
{
    case Ai = 'ai';
    case WhatsappZernio = 'whatsapp_zernio';
}

<?php

namespace App\Crm\Enums;

enum ConsentStatus: string implements HasLabel
{
    case Granted = 'granted';
    case Objected = 'objected';

    public function label(): string
    {
        return match ($this) {
            self::Granted => 'Einwilligung',
            self::Objected => 'Widerspruch',
        };
    }
}

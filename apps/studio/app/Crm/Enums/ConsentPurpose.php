<?php

namespace App\Crm\Enums;

/** AURIC-149: congratulations rest on legitimate interest or opt-in by studio; anything selling always needs opt-in. */
enum ConsentPurpose: string implements HasLabel
{
    case Care = 'care';
    case Sales = 'sales';

    public function label(): string
    {
        return match ($this) {
            self::Care => 'Pflege-Mails',
            self::Sales => 'Angebote',
        };
    }
}

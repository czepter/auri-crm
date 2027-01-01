<?php

namespace App\Tax\Enums;

use App\Tax\Support\TaxRates;

enum TaxCategory: string
{
    case Standard = 'standard';
    case Reduced = 'reduced';
    case Zero = 'zero';

    public static function ofRate(?int $rate): self
    {
        return match (true) {
            $rate === 0 => self::Zero,
            $rate !== null && TaxRates::isReduced($rate) => self::Reduced,
            default => self::Standard,
        };
    }
}

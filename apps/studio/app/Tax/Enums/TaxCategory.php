<?php

namespace App\Tax\Enums;

enum TaxCategory: string
{
    case Standard = 'standard';
    case Reduced = 'reduced';
    case Zero = 'zero';

    public static function ofRate(?int $rate): self
    {
        return match ($rate) {
            0 => self::Zero,
            700 => self::Reduced,
            default => self::Standard,
        };
    }
}

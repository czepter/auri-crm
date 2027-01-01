<?php

namespace App\Tax\Enums;

enum TaxCategory: string
{
    case Standard = 'standard';
    case Reduced = 'reduced';
    case Zero = 'zero';
}

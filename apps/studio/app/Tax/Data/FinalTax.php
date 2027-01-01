<?php

namespace App\Tax\Data;

final readonly class FinalTax
{
    /**
     * @param  list<TaxLine>  $lines  what this document taxes
     * @param  int  $offset  untaxed payments it takes off the amount due
     */
    public function __construct(public array $lines, public int $offset) {}

    public function payable(): int
    {
        return array_sum(array_map(fn (TaxLine $line) => $line->gross(), $this->lines)) - $this->offset;
    }
}

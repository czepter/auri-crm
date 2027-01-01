<?php

namespace App\Tax\Data;

final readonly class Priced
{
    public int $net;

    public int $vat;

    /**
     * @param  list<TaxLine>  $positions  in the order the lines came in
     * @param  list<TaxLine>  $lines  one per category, largest first
     */
    public function __construct(public array $positions, public array $lines)
    {
        $this->net = array_sum(array_column($lines, 'net'));
        $this->vat = array_sum(array_column($lines, 'vat'));
    }

    public function gross(): int
    {
        return $this->net + $this->vat;
    }
}

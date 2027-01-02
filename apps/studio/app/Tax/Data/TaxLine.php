<?php

namespace App\Tax\Data;

use App\Tax\Enums\TaxCategory;

final readonly class TaxLine
{
    public function __construct(
        public TaxCategory $category,
        public int $rate,
        public int $net,
        public int $vat,
    ) {}

    public static function ofGross(TaxCategory $category, int $rate, int $gross, int $vat): self
    {
        return new self($category, $rate, $gross - $vat, $vat);
    }

    /** @param  array{category: string, rate: int, net: int, vat: int}  $line */
    public static function fromArray(array $line): self
    {
        return new self(TaxCategory::from($line['category']), $line['rate'], $line['net'], $line['vat']);
    }

    public function gross(): int
    {
        return $this->net + $this->vat;
    }

    /** @return array{category: string, rate: int, net: int, vat: int} */
    public function toArray(): array
    {
        return ['category' => $this->category->value, 'rate' => $this->rate, 'net' => $this->net, 'vat' => $this->vat];
    }
}

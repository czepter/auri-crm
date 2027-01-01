<?php

namespace App\Tax\Models;

use App\Concerns\BelongsToTenant;
use App\Tax\Enums\TaxCategory;
use Illuminate\Database\Eloquent\Model;

class TaxRate extends Model
{
    use BelongsToTenant;

    protected $fillable = ['category', 'rate', 'valid_from'];

    protected function casts(): array
    {
        return ['category' => TaxCategory::class, 'rate' => 'integer', 'valid_from' => 'date:Y-m-d'];
    }
}

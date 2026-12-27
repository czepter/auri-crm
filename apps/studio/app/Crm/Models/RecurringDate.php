<?php

namespace App\Crm\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Crm\Enums\RecurringDateKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** AURIC-150: a date that comes back every year; its own year is the start, so the first occurrence is one year later. */
class RecurringDate extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    protected $fillable = ['case_id', 'kind', 'date'];

    protected function casts(): array
    {
        return [
            'kind' => RecurringDateKind::class,
            'date' => 'immutable_date',
        ];
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(ClientCase::class, 'case_id');
    }
}

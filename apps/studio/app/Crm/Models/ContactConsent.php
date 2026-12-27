<?php

namespace App\Crm\Models;

use App\Concerns\BelongsToTenant;
use App\Crm\Enums\ConsentPurpose;
use App\Crm\Enums\ConsentSource;
use App\Crm\Enums\ConsentStatus;
use Illuminate\Database\Eloquent\Model;

class ContactConsent extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['contact_id', 'purpose', 'status', 'source', 'recorded_by', 'recorded_at'];

    protected function casts(): array
    {
        return [
            'purpose' => ConsentPurpose::class,
            'status' => ConsentStatus::class,
            'source' => ConsentSource::class,
            'recorded_at' => 'immutable_datetime',
        ];
    }
}

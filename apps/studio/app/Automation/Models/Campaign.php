<?php

namespace App\Automation\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Model;

/** AURIC-151: a campaign date the seasonal workflow plans for; it never writes to customers itself. */
class Campaign extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    protected $fillable = ['name', 'date', 'project_type_key', 'active_within_months'];

    protected function casts(): array
    {
        return ['date' => 'immutable_date'];
    }
}

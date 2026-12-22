<?php

namespace App\Automation\Models;

use App\Automation\Enums\AutomationAction;
use App\Automation\Enums\AutomationAnchor;
use App\Automation\Enums\AutomationCondition;
use App\Automation\Enums\AutomationOffsetDirection;
use App\Automation\Enums\AutomationRecipient;
use App\Automation\Enums\AutomationTriggerType;
use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A legacy rule as the AURIC-226 migration reads it; its table is gone afterwards. */
class AutomationRule extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    protected $fillable = [
        'key',
        'name',
        'trigger_type',
        'event_class',
        'anchor',
        'offset_days',
        'direction',
        'notification_subject',
        'notification_body',
        'recipient_type',
        'condition',
        'project_type',
        'action',
        'is_active',
    ];

    protected $attributes = ['recipient_type' => 'client', 'action' => 'mail_draft'];

    protected function casts(): array
    {
        return [
            'action' => AutomationAction::class,
            'trigger_type' => AutomationTriggerType::class,
            'anchor' => AutomationAnchor::class,
            'direction' => AutomationOffsetDirection::class,
            'recipient_type' => AutomationRecipient::class,
            'condition' => AutomationCondition::class,
            'is_active' => 'boolean',
            'previewed_at' => 'immutable_datetime',
        ];
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRun::class);
    }
}

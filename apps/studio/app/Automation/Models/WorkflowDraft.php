<?php

namespace App\Automation\Models;

use App\Automation\Enums\WorkflowReason;
use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Voucher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

class WorkflowDraft extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    protected $fillable = [
        'workflow_run_id',
        'case_id',
        'node_id',
        'effect_key',
        'channel',
        'subject',
        'body',
        'contact_ids',
        'missing',
        'ai_used',
        'ai_notice',
        'status',
        'stale_at',
        'stale_reason',
        'sent_unchanged',
        'decided_by',
        'decided_at',
    ];

    protected $attributes = ['status' => 'open'];

    protected function casts(): array
    {
        return [
            'contact_ids' => 'array',
            'missing' => 'array',
            'ai_used' => 'boolean',
            'stale_at' => 'immutable_datetime',
            'stale_reason' => WorkflowReason::class,
            'sent_unchanged' => 'boolean',
            'decided_at' => 'immutable_datetime',
        ];
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(ClientCase::class, 'case_id');
    }

    /** @return Collection<int, Contact> */
    public function contacts(): Collection
    {
        // Checked on read: a waiting draft may still carry a voucher recipient's id.
        $recipientOnly = $this->case->contacts()
            ->wherePivot('role', Voucher::RECIPIENT_ROLE)
            ->whereNotIn('contacts.id', $this->case->clientContacts()->select('contacts.id'))
            ->pluck('contacts.id');

        return Contact::query()->whereIn('id', $this->contact_ids)->whereNotIn('id', $recipientOnly)->get();
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'workflow_run_id');
    }
}

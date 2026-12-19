<?php

namespace App\Quotes\Models;

use App\Concerns\BelongsToTenant;
use App\Crm\Models\Contact;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One written-down yes: who typed what, from where, on which version of the quote. */
class QuoteAcceptance extends Model
{
    use BelongsToTenant;

    protected $fillable = ['quote_id', 'contact_id', 'accepted_at', 'ip', 'user_agent', 'signature_name', 'quote_number', 'revision', 'via'];

    protected function casts(): array
    {
        return ['accepted_at' => 'immutable_datetime'];
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}

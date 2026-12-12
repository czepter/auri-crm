<?php

namespace App\Documents\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Concerns\HasOriginalFile;
use App\Documents\Enums\LegacyDocumentType;
use App\Models\User;
use Database\Factories\Documents\LegacyDocumentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A contract or other file the studio holds outside the app, filed for lookup
 * only. Invoices have their own rows, see Invoice::isImported().
 */
class LegacyDocument extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use HasOriginalFile;
    use HasPublicId;

    protected $fillable = ['type', 'number', 'issued_on', 'amount', 'contact_id', 'case_id', 'note', 'created_by'];

    protected function casts(): array
    {
        return [
            'type' => LegacyDocumentType::class,
            'issued_on' => 'immutable_date',
            'amount' => 'integer',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(ClientCase::class, 'case_id');
    }

    /** No project, or one the viewer may see: the rule the invoice list applies. */
    public function scopeVisibleTo(Builder $query, User $viewer): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('case_id')
            ->orWhereHas('case', fn (Builder $case) => $case->visibleTo($viewer)));
    }

    /** @param  list<LegacyDocumentType>  $types */
    public function scopeOfTypes(Builder $query, array $types): void
    {
        $query->whereIn('type', array_map(fn (LegacyDocumentType $type) => $type->value, $types));
    }

    public function scopeNewestFirst(Builder $query): void
    {
        $query->orderByDesc('issued_on')->orderByDesc('id');
    }

    protected static function newFactory(): Factory
    {
        return LegacyDocumentFactory::new();
    }
}

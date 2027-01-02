<?php

namespace App\Catalog\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Tax\Models\Concerns\HasTaxCategory;
use Database\Factories\Catalog\PackageItemFactory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * One line of what a package includes. Shaped after Q-02's QuoteItem on
 * purpose — unit_price is nullable for the same reason there: "Enthaltene
 * Leistung" is a property of the offering, not a price a quote has to fake.
 */
class PackageItem extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use HasPublicId;
    use HasTaxCategory;

    protected $fillable = ['title', 'description', 'quantity', 'unit_price', 'sort_order', 'selectable', 'selected', 'outcome', 'image_path', 'vat_rate'];

    protected $attributes = ['quantity' => 1, 'sort_order' => 0];

    protected function casts(): array
    {
        return ['selectable' => 'boolean', 'selected' => 'boolean'];
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /** Eigene Datei je Kopie: Tausch oder Löschen am Original lässt sie stehen. */
    public function copyImage(): ?string
    {
        if ($this->image_path === null) {
            return null;
        }

        $copy = "catalog/{$this->tenant_id}/".Str::random(40).'.'.pathinfo($this->image_path, PATHINFO_EXTENSION);

        return Storage::disk('documents')->copy($this->image_path, $copy) ? $copy : null;
    }

    protected static function newFactory(): Factory
    {
        return PackageItemFactory::new();
    }
}

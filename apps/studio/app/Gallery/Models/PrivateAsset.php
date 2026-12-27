<?php

namespace App\Gallery\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Crm\Models\Contact;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ein Foto, das Gäste nicht sehen. An der Galerie und nicht an der Fassung,
 * damit eine neue Fassung die Auswahl nicht verwirft; Kunde und Studio sehen
 * es weiter.
 */
class PrivateAsset extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    public const CLIENT = 'client';

    public const STUDIO = 'studio';

    protected $fillable = ['gallery_id', 'asset_key', 'set_by', 'contact_id', 'staff_id'];

    public function gallery(): BelongsTo
    {
        return $this->belongsTo(Gallery::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_id');
    }
}

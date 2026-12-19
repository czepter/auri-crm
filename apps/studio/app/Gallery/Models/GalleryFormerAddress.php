<?php

namespace App\Gallery\Models;

use App\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An address a gallery used to have, kept so a link already sent still finds it. */
class GalleryFormerAddress extends Model
{
    use BelongsToTenant;

    protected $fillable = ['gallery_id', 'prefix', 'slug'];

    public function gallery(): BelongsTo
    {
        return $this->belongsTo(Gallery::class);
    }
}

<?php

namespace App\Gallery\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Crm\Models\Contact;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * P-06 (#225). One selection a client made inside one gallery — "Favoriten",
 * "Album", "Für die Eltern", or the unnamed one behind the heart.
 *
 * Owned by a Contact, not by a guest identifier. That is the whole
 * difference from AssetFavorite, which hangs off a string minted in a
 * browser's localStorage and, by its own docblock, "carries no account
 * behind it": under that identity "Eure Auswahl" would show every guest's
 * hearts mixed together. A signed-in client never writes an AssetFavorite;
 * their heart is the unnamed list here.
 *
 * Attached to the gallery rather than to a GalleryVersion — see the
 * migration for why a re-publish must not orphan an evening's work.
 */
class GalleryList extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    public const ALBUM = 'Album';

    protected $fillable = ['gallery_id', 'contact_id', 'name', 'is_album', 'sent_at', 'sent_by_contact_id', 'accepted_at', 'accepted_by_user_id'];

    protected function casts(): array
    {
        return [
            'is_album' => 'boolean',
            'sent_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
        ];
    }

    public function gallery(): BelongsTo
    {
        return $this->belongsTo(Gallery::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'sent_by_contact_id');
    }

    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by_user_id');
    }

    /** AURIC-134: draft, then sent, then accepted. Read from the timestamps, never stored beside them. */
    public function status(): string
    {
        return match (true) {
            $this->accepted_at !== null => 'accepted',
            $this->sent_at !== null => 'sent',
            default => 'draft',
        };
    }

    /** Once the studio has accepted, the couple asks for changes by message. */
    public function isLocked(): bool
    {
        return $this->accepted_at !== null;
    }

    /**
     * The pictures on this list the published gallery still has. A key a
     * re-publish dropped does not count, so the couple, the counter and the
     * studio's task read the same number.
     *
     * @return Collection<int, string>
     */
    public function knownKeys(): Collection
    {
        $known = collect($this->gallery->currentVersion?->assets ?? [])->pluck('key');

        return $this->items->pluck('asset_key')->intersect($known)->values();
    }

    public function pictureCount(): int
    {
        return $this->knownKeys()->count();
    }

    public function items(): HasMany
    {
        return $this->hasMany(GalleryListItem::class)->orderBy('position')->orderBy('id');
    }

    /** The heart: one per client per gallery, made on first use rather than at sign-in. */
    public static function unnamedFor(Gallery $gallery, Contact $contact): self
    {
        return static::query()->firstOrCreate([
            'gallery_id' => $gallery->id,
            'contact_id' => $contact->id,
            'name' => null,
        ]);
    }

    /** The album selection: one per client per gallery, made on first use like the heart. */
    public static function albumFor(Gallery $gallery, Contact $contact): self
    {
        return static::query()->firstOrCreate(
            ['gallery_id' => $gallery->id, 'contact_id' => $contact->id, 'is_album' => true],
            ['name' => self::ALBUM],
        );
    }
}

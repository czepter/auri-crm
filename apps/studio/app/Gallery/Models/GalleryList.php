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
use Illuminate\Support\Facades\DB;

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

    protected $fillable = ['gallery_id', 'contact_id', 'name', 'is_album', 'sent_at', 'sent_by_contact_id', 'accepted_at', 'accepted_by_user_id', 'submitted_note', 'reopened_at'];

    protected function casts(): array
    {
        return [
            'is_album' => 'boolean',
            'sent_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'reopened_at' => 'immutable_datetime',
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

    public function isLocked(): bool
    {
        return $this->sent_at !== null || $this->accepted_at !== null;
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

    /**
     * Deterministic active album list from a preloaded gallery album collection
     * (accepted > sent > latest reopened > earliest id).
     *
     * @param  Collection<int, self>  $lists
     */
    public static function pickActive(Collection $lists): ?self
    {
        if ($lists->isEmpty()) {
            return null;
        }

        $ordered = $lists->sortBy('id')->values();

        return $ordered->first(fn (self $list) => $list->accepted_at !== null)
            ?? $ordered->first(fn (self $list) => $list->sent_at !== null)
            ?? $ordered->filter(fn (self $list) => $list->reopened_at !== null)
                ->sortByDesc(fn (self $list) => [$list->reopened_at->getTimestamp(), -$list->id])
                ->first()
            ?? $ordered->first();
    }

    /** Studio view: deterministic active album list (accepted > sent > reopened > earliest id). */
    public static function activeAlbumFor(Gallery $gallery): ?self
    {
        $lists = static::query()
            ->where('gallery_id', $gallery->id)
            ->where('is_album', true)
            ->orderBy('id')
            ->with('items')
            ->get()
            ->each->setRelation('gallery', $gallery);

        return static::pickActive($lists);
    }

    /**
     * Read-only couple resolution: if any album list on the gallery is locked
     * or was reopened by the studio, both partners see that same list; otherwise
     * a contact's existing legacy row wins without merging, falling back to the
     * gallery's shared album row.
     */
    public static function findAlbumFor(Gallery $gallery, Contact $contact): ?self
    {
        $lists = static::query()
            ->where('gallery_id', $gallery->id)
            ->where('is_album', true)
            ->orderBy('id')
            ->with('items')
            ->get()
            ->each->setRelation('gallery', $gallery);

        if ($lists->isEmpty()) {
            return null;
        }

        return $lists->first(fn (self $list) => $list->accepted_at !== null)
            ?? $lists->first(fn (self $list) => $list->sent_at !== null)
            ?? $lists->filter(fn (self $list) => $list->reopened_at !== null)
                ->sortByDesc(fn (self $list) => [$list->reopened_at->getTimestamp(), -$list->id])
                ->first()
            ?? $lists->firstWhere('contact_id', $contact->id)
            ?? $lists->first();
    }

    /**
     * The couple's album selection: serialized on the Gallery row so parallel
     * first requests create one row without requiring a unique index that would
     * fail on legacy duplicates.
     */
    public static function albumFor(Gallery $gallery, Contact $contact): self
    {
        return DB::transaction(function () use ($gallery, $contact): self {
            Gallery::query()->whereKey($gallery->id)->lockForUpdate()->firstOrFail();

            $existing = static::findAlbumFor($gallery, $contact);
            if ($existing !== null) {
                return $existing;
            }

            $created = static::create([
                'gallery_id' => $gallery->id,
                'contact_id' => $contact->id,
                'is_album' => true,
                'name' => self::ALBUM,
            ]);

            return $created->setRelation('gallery', $gallery)->setRelation('items', collect());
        });
    }
}

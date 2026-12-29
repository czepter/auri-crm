<?php

namespace App\Portal\Http\Controllers;

use App\Gallery\Actions\NotifyStudioOfEngagement;
use App\Gallery\Actions\SendGalleryList;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GalleryListItem;
use App\Gallery\Notifications\AssetFavorited;
use App\Gallery\Support\GalleryVisitor;
use App\Http\Controllers\Controller;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * P-06 (#225). What the couple may do to their own gallery: rename and
 * delete their selections and put a picture on one.
 *
 * These are actions, not a screen. The screen they belong to is the gallery
 * itself (GalleryPasswordController) — one page for both audiences, with the
 * couple's own half below the pictures — because who is looking turned out
 * to be one sentence rather than a routing decision. See GalleryVisitor.
 *
 * The gates are not theirs to change (AURIC-60): only the studio sets the
 * view password and download code, see Gallery::refuseClient().
 *
 * Reachable only by a contact on the gallery's own booking. Not a 403: same
 * rule as everywhere else on this surface.
 */
class GalleryController extends Controller
{
    public function __construct(
        private readonly GalleryVisitor $visitor,
        private readonly NotifyStudioOfEngagement $notifyStudio,
    ) {}

    public function storeList(Request $request, string $gallery): RedirectResponse
    {
        $found = $this->find($gallery);

        GalleryList::create([
            'gallery_id' => $found->id,
            'contact_id' => auth('portal')->id(),
            'name' => $request->validate(['name' => ['required', 'string', 'max:60']])['name'],
        ]);

        return back();
    }

    /** The album keeps its name: it is what the studio's task and counter call it. */
    public function renameList(Request $request, string $gallery, string $list): RedirectResponse
    {
        $found = $this->ownList($this->find($gallery), $list);

        abort_if($found->is_album, 404);

        $found->update($request->validate(['name' => ['required', 'string', 'max:60']]));

        return back();
    }

    /** The unnamed list is the heart; deleting it would be deleting a control, not a list. Same for the album. */
    public function destroyList(string $gallery, string $list): RedirectResponse
    {
        $found = $this->ownList($this->find($gallery), $list);

        abort_if($found->name === null || $found->is_album, 404);

        $found->delete();

        return back();
    }

    /**
     * Add or remove one picture. The unnamed list is addressed by the string
     * "herz" rather than by an id, so the heart works before the row behind
     * it exists. With "on" the picture ends up in that state, so a retry
     * after a lost answer cannot flip it back; without it the call toggles.
     */
    public function toggleItem(Request $request, string $gallery, string $list): RedirectResponse|JsonResponse
    {
        $found = $this->find($gallery);
        $input = $request->validate(['key' => ['required', 'string'], 'on' => ['sometimes', 'boolean']]);
        $key = $input['key'];

        abort_unless($this->hasAsset($found, $key), 404);

        $on = DB::transaction(function () use ($found, $list, $key, $input): bool {
            Gallery::query()->whereKey($found->id)->lockForUpdate()->firstOrFail();

            $target = match ($list) {
                'herz' => GalleryList::unnamedFor($found, auth('portal')->user()),
                'album' => GalleryList::albumFor($found, auth('portal')->user()),
                default => $this->resolveListForWrite($found, $list),
            };

            abort_if($target->isLocked() || ($target->is_album && $found->hasLockedAlbum()), 409);

            $existing = $target->items()->where('asset_key', $key)->first();
            $on = isset($input['on']) ? (bool) $input['on'] : $existing === null;

            if (! $on) {
                $existing?->delete();

                if ($target->name === null) {
                    AssetFavorite::query()->where($this->heartMark($found, $key))->delete();
                }
            } else {
                if ($existing === null) {
                    try {
                        GalleryListItem::create([
                            'gallery_list_id' => $target->id,
                            'asset_key' => $key,
                            'position' => (int) $target->items()->max('position') + 1,
                        ]);
                    } catch (UniqueConstraintViolationException) {
                        // A retry raced its first attempt; the row stands.
                    }
                }

                // The studio's activity, counts and notification read AssetFavorite;
                // the heart is a list item only for the client's own screen.
                if ($target->name === null) {
                    $mark = AssetFavorite::query()->firstOrCreate(
                        $this->heartMark($found, $key),
                        ['contact_id' => $target->contact_id],
                    );

                    if ($mark->wasRecentlyCreated) {
                        ($this->notifyStudio)(new AssetFavorited($found, $mark));
                    }
                }
            }

            return $on;
        });

        return $request->expectsJson() ? response()->json(['on' => $on]) : back();
    }

    public function sendList(Request $request, string $gallery, SendGalleryList $send): RedirectResponse
    {
        $found = $this->find($gallery);
        $validated = $request->validate([
            'submitted_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $send(
            GalleryList::albumFor($found, auth('portal')->user()),
            auth('portal')->user(),
            $validated['submitted_note'] ?? null,
        );

        return back();
    }

    /**
     * One mark per client, not per device: the heart follows the contact, so
     * the identifier cannot be the session's.
     *
     * @return array<string, mixed>
     */
    private function heartMark(Gallery $gallery, string $key): array
    {
        return [
            'gallery_version_id' => $gallery->currentVersion->id,
            'asset_key' => $key,
            'guest_identifier' => 'client-'.auth('portal')->id(),
        ];
    }

    private function hasAsset(Gallery $gallery, string $key): bool
    {
        return collect($gallery->currentVersion?->assets ?? [])
            ->contains(fn (array $asset) => $asset['key'] === $key);
    }

    private function ownList(Gallery $gallery, string $list): GalleryList
    {
        $found = $this->visitor->lists($gallery)->firstWhere('public_id', $list);

        abort_if($found === null, 404);

        return $found;
    }

    private function resolveListForWrite(Gallery $gallery, string $list): GalleryList
    {
        $found = $this->visitor->lists($gallery)->firstWhere('public_id', $list);
        if ($found !== null) {
            return $found;
        }

        $legacyAlbum = GalleryList::query()
            ->where('gallery_id', $gallery->id)
            ->where('public_id', $list)
            ->where('is_album', true)
            ->first();

        abort_if($legacyAlbum === null, 404);

        return $legacyAlbum;
    }

    /**
     * A gallery this visitor is the client of, or a 404. One question, asked
     * the same way everywhere — see GalleryVisitor.
     */
    private function find(string $gallery): Gallery
    {
        $found = Gallery::query()->where('public_id', $gallery)->firstOrFail();

        abort_unless($this->visitor->isClient($found), 404);
        abort_if($found->isWithdrawn() || $found->isExpired(), 404);
        abort_if($found->view_mode === 'locked', 403);

        return $found;
    }
}

<?php

namespace App\Gallery\Http\Controllers;

use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\AssetHide;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GallerySet;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Models\GalleryView;
use App\Gallery\Models\PrivateAsset;
use App\Gallery\Support\GalleryAccessSession;
use App\Gallery\Support\GalleryDesign;
use App\Gallery\Support\GalleryDownloadGate;
use App\Gallery\Support\GallerySecretGate;
use App\Gallery\Support\GalleryVisitor;
use App\Http\Controllers\Controller;
use App\Media\Enums\ZipBuildSize;
use App\Portal\Support\PortalSettings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The gallery, gate and grid on one screen — P-08 (#227), mockups
 * galerie-gate.html and galerie.html.
 *
 * It was two pages before, and the second one led nowhere: after the password
 * this screen said "Bilderübersicht noch nicht verfügbar" while the real grid
 * sat on the Astro host that nothing linked to and that the api surface could
 * not gate at all (EnsureUngatedGallery). One page ends both problems — the
 * cover a visitor lands on is the cover they scroll past into the pictures,
 * and the pictures are served by the surface that holds the claim.
 *
 * Its own GET renders locked-or-unlocked itself rather than being wrapped by
 * EnsureGalleryGate, which would have nowhere to redirect a failing request
 * but here, forever.
 *
 * One screen, two audiences. The couple it belongs to and the eighty people
 * they sent the link to see the same photographs; below them the couple also
 * see the link they hand out, the gates in front of it, their own selections
 * and what their guests did. That was a second screen at /eure-auswahl until
 * it turned out the answer to "who is looking?" is one sentence, not a
 * routing decision — see GalleryVisitor.
 */
class GalleryPasswordController extends Controller
{
    public function __construct(private readonly GalleryVisitor $visitor) {}

    public function show(Request $request, Gallery $gallery, GalleryAccessSession $claims): Response
    {
        // G-14: withdrawn closes this entry point too — it is the one this
        // whole screen exists behind, so a link that still resolves the
        // model must not still resolve the gate.
        abort_if($gallery->isWithdrawn(), 404);

        $unlocked = $claims->viewGranted($gallery);
        $version = $unlocked ? $gallery->currentVersion : null;

        if ($unlocked) {
            $this->countView($request, $gallery);
        }

        // "So sehen es Gäste": der Kunde sieht serverseitig, was ein Gast sieht.
        $preview = $this->visitor->isClient($gallery) && $request->query('vorschau') === 'gaeste';
        $isClient = $this->visitor->isClient($gallery) && ! $preview;
        $contact = $isClient ? $this->visitor->client($gallery) : null;
        $privateKeys = $isClient && $version !== null
            ? PrivateAsset::query()->where('gallery_id', $gallery->id)->pluck('asset_key')
            : collect();
        $guestKeys = $isClient && $version !== null ? collect($version->assetsFor(false))->pluck('key') : null;

        $hiddenKeys = $contact === null || $version === null ? collect() : AssetHide::query()
            ->where('gallery_id', $gallery->id)
            ->where('contact_id', $contact->id)
            ->pluck('asset_key');

        $set = $this->requestedSet($request, $gallery, $isClient);
        $visible = collect($version?->assetsFor($isClient) ?? [])
            ->when($set !== null, fn ($assets) => $assets->where('set', $set->name))
            ->when($gallery->view_mode === 'locked', fn ($assets) => collect());

        $unbilled = $isClient ? GalleryDownloadGate::unbilled($gallery) : null;
        // The invoice page sits behind portal.capability:payment_status; a link
        // there with the switch off is a 404.
        $payUrl = $isClient && app(PortalSettings::class)->paymentStatusEnabled($contact) ? GalleryDownloadGate::payUrl($gallery) : null;

        return Inertia::render('Gallery/Show', [
            'gallery' => [
                'id' => $gallery->public_id,
                'title' => $gallery->title,
                'date' => $gallery->shoot?->date?->format('Y-m-d'),
                'venue' => $gallery->shoot?->venue(),
                'expiresAt' => $gallery->expires_at?->toIso8601String(),
                'url' => $gallery->publicUrl(),
            ],
            // The portal shell (header, tabbar) stands on the couple's view
            // only; a guest on a forwarded link has no booking to go back to.
            'project' => $isClient ? ['id' => $gallery->case->public_id, 'name' => $gallery->case->name] : null,
            'unlocked' => $unlocked,
            'preview' => $preview,
            'design' => GalleryDesign::resolve($version?->design ?? $gallery->design),
            'coverImage' => $gallery->coverFor($version?->coverKeyFor($isClient)),
            // A button for something the gallery does not offer is a 403 with
            // extra steps — the routes already refuse it (gallery.feature:),
            // this is so the screen never draws it.
            'offers' => [
                'downloads' => GalleryDownloadGate::allows($gallery) && $visible->isNotEmpty(),
                'original' => GalleryDownloadGate::allowsSize($gallery, ZipBuildSize::Original),
                'lists' => $gallery->allows('favorites', $isClient),
                'comments' => $gallery->allows('comments', $isClient),
                'hide' => $gallery->allows('hide', $isClient),
                'share' => $gallery->allows('share', $isClient),
            ],
            'intro' => $gallery->intro_enabled,
            'locked' => $gallery->view_mode === 'locked',
            'downloadAfterPayment' => $gallery->download_rule === 'after_payment' && ! GalleryDownloadGate::allows($gallery),
            'payUrl' => $payUrl,
            // AURIC-122: what the banner above the grid names; null whenever
            // there is no invoice to link to.
            'openInvoice' => $payUrl === null ? null : [
                'amount' => (int) GalleryDownloadGate::invoiceToPay($gallery)->installments->sum(fn ($row) => $row->remaining()),
                'url' => $payUrl,
            ],
            'unbilled' => $unbilled === null ? null : ['amount' => $unbilled->remaining(), 'dueOn' => $unbilled->due_on->format('Y-m-d')],
            // AURIC-137: ob es hinter der Anmeldung mehr gibt, nie wie viel. Auch
            // ein leeres Set zählt, sonst verriete „Die Bilder folgen“ den Inhalt.
            'signinUrl' => ! $isClient && $version !== null && $gallery->view_mode !== 'locked'
                && $gallery->sets()->where('access', '!=', GallerySet::GUESTS)->exists() ? $gallery->signinUrl() : null,
            'setName' => $set?->name,
            'shareUrl' => $gallery->publicUrl().($set?->isForGuests() ? '?set='.$set->public_id : ''),
            // Null while locked, and null for a gallery nobody has published
            // yet — an unlocked gate over an empty gallery is a real state,
            // not an error, so the screen says so rather than 404ing a link
            // the studio has already sent out.
            'assets' => $version === null ? null : $this->assets($version, $visible->reject(fn ($asset) => $hiddenKeys->contains($asset['key'])), $privateKeys),
            'hiddenAssets' => $version === null ? [] : $this->assets($version, $visible->filter(fn ($asset) => $hiddenKeys->contains($asset['key'])), $privateKeys),
            // P-06 (#225): on the tile, a list menu replaces the single
            // heart as soon as a client is signed in. A guest keeps the
            // heart — which is the same thing, a list without a name.
            'lists' => $isClient ? $this->lists($gallery, $version) : null,
            'album' => $isClient && $gallery->allows('favorites', true) ? $this->album($gallery) : null,
            // G-02 (#230): the filter bar counts a guest's hearts, which are
            // AssetFavorite rows on this session rather than a list of their
            // own. Null for a client — theirs is the unnamed list above.
            'favorited' => $isClient || $version === null ? null : AssetFavorite::query()
                ->where('gallery_version_id', $version->id)
                ->where('guest_identifier', $this->visitor->guestId())
                ->whereIn('asset_key', array_column($version->assetsFor(false), 'key'))
                ->pluck('asset_key')
                ->all(),
            // Everything below belongs to the couple alone. Absent for a
            // guest rather than rendered empty: a guest has no link of their
            // own to share. The gate values are shown, never changed here
            // (AURIC-60).
            'gates' => $isClient ? [
                'viewPassword' => $gallery->view_password,
                'downloadPin' => $gallery->download_pin,
                'emailVerification' => $gallery->requiresVerifiedEmail(),
            ] : null,
            'guests' => $isClient && $version !== null ? [
                'views' => (int) $gallery->view_count,
                'visible' => $guestKeys->count(),
                'total' => count($version->assetsFor(true)),
                'marks' => AssetFavorite::query()->where('gallery_version_id', $version->id)->whereIn('asset_key', $guestKeys)->count(),
                'comments' => AssetComment::query()->where('gallery_version_id', $version->id)->whereIn('asset_key', $guestKeys)->count(),
            ] : null,
        ]);
    }

    /**
     * $gallery arrives as the raw slug-or-public_id, not an implicit-bound model:
     * route-model binding 404s before this method ever runs, and a plain 404
     * here would tell a guest guessing passwords "that id doesn't exist" —
     * exactly the enumeration G-07 closes. Resolving it by hand instead lets
     * a nonexistent gallery fall through the same uniform-failure path as a
     * wrong password on a real one — GallerySecretGate counts and refuses a
     * missing gallery exactly like a wrong guess against a real one.
     */
    public function store(Request $request, string $gallery, GalleryAccessSession $claims, GallerySecretGate $gate): RedirectResponse
    {
        $model = Gallery::findByReference($gallery);

        // G-07/G-14: a withdrawn gallery must be indistinguishable from one
        // that never existed here — unlike show(), this is the uniform-
        // failure path, and a distinct 404 would let a garbage password
        // enumerate withdrawn ids. Falling through with $model nulled reuses
        // the exact same "nonexistent" branch below rather than a second one
        // that could drift from it.
        if ($model?->isWithdrawn()) {
            $model = null;
        }

        $requiresPassword = $model === null || $model->requiresViewPassword();

        if ($requiresPassword) {
            $validated = $request->validate(['password' => ['required', 'string']]);

            $granted = $gate->attempt($request->ip(), $gallery, $model === null ? null : $model->checkViewPassword(...), trim($validated['password']));

            if (! $granted || $model === null) {
                return back()->withErrors(['password' => __('gallery.password_wrong')]);
            }
        }

        $claims->grant($model, GalleryAccessSession::VIEW, $model->view_password_version);

        return redirect("/galerien/{$model->public_id}");
    }

    /** Der Link zu einem Set trägt dessen public_id; ein Set, das diese Zielgruppe nicht sieht, gibt es nicht. */
    private function requestedSet(Request $request, Gallery $gallery, bool $isClient): ?GallerySet
    {
        $id = $request->query('set');

        if (! is_string($id)) {
            return null;
        }

        $set = $gallery->sets()->where('public_id', $id)->first();
        abort_if($set === null || (! $isClient && ! $set->isForGuests()), 404);

        return $set;
    }

    /**
     * The client's own selections, with enough of each to show a strip. Keys
     * the current version no longer has are left out rather than rendered as
     * broken pictures — a re-publish that dropped one shortens the list, it
     * does not break it.
     */
    private function lists(Gallery $gallery, ?GalleryVersion $version): array
    {
        return $this->withAlbum($gallery)->map(function (GalleryList $list) use ($gallery, $version) {
            $keys = $list->knownKeys();

            return [
                // The heart answers to "herz" and the album to "album" rather
                // than to their own ids, so the tile menu works before the
                // row behind either exists.
                'id' => $list->name === null ? 'herz' : ($list->is_album ? 'album' : $list->public_id),
                'listId' => $list->public_id ?? 'album',
                'name' => $list->name,
                'keys' => $keys->all(),
                'covers' => $version === null ? [] : $keys->take(8)
                    ->map(fn (string $key) => "/galerie-bilder/{$version->public_id}/{$key}")
                    ->values()->all(),
                'changedAt' => $list->updated_at?->toIso8601String(),
                'locked' => $list->isLocked(),
                // AURIC-135's single view finds the album by this field.
                'limit' => $list->is_album ? $gallery->album_limit : null,
            ];
        })->all();
    }

    /**
     * AURIC-134: the album selection and its counter, for the grid and the
     * single view alike. count is the server's, so two devices read the same
     * number; limit is null on a gallery without a package value, and then
     * the screen shows the count alone.
     *
     * @return array<string, mixed>
     */
    private function album(Gallery $gallery): array
    {
        $album = $this->withAlbum($gallery)->firstWhere('is_album', true);

        return [
            'count' => $album->pictureCount(),
            'limit' => $gallery->album_limit,
            'status' => $album->status(),
            'sentAt' => $album->sent_at?->toIso8601String(),
            'acceptedAt' => $album->accepted_at?->toIso8601String(),
        ];
    }

    /**
     * The client's lists with the album in second place, unsaved until the
     * first picture lands on it, so a page view writes nothing.
     *
     * @return Collection<int, GalleryList>
     */
    private function withAlbum(Gallery $gallery): Collection
    {
        $lists = $this->visitor->lists($gallery)->each->setRelation('gallery', $gallery);

        if ($lists->contains('is_album', true)) {
            return $lists;
        }

        $album = new GalleryList(['gallery_id' => $gallery->id, 'name' => GalleryList::ALBUM, 'is_album' => true]);
        $album->setRelation('gallery', $gallery)->setRelation('items', collect());

        return $lists->splice(0, $lists->isNotEmpty() && $lists->first()->name === null ? 1 : 0)
            ->push($album)
            ->concat($lists)
            ->values();
    }

    /**
     * C-21 (#256): "Aufgerufen", as a row rather than a counter.
     *
     * Once per visitor per day, which is the folding DownloadEvent already
     * uses: a couple showing their parents the pictures on a laptop is one
     * visit, not forty. The unique index enforces it, so two tabs opening at
     * once cannot write two rows — the second collides and is swallowed here
     * rather than becoming a 500 in front of a guest.
     *
     * galleries.view_count stays and keeps being incremented: it is what the
     * couple's own screen shows, and it counts what happened before this
     * table existed.
     */
    private function countView(Request $request, Gallery $gallery): void
    {
        $seen = "gallery_viewed.{$gallery->public_id}";

        if (! $request->session()->has($seen)) {
            $request->session()->put($seen, true);
            $gallery->increment('view_count');
        }

        try {
            GalleryView::query()->insertOrIgnore([
                'tenant_id' => config('tenancy.tenant_id'),
                'gallery_id' => $gallery->id,
                'contact_id' => $this->visitor->client($gallery)?->id,
                'visitor_identifier' => $this->visitor->guestId(),
                'viewed_on' => now()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two tabs on the same second. The row exists, which is the whole
            // point of the write.
        }
    }

    /**
     * The published version's asset list, each pointing at this surface's own
     * image route rather than the api surface's — the claim that unlocked
     * this page lives in this session, and an <img> on another host would not
     * carry it.
     */
    private function assets(GalleryVersion $version, Collection $assets, Collection $private): array
    {
        return $assets
            ->map(fn (array $asset) => [
                'key' => $asset['key'],
                'private' => $private->contains($asset['key']),
                'width' => $asset['width'] ?? null,
                'height' => $asset['height'] ?? null,
                'src' => "/galerie-bilder/{$version->public_id}/{$asset['key']}",
            ])
            ->values()
            ->all();
    }
}

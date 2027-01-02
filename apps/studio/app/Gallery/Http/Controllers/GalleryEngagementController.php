<?php

namespace App\Gallery\Http\Controllers;

use App\Gallery\Actions\ConsumeGalleryEmailVerification;
use App\Gallery\Actions\NotifyStudioOfEngagement;
use App\Gallery\Actions\RequestGalleryEmailVerification;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Gallery\Notifications\AssetCommented;
use App\Gallery\Notifications\AssetFavorited;
use App\Gallery\Support\GalleryAccessSession;
use App\Gallery\Support\GalleryVisitor;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * G-09's heart and G-12's comment rail, on the surface that serves the
 * pictures (P-08, #227).
 *
 * The api surface keeps its own pair for apps/gallery, which renders from
 * another origin: no session reaches it, so a guest's identity there has to
 * be a string the browser minted into localStorage — see
 * AssetFavoriteController's own doc comment for why. Same-origin, that whole
 * argument goes away, so this one asks GalleryVisitor, which reads the
 * portal session the request already carries — the same session the view
 * gate's claim lives in.
 *
 * Both write the same AssetFavorite and AssetComment rows, so a gallery
 * opened either way counts the same in P-06's "Eure Gäste".
 *
 * Everything here sits behind `gallery.gate:view`: somebody who has not got
 * past the front door has nothing to favourite.
 */
class GalleryEngagementController extends Controller
{
    public function __construct(
        private readonly NotifyStudioOfEngagement $notifyStudio,
        private readonly GalleryVisitor $visitor,
        private readonly GalleryAccessSession $claims,
    ) {}

    /** This visitor's own hearts on the published version, plus every comment on it. */
    public function index(Request $request, Gallery $gallery): JsonResponse
    {
        abort_if($gallery->view_mode === 'locked', 403);

        $version = $gallery->currentVersion;

        abort_if($version === null, 404);

        $keys = collect($version->assetsFor($this->visitor->isClient($gallery)))->pluck('key');

        return response()->json([
            'favorited' => AssetFavorite::query()
                ->where('gallery_version_id', $version->id)
                ->whereIn('asset_key', $keys)
                ->where('guest_identifier', $this->visitor->guestId())
                ->pluck('asset_key')
                ->values(),
            'comments' => AssetComment::query()
                ->where('gallery_version_id', $version->id)
                ->whereIn('asset_key', $keys)
                ->with('contact')
                ->orderBy('created_at')
                ->get()
                ->map($this->row(...))
                ->values(),
        ])->header('Cache-Control', 'no-store');
    }

    public function toggleFavorite(Request $request, Gallery $gallery): JsonResponse
    {
        abort_if($gallery->view_mode === 'locked', 403);
        $this->abortUnlessEmailConfirmed($gallery);
        $version = $this->versionWithAsset($gallery, $key = $this->assetKey($request));
        $guestId = $this->visitor->guestId();

        $existing = AssetFavorite::query()
            ->where('gallery_version_id', $version->id)
            ->where('asset_key', $key)
            ->where('guest_identifier', $guestId)
            ->first();

        if ($existing !== null) {
            $existing->delete();

            // Removing one is not news: the studio hears when a couple marks
            // a picture, not when they change their mind — same rule the api
            // surface's own toggle followed.
            return response()->json(['favorited' => false]);
        }

        try {
            $favorite = AssetFavorite::create([
                'gallery_version_id' => $version->id,
                'asset_key' => $key,
                'guest_identifier' => $guestId,
                'contact_id' => $this->visitor->client($gallery)?->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two clicks racing each other. The index is what decides, and
            // the answer either way is that the picture is marked.
            return response()->json(['favorited' => true]);
        }

        ($this->notifyStudio)(new AssetFavorited($gallery, $favorite));

        return response()->json(['favorited' => true]);
    }

    public function storeComment(Request $request, Gallery $gallery): JsonResponse
    {
        abort_if($gallery->view_mode === 'locked', 403);
        $this->abortUnlessEmailConfirmed($gallery);
        $version = $this->versionWithAsset($gallery, $key = $this->assetKey($request));
        $client = $this->visitor->client($gallery);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
            ...($client === null ? ['name' => ['required', 'string', 'max:120']] : []),
        ]);

        $comment = AssetComment::create([
            'gallery_version_id' => $version->id,
            'asset_key' => $key,
            'guest_identifier' => $this->visitor->guestId(),
            'author_name' => $client === null ? trim($validated['name']) : null,
            'contact_id' => $client?->id,
            'body' => $validated['body'],
        ]);

        ($this->notifyStudio)(new AssetCommented($gallery, $comment));

        // The exact shape index() returns, so the rail can append it without
        // a reload — a row that came back missing its author rendered as a
        // nameless comment until the next fetch.
        return response()->json(['comment' => $this->row($comment)], 201);
    }

    public function requestEmail(
        Request $request,
        Gallery $gallery,
        RequestGalleryEmailVerification $issue,
    ): JsonResponse|RedirectResponse {
        abort_if($gallery->view_mode === 'locked', 403);
        abort_unless($gallery->allows('favorites', false) || $gallery->allows('comments', false), 403);

        $validated = $request->validate(['email' => ['required', 'email', 'max:255']]);

        if (! $gallery->requiresVerifiedEmail()) {
            return $request->expectsJson()
                ? response()->json(['sent' => true])
                : back()->with('status', __('gallery.email_link_sent'));
        }

        $ipKey = 'gallery-email-ip:'.($request->ip() ?? 'unknown');
        $galleryKey = 'gallery-email-gallery:'.$gallery->public_id;

        if (! RateLimiter::tooManyAttempts($ipKey, 10) && ! RateLimiter::tooManyAttempts($galleryKey, 30)) {
            RateLimiter::hit($ipKey, 300);
            RateLimiter::hit($galleryKey, 300);
            $issue($gallery, $validated['email'], "/galerien/{$gallery->public_id}/gast/email");
        }

        return $request->expectsJson()
            ? response()->json(['sent' => true])
            : back()->with('status', __('gallery.email_link_sent'));
    }

    public function verifyEmail(
        Gallery $gallery,
        string $token,
        ConsumeGalleryEmailVerification $consume,
    ): RedirectResponse {
        abort_if($gallery->view_mode === 'locked', 403);
        abort_unless($gallery->allows('favorites', false) || $gallery->allows('comments', false), 403);

        $email = $consume($gallery, $token, deriveName: false);

        if ($email === null) {
            return redirect("/galerien/{$gallery->public_id}")->with('status', __('gallery.email_link_dead'));
        }

        $this->claims->grant($gallery, GalleryAccessSession::EMAIL, $gallery->email_verification_version, ['email' => $email]);

        return redirect("/galerien/{$gallery->public_id}");
    }

    private function abortUnlessEmailConfirmed(Gallery $gallery): void
    {
        if (! $gallery->requiresVerifiedEmail() || $this->visitor->client($gallery) !== null) {
            return;
        }

        abort_unless(
            $this->claims->has($gallery, GalleryAccessSession::EMAIL, $gallery->email_verification_version),
            403,
        );
    }

    /** @return array<string, mixed> */
    private function row(AssetComment $comment): array
    {
        return [
            'key' => $comment->asset_key,
            'body' => $comment->body,
            // G-01 (#229): a client writes under their own name, a guest under
            // the name they gave (or "Gast" for historical rows).
            'author' => $comment->user_id !== null
                ? StudioSettings::current()->display_name
                : ($comment->contact?->name ?? $comment->author_name ?? __('gallery.guest')),
            'own' => $comment->user_id === null && (
                $comment->contact_id !== null
                    ? $comment->contact_id === auth('portal')->id()
                    : $comment->guest_identifier === $this->visitor->guestId()
            ),
            'studio' => $comment->user_id !== null,
            'createdAt' => $comment->created_at->toIso8601String(),
        ];
    }

    private function assetKey(Request $request): string
    {
        return $request->validate(['key' => ['required', 'string']])['key'];
    }

    /** $key must be in the published version's own assets — same rule GalleryImageController follows. */
    private function versionWithAsset(Gallery $gallery, string $key)
    {
        $version = $gallery->currentVersion;

        abort_if($version === null, 404);
        abort_unless(
            $version->sees($key, $this->visitor->isClient($gallery)),
            404,
        );

        return $version;
    }
}

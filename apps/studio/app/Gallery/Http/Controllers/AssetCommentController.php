<?php

namespace App\Gallery\Http\Controllers;

use App\Gallery\Actions\NotifyStudioOfEngagement;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Notifications\AssetCommented;
use App\Gallery\Support\IdentifiesGalleryGuest;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * G-12: the lightbox's comment rail (mockup 10, `.cmts`/`.lbwrite`) — same
 * guest identity as G-09's AssetFavoriteController, and the same reason: no
 * account behind guest_id, none of G-06's three gate claims reach the api
 * surface's route group, and a cookie minted by this app would be cross-site
 * from apps/gallery's own origin. See AssetFavoriteController's own doc
 * comment for the full argument; apps/gallery/src/lib/comments.ts is the
 * client side of the same call.
 *
 * $key must appear in the version's own assets array, same rule as
 * AssetFavoriteController's and GalleryImageController's.
 */
class AssetCommentController extends Controller
{
    use IdentifiesGalleryGuest;

    public function __construct(private readonly NotifyStudioOfEngagement $notifyStudio) {}

    /** Every comment left on one asset within one version, oldest first. */
    public function index(Request $request, GalleryVersion $galleryVersion): JsonResponse
    {
        abort_if($galleryVersion->gallery->view_mode === 'locked', 403);

        $rawKey = $request->query('asset_key');
        $key = is_string($rawKey) ? $rawKey : '';
        $gateOn = $galleryVersion->gallery->requiresVerifiedEmail();
        $identifier = $gateOn || $this->hasGuestPass($request)
            ? $this->guest($request, $galleryVersion)?->identifier
            : $this->anonymousIdentifier($request, $galleryVersion);

        // Namen für alle Absender dieses Bildes auf einmal, statt je Zeile
        // nachzuschlagen. Die Adresse bleibt hier: sichtbar ist der Name.
        $names = GalleryGuest::query()
            ->where('gallery_id', $galleryVersion->gallery_id)
            ->pluck('name', 'identifier');

        $known = $key !== '' && $galleryVersion->sees($key, false);

        $comments = $known
            ? AssetComment::query()
                ->where('gallery_version_id', $galleryVersion->id)
                ->where('asset_key', $key)
                ->orderBy('created_at')
                ->get()
                ->map(fn (AssetComment $comment) => [
                    'body' => $comment->body,
                    'author' => $comment->user_id !== null
                        ? StudioSettings::current()->display_name
                        : ($comment->author_name ?? $names[$comment->guest_identifier] ?? null),
                    'own' => $comment->user_id === null && $identifier !== null && $comment->guest_identifier === $identifier,
                    'studio' => $comment->user_id !== null,
                    'created_at' => $comment->created_at->toIso8601String(),
                ])
            : collect();

        return response()->json(['comments' => $comments->values()]);
    }

    public function store(Request $request, GalleryVersion $galleryVersion): JsonResponse
    {
        abort_if($galleryVersion->gallery->view_mode === 'locked', 403);

        $gateOn = $galleryVersion->gallery->requiresVerifiedEmail();
        $me = null;

        if ($gateOn || $this->hasGuestPass($request)) {
            $me = $this->guest($request, $galleryVersion);
            abort_if($me === null, 403);
        }

        $validated = $request->validate([
            'asset_key' => ['required', 'string'],
            'body' => ['required', 'string', 'max:2000'],
            'guest_pass' => ['nullable', 'string', 'max:512'],
            'guest_id' => ['nullable', 'string', 'max:64'],
            'name' => ['nullable', 'string', 'max:120'],
        ]);

        if ($me !== null) {
            $needsName = trim((string) ($me->name ?? '')) === '';
            $providedName = trim((string) ($validated['name'] ?? ''));

            if ($needsName && $providedName === '') {
                throw ValidationException::withMessages([
                    'name' => [__('validation.required', ['attribute' => 'name'])],
                ]);
            }

            $identifier = $me->identifier;
            $authorName = $providedName !== '' ? $providedName : (string) $me->name;
            if ($needsName) {
                $me->update(['name' => $authorName]);
            }
        } else {
            $rawGuestId = trim((string) ($validated['guest_id'] ?? ''));
            $authorName = trim((string) ($validated['name'] ?? ''));
            $errors = [];

            if ($rawGuestId === '') {
                $errors['guest_id'] = [__('validation.required', ['attribute' => 'guest_id'])];
            }
            if ($authorName === '') {
                $errors['name'] = [__('validation.required', ['attribute' => 'name'])];
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $identifier = GalleryGuest::anonymousIdentifierFor($galleryVersion->gallery, $rawGuestId);
        }

        abort_unless($galleryVersion->sees($validated['asset_key'], false), 404);

        $comment = AssetComment::create([
            'gallery_version_id' => $galleryVersion->id,
            'asset_key' => $validated['asset_key'],
            'guest_identifier' => $identifier,
            'author_name' => $authorName,
            'body' => $validated['body'],
        ]);

        ($this->notifyStudio)(new AssetCommented($galleryVersion->gallery, $comment));

        return response()->json([
            'comment' => [
                'body' => $comment->body,
                'author' => $authorName,
                'own' => true,
                'studio' => false,
                'created_at' => $comment->created_at->toIso8601String(),
            ],
        ], 201);
    }
}

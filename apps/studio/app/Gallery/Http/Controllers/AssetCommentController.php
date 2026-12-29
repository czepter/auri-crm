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
        $key = (string) $request->query('asset_key', '');
        $gateOn = $galleryVersion->gallery->requiresVerifiedEmail();
        $identifier = $gateOn || $this->hasGuestPass($request)
            ? $this->guest($request, $galleryVersion)?->identifier
            : $this->guestId($request);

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
                    'own' => $identifier !== null && $comment->guest_identifier === $identifier,
                    'created_at' => $comment->created_at->toIso8601String(),
                ])
            : collect();

        return response()->json(['comments' => $comments->values()]);
    }

    public function store(Request $request, GalleryVersion $galleryVersion): JsonResponse
    {
        $gateOn = $galleryVersion->gallery->requiresVerifiedEmail();

        if ($gateOn || $this->hasGuestPass($request)) {
            $me = $this->guest($request, $galleryVersion);
            abort_if($me === null, 403);

            $needsName = trim((string) ($me->name ?? '')) === '';
            $validated = $needsName
                ? $request->validate([
                    'asset_key' => ['required', 'string'],
                    'body' => ['required', 'string', 'max:2000'],
                    'name' => ['required', 'string', 'max:120'],
                ])
                : $request->validate([
                    'asset_key' => ['required', 'string'],
                    'body' => ['required', 'string', 'max:2000'],
                    'name' => ['nullable', 'string', 'max:120'],
                ]);

            $identifier = $me->identifier;
            $authorName = filled($validated['name'] ?? null) ? trim($validated['name']) : (string) $me->name;
            if ($needsName) {
                $me->update(['name' => $authorName]);
            }
        } else {
            $validated = $request->validate([
                'asset_key' => ['required', 'string'],
                'body' => ['required', 'string', 'max:2000'],
                'guest_id' => ['required', 'string', 'max:64'],
                'name' => ['required', 'string', 'max:120'],
            ]);

            $identifier = trim($validated['guest_id']);
            $authorName = trim($validated['name']);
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
                'created_at' => $comment->created_at->toIso8601String(),
            ],
        ], 201);
    }
}

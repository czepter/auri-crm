<?php

use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GallerySet;
use App\Gallery\Support\GalleryPreviewPass;
use App\Media\Models\Asset;
use App\Models\User;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->staff = User::factory()->withMfa()->create();
    $this->actingAs($this->staff, 'staff');
    $this->gallery = Gallery::factory()->create();
});

it('mints a single-use studio handoff for the head button as json that cannot be reused or passed in query string', function () {
    $url = $this->postJson("/galerien/{$this->gallery->public_id}/vorschau")
        ->assertOk()
        ->json('url');

    expect($url)->toStartWith($this->gallery->publicUrl().'?preview=studio-once.');

    $handoff = explode('preview=', $url)[1];
    $pass = app(GalleryPreviewPass::class);

    // Handoff tokens are never valid directly in ?preview= on read/image routes.
    expect($pass->opens($this->gallery, $handoff))->toBeFalse();

    $studioPass = $pass->redeemStudioHandoff($this->gallery, $handoff);
    expect($studioPass)->not->toBeNull()
        ->and($pass->opensStudio($this->gallery, $studioPass))->toBeTrue()
        // Studio session passes also never work in ?preview= query strings.
        ->and($pass->opens($this->gallery, $studioPass))->toBeFalse()
        // Reusing or forwarding the handoff fails on second attempt.
        ->and($pass->redeemStudioHandoff($this->gallery, $handoff))->toBeNull();
});

it('refuses preview routes for a role without manageMedia/publish', function () {
    $this->actingAs(User::factory()->withMfa()->create(['role' => StaffRole::Contributor]), 'staff');

    $this->post("/galerien/{$this->gallery->public_id}/vorschau")->assertForbidden();
    $this->post("/galerien/{$this->gallery->public_id}/vorschau-link")->assertForbidden();
});

it('refuses both preview routes for an external gallery, leaving the pass untouched', function () {
    $gallery = Gallery::factory()->create(['is_external' => true, 'external_url' => 'https://legacy.example/g/1']);
    $version = $gallery->fresh()->preview_pass_version;

    $this->postJson("/galerien/{$gallery->public_id}/vorschau")->assertUnprocessable()->assertJsonValidationErrors('gallery');
    $this->postJson("/galerien/{$gallery->public_id}/vorschau-link")->assertUnprocessable()->assertJsonValidationErrors('gallery');
    $this->post("/galerien/{$gallery->public_id}/vorschau")->assertSessionHasErrors('gallery');

    expect($gallery->fresh()->preview_pass_version)->toBe($version);

    $this->actingAs(User::factory()->withMfa()->create(['role' => StaffRole::Contributor]), 'staff');

    $this->postJson("/galerien/{$gallery->public_id}/vorschau")->assertForbidden();
    $this->postJson("/galerien/{$gallery->public_id}/vorschau-link")->assertForbidden();
});

// R31: one shared counter is the whole of what revoking a link means — a
// fresh link kills every pass minted before it, the short button pass
// included if one happened to still be open.
it('revokes every earlier preview pass when a new link is generated', function () {
    $buttonUrl = $this->postJson("/galerien/{$this->gallery->public_id}/vorschau")->json('url');
    $buttonHandoff = explode('preview=', $buttonUrl)[1];
    $studioPass = app(GalleryPreviewPass::class)->redeemStudioHandoff($this->gallery, $buttonHandoff);

    $secondUrl = $this->postJson("/galerien/{$this->gallery->public_id}/vorschau")->json('url');
    $unredeemedHandoff = explode('preview=', $secondUrl)[1];

    $this->postJson("/galerien/{$this->gallery->public_id}/vorschau-link")->assertOk();

    $fresh = $this->gallery->fresh();
    expect(app(GalleryPreviewPass::class)->opensStudio($fresh, $studioPass))->toBeFalse()
        ->and(app(GalleryPreviewPass::class)->redeemStudioHandoff($fresh, $unredeemedHandoff))->toBeNull();
});

it('serves draft image bytes to a request carrying a valid preview pass', function () {
    useSurface(Surface::API);
    Storage::fake('media');
    $set = GallerySet::where('gallery_id', $this->gallery->id)->first();
    $asset = Asset::factory()->create(['gallery_id' => $this->gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g1/a.jpg']);
    $image = imagecreatetruecolor(200, 100);
    ob_start();
    imagejpeg($image);
    Storage::disk('media')->put($asset->key, ob_get_clean());

    $token = app(GalleryPreviewPass::class)->issue($this->gallery, GalleryPreviewPass::BUTTON_MINUTES);

    $this->get("/api/galleries/{$this->gallery->public_id}/entwurf-bilder/{$asset->key}?w=400&fmt=jpeg&preview=".urlencode($token))
        ->assertOk();
});

it('refuses draft image bytes without a valid preview pass', function () {
    useSurface(Surface::API);
    Storage::fake('media');
    $set = GallerySet::where('gallery_id', $this->gallery->id)->first();
    $asset = Asset::factory()->create(['gallery_id' => $this->gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g1/a.jpg']);
    Storage::disk('media')->put($asset->key, 'irrelevant');

    $this->get("/api/galleries/{$this->gallery->public_id}/entwurf-bilder/{$asset->key}?w=400&fmt=jpeg")
        ->assertNotFound();
});

it('refuses another gallery\'s asset on the draft image route, even with a valid pass for this one', function () {
    useSurface(Surface::API);
    Storage::fake('media');
    $foreign = Asset::factory()->create(['key' => 'galleries/other/a.jpg']);
    Storage::disk('media')->put($foreign->key, 'irrelevant');

    $token = app(GalleryPreviewPass::class)->issue($this->gallery, GalleryPreviewPass::BUTTON_MINUTES);

    $this->get("/api/galleries/{$this->gallery->public_id}/entwurf-bilder/{$foreign->key}?w=400&fmt=jpeg&preview=".urlencode($token))
        ->assertNotFound();
});

it('never lets a valid preview pass open a withdrawn gallery\'s comments, favorites or version images', function () {
    useSurface(Surface::API);

    $set = GallerySet::where('gallery_id', $this->gallery->id)->first();
    Asset::factory()->create(['gallery_id' => $this->gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g1/a.jpg']);
    $version = $this->gallery->fresh()->publish();
    $this->gallery->forceFill(['unpublished_at' => now()])->save();

    $token = app(GalleryPreviewPass::class)->issue($this->gallery->fresh(), GalleryPreviewPass::BUTTON_MINUTES);
    $q = '?preview='.urlencode($token);

    $this->getJson("/api/gallery-versions/{$version->public_id}/images/galleries/g1/a.jpg{$q}")->assertNotFound();
    $this->postJson("/api/gallery-versions/{$version->public_id}/favorites/galleries/g1/a.jpg{$q}")->assertNotFound();
    $this->postJson("/api/gallery-versions/{$version->public_id}/comments{$q}", [])->assertNotFound();
});

// The gallery binding: opens() carries public_id inside the signed
// payload, so a token minted for one gallery must refuse another's draft —
// and refuse it exactly as an absent token would (404, not a distinguishable
// error), on both routes that honour a preview pass at all.
it('refuses a preview pass minted for a different gallery, on both routes that honour one', function () {
    useSurface(Surface::API);

    $other = Gallery::factory()->create();
    $set = GallerySet::where('gallery_id', $other->id)->first();
    $asset = Asset::factory()->create(['gallery_id' => $other->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g2/a.jpg']);

    $tokenForThisGallery = app(GalleryPreviewPass::class)->issue($this->gallery, GalleryPreviewPass::BUTTON_MINUTES);
    $q = '?preview='.urlencode($tokenForThisGallery);

    $withToken = $this->getJson("/api/galleries/{$other->public_id}{$q}");
    $withoutToken = $this->getJson("/api/galleries/{$other->public_id}");
    expect($withToken->status())->toBe($withoutToken->status())->and($withToken->status())->toBe(404);

    $imageWithToken = $this->get("/api/galleries/{$other->public_id}/entwurf-bilder/{$asset->key}?w=400&fmt=jpeg{$q}");
    $imageWithoutToken = $this->get("/api/galleries/{$other->public_id}/entwurf-bilder/{$asset->key}?w=400&fmt=jpeg");
    expect($imageWithToken->status())->toBe($imageWithoutToken->status())->and($imageWithToken->status())->toBe(404);
});

it('opens the draft with a preview pass alone on a gallery that also has a view password, and nothing else', function () {
    useSurface(Surface::API);

    $this->gallery->rotateViewPassword('geheimnis');
    $set = GallerySet::where('gallery_id', $this->gallery->id)->first();
    Asset::factory()->create(['gallery_id' => $this->gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g1/a.jpg']);
    $version = $this->gallery->fresh()->publish();

    $token = app(GalleryPreviewPass::class)->issue($this->gallery->fresh(), GalleryPreviewPass::BUTTON_MINUTES);
    $q = '?preview='.urlencode($token);

    // The pair that proves the boundary is about capability, not the
    // password: the very same token that opens the draft read below must
    // still refuse every version-scoped route on this same gallery.
    $this->getJson("/api/galleries/{$this->gallery->public_id}{$q}")
        ->assertOk()
        ->assertJson(['gallery' => ['draft' => true]]);

    $this->getJson("/api/gallery-versions/{$version->public_id}/images/galleries/g1/a.jpg{$q}")->assertNotFound();
    $this->postJson("/api/gallery-versions/{$version->public_id}/favorites/galleries/g1/a.jpg{$q}")->assertNotFound();
    $this->postJson("/api/gallery-versions/{$version->public_id}/comments{$q}", [])->assertNotFound();

    // The guest path itself, byte-for-byte: no token and no pass against
    // this same password-protected gallery is still refused exactly as it
    // is without any of this stage's work.
    $this->getJson("/api/galleries/{$this->gallery->public_id}")->assertNotFound();
});

// R38: withdrawal is the one gesture that means "stop showing this to
// people outside" — a preview link already sitting in an inbox must die
// with it, on both routes that ever honoured the token at all.
it('refuses an outstanding preview token on both routes once the gallery is withdrawn', function () {
    Storage::fake('media');
    $set = GallerySet::where('gallery_id', $this->gallery->id)->first();
    $asset = Asset::factory()->create(['gallery_id' => $this->gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g1/a.jpg']);
    $this->gallery->fresh()->publish();

    $token = app(GalleryPreviewPass::class)->issue($this->gallery->fresh(), GalleryPreviewPass::BUTTON_MINUTES);
    $q = '?preview='.urlencode($token);

    $this->delete("/galerien/{$this->gallery->public_id}/veroeffentlichung")->assertRedirect();

    useSurface(Surface::API);

    $this->getJson("/api/galleries/{$this->gallery->public_id}{$q}")->assertNotFound();
    $this->get("/api/galleries/{$this->gallery->public_id}/entwurf-bilder/{$asset->key}?w=400&fmt=jpeg{$q}")->assertNotFound();
});

<?php

use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryDownloadLink;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::PORTAL);
    $this->gallery = Gallery::factory()->create();
});

// Portal links minted before AURIC-348 carry no build; they keep leading into the download screen until they expire.
function legacyPortalLink(Gallery $gallery): string
{
    GalleryDownloadLink::create([
        'gallery_id' => $gallery->id,
        'token_hash' => GalleryDownloadLink::hash('alt'),
        'expires_at' => now()->addDays(GalleryDownloadLink::VALID_FOR_DAYS),
    ]);

    return "/galerien/{$gallery->public_id}/download/mail/alt";
}

it('redirects a link from an older mail into the download screen', function () {
    $this->get(legacyPortalLink($this->gallery))->assertRedirect("/galerien/{$this->gallery->public_id}/download");
});

it('stops working once the token expires', function () {
    $url = legacyPortalLink($this->gallery);

    $this->travel(GalleryDownloadLink::VALID_FOR_DAYS + 1)->days();

    $this->get($url)->assertNotFound();
});

it('refuses a token minted for a different gallery', function () {
    legacyPortalLink($this->gallery);
    $other = Gallery::factory()->create();

    $this->get("/galerien/{$other->public_id}/download/mail/alt")->assertNotFound();
});

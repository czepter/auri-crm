<?php

use App\Automation\Enums\AutomationCondition;
use App\Automation\Support\AutomationConditions;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GallerySet;
use App\Gallery\Models\GalleryView;
use App\Gallery\Support\GalleryActivity;
use App\Gallery\Support\GalleryPreviewPass;
use App\Gallery\Support\GalleryViewPass;
use App\Media\Models\Asset;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::API);
    RateLimiter::clear('gallery-view-ip:127.0.0.1');
    RateLimiter::clear('gallery-view-ip:10.0.0.2');
});

function sentGallery(array $attributes = []): Gallery
{
    $gallery = Gallery::factory()->create($attributes);
    $set = GallerySet::where('gallery_id', $gallery->id)->first();
    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g1/a.jpg', 'width' => 4000, 'height' => 3000]);
    $gallery->fresh()->publish();

    return $gallery->fresh();
}

function guestOpens(Gallery $gallery, string $ip = '127.0.0.1', array $body = [], ?string $pass = null)
{
    $request = test()->withServerVariables(['REMOTE_ADDR' => $ip])->withHeader('User-Agent', 'Gast-Browser');

    if ($pass !== null) {
        $request = $request->withToken($pass);
    }

    return $request->postJson("/api/galleries/{$gallery->public_id}/aufruf", $body);
}

function viewsOf(Gallery $gallery): int
{
    return GalleryView::query()->where('gallery_id', $gallery->id)->count();
}

it('counts a guest opening the sent link in the studio activity', function () {
    $gallery = sentGallery();

    guestOpens($gallery)->assertNoContent();

    $views = collect(app(GalleryActivity::class)($gallery, $gallery->currentVersion)['events'])->firstWhere('type', 'views');

    expect(viewsOf($gallery))->toBe(1)
        ->and($views['count'])->toBe(1)
        ->and($gallery->fresh()->view_count)->toBe(1);
});

it('counts a reload and browsing on the same day once', function () {
    $gallery = sentGallery();

    guestOpens($gallery);
    guestOpens($gallery);
    guestOpens($gallery);

    expect(viewsOf($gallery))->toBe(1)
        ->and($gallery->fresh()->view_count)->toBe(1);
});

it('counts two guests twice', function () {
    $gallery = sentGallery();

    guestOpens($gallery, '127.0.0.1');
    guestOpens($gallery, '10.0.0.2');

    expect(viewsOf($gallery))->toBe(2);
});

it('keeps the address out of the row', function () {
    $gallery = sentGallery();

    guestOpens($gallery, '10.0.0.2');

    expect(GalleryView::query()->value('visitor_identifier'))->not->toContain('10.0.0.2');
});

it('knows a confirmed guest by the guest pass on any device', function () {
    $gallery = sentGallery();
    [$guest, $guestPass] = confirmedGuest($gallery);

    guestOpens($gallery, '127.0.0.1', ['guest_pass' => $guestPass]);
    guestOpens($gallery, '10.0.0.2', ['guest_pass' => $guestPass]);

    expect(GalleryView::query()->where('gallery_id', $gallery->id)->pluck('visitor_identifier')->all())->toBe([$guest->identifier]);
});

it('counts a gated gallery only behind its view pass', function () {
    $gallery = sentGallery();
    $gallery->rotateViewPassword('basthorst2026');
    $gallery = $gallery->fresh();

    guestOpens($gallery)->assertNotFound();
    expect(viewsOf($gallery))->toBe(0);

    guestOpens($gallery, pass: app(GalleryViewPass::class)->issue($gallery))->assertNoContent();
    expect(viewsOf($gallery))->toBe(1);
});

it('counts nothing on a withdrawn or expired gallery', function () {
    $withdrawn = sentGallery();
    $withdrawn->forceFill(['unpublished_at' => now()])->save();
    $expired = sentGallery(['expires_at' => now()->subDay()]);

    guestOpens($withdrawn)->assertNotFound();
    guestOpens($expired);

    expect(GalleryView::query()->count())->toBe(0);
});

it('counts nothing where the guest sees no picture', function () {
    $clientsOnly = sentGallery();
    GallerySet::where('gallery_id', $clientsOnly->id)->update(['access' => GallerySet::INTERNAL]);
    $locked = sentGallery(['view_mode' => 'locked']);

    guestOpens($clientsOnly);
    guestOpens($locked);

    expect(GalleryView::query()->count())->toBe(0);
});

it('counts nothing for the studio preview of a draft', function () {
    $draft = Gallery::factory()->create();
    $preview = app(GalleryPreviewPass::class)->issue($draft, 60);

    test()->getJson("/api/galleries/{$draft->public_id}?preview={$preview}")->assertOk();
    guestOpens($draft);

    expect(GalleryView::query()->count())->toBe(0);
});

it('leaves another tenant untouched', function () {
    $foreign = sentGallery();
    Gallery::query()->whereKey($foreign->id)->update(['tenant_id' => '00000000-0000-4000-8000-00000000beef']);

    guestOpens($foreign)->assertNotFound();

    expect(GalleryView::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(Gallery::query()->withoutGlobalScopes()->find($foreign->id)->view_count)->toBe(0);
});

it('stops the never-opened automation once a guest has opened the gallery', function () {
    $gallery = sentGallery();
    $conditions = app(AutomationConditions::class);

    expect($conditions->holds(AutomationCondition::GalleryUnopened, $gallery->case))->toBeTrue();

    guestOpens($gallery);

    expect($conditions->holds(AutomationCondition::GalleryUnopened, $gallery->case->fresh()))->toBeFalse();
});

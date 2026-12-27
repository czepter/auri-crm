<?php

use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryPrereleaseSignup;
use App\Gallery\Models\GallerySet;
use App\Gallery\Notifications\GalleryPrereleasePublished;
use App\Media\Models\Asset;
use App\Models\User;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->staff = User::factory()->withMfa()->create();
    $this->actingAs($this->staff, 'staff');
    $this->gallery = Gallery::factory()->create();
    $this->set = GallerySet::where('gallery_id', $this->gallery->id)->first();
    Asset::factory()->create([
        'gallery_id' => $this->gallery->id, 'gallery_set_id' => $this->set->id,
        'key' => 'galleries/g/a.jpg', 'filename' => 'a.jpg',
    ]);
});

it('reopens the standing version when nothing moved', function () {
    $this->post("/galerien/{$this->gallery->public_id}/veroeffentlichen");
    $this->delete("/galerien/{$this->gallery->public_id}/veroeffentlichung");
    $this->post("/galerien/{$this->gallery->public_id}/veroeffentlichen");

    expect($this->gallery->fresh()->currentVersion->version)->toBe(1)
        ->and($this->gallery->fresh()->unpublished_at)->toBeNull();
});

it('writes a second version when the draft moved', function () {
    $this->post("/galerien/{$this->gallery->public_id}/veroeffentlichen");

    Asset::factory()->create([
        'gallery_id' => $this->gallery->id, 'gallery_set_id' => $this->set->id,
        'key' => 'galleries/g/b.jpg', 'filename' => 'b.jpg',
    ]);

    $this->post("/galerien/{$this->gallery->public_id}/veroeffentlichen");

    expect($this->gallery->fresh()->currentVersion->version)->toBe(2);
});

it('keeps publishing away from a role that may not show things to clients', function () {
    // Editor, not SecondShooter: Editor holds ManageShoots (reaches
    // manageMedia) but not ManagePortalAccess, so this pins publish() to
    // the right capability rather than merely to "has no capabilities at
    // all". SecondShooter holds neither and would pass just as well if
    // the policy checked ManageShoots by mistake.
    $editor = User::factory()->withMfa()->create(['role' => StaffRole::Contributor]);

    $this->actingAs($editor, 'staff')
        ->post("/galerien/{$this->gallery->public_id}/veroeffentlichen")
        ->assertForbidden();
});

it('clears prerelease_at, mails every unnotified signup on publish, and removes the row', function () {
    Notification::fake();
    $this->gallery->forceFill(['prerelease_at' => now()])->save();
    GalleryPrereleaseSignup::query()->insert([
        'tenant_id' => $this->gallery->tenant_id, 'gallery_id' => $this->gallery->id,
        'email' => 'anna@example.test', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->post("/galerien/{$this->gallery->public_id}/veroeffentlichen");

    expect($this->gallery->fresh()->prerelease_at)->toBeNull();
    Notification::assertSentOnDemand(
        GalleryPrereleasePublished::class,
        fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'anna@example.test',
    );
    // R45/personal-data decision: notified means gone, not merely marked —
    // see GalleryPrereleaseSignup's own docblock.
    expect(GalleryPrereleaseSignup::count())->toBe(0);
});

it('never mails a signup twice, even across two publishes', function () {
    Notification::fake();
    $this->gallery->forceFill(['prerelease_at' => now()])->save();
    GalleryPrereleaseSignup::query()->insert([
        'tenant_id' => $this->gallery->tenant_id, 'gallery_id' => $this->gallery->id,
        'email' => 'anna@example.test', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->post("/galerien/{$this->gallery->public_id}/veroeffentlichen");

    Asset::factory()->create([
        'gallery_id' => $this->gallery->id, 'gallery_set_id' => $this->set->id,
        'key' => 'galleries/g/second.jpg', 'filename' => 'second.jpg',
    ]);
    $this->post("/galerien/{$this->gallery->public_id}/veroeffentlichen");

    Notification::assertSentOnDemandTimes(GalleryPrereleasePublished::class, 1);
});

it('shuts guests out on withdrawal without touching the standing version', function () {
    $this->post("/galerien/{$this->gallery->public_id}/veroeffentlichen");
    $this->delete("/galerien/{$this->gallery->public_id}/veroeffentlichung");

    useSurface(Surface::PORTAL);

    $this->get("/galerien/{$this->gallery->public_id}/beteiligung")->assertNotFound();
});

it('refuses to publish a gallery without pictures and says why', function () {
    $empty = Gallery::factory()->create();

    $this->post("/galerien/{$empty->public_id}/veroeffentlichen")
        ->assertSessionHasErrors(['gallery' => __('gallery.empty_draft')]);

    expect($empty->fresh()->currentVersion)->toBeNull();
});

it('refuses to reopen a standing version that holds no pictures', function () {
    $empty = Gallery::factory()->create();
    $empty->publish();
    $empty->forceFill(['unpublished_at' => now()])->save();

    $this->post("/galerien/{$empty->public_id}/veroeffentlichen")
        ->assertSessionHasErrors('gallery');

    expect($empty->fresh()->isWithdrawn())->toBeTrue();
});

<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GallerySet;
use App\Media\Models\Asset;
use App\Models\User;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->withMfa()->create(['role' => StaffRole::Admin]), 'staff');
    $this->gallery = Gallery::factory()->create();
    $this->gallery->case->attachContact(Contact::factory()->create(['email' => 'lena@example.test']), CaseContactRole::Primary);
    $this->set = GallerySet::where('gallery_id', $this->gallery->id)->first();
    Asset::factory()->create([
        'gallery_id' => $this->gallery->id, 'gallery_set_id' => $this->set->id,
        'key' => 'galleries/g/a.jpg', 'filename' => 'a.jpg',
    ]);
});

it('confirms a published mail', function () {
    Notification::fake();

    $this->post("/galerien/{$this->gallery->public_id}/veroeffentlichen", ['subject' => 'Eure Galerie', 'message' => 'Hallo'])
        ->assertSessionHas('status', __('gallery.mail_sent'));
});

it('confirms a silent publish without claiming a mail', function () {
    $this->post("/galerien/{$this->gallery->public_id}/veroeffentlichen")
        ->assertSessionHas('status', __('gallery.published'));
});

it('withdraws for guests and confirms it', function () {
    $this->post("/galerien/{$this->gallery->public_id}/veroeffentlichen");
    useSurface(Surface::API);
    $this->getJson("/api/galleries/{$this->gallery->public_id}")->assertOk();

    useSurface(Surface::ADMIN);
    $this->delete("/galerien/{$this->gallery->public_id}/veroeffentlichung")
        ->assertSessionHas('status', __('gallery.withdrawn'));

    useSurface(Surface::API);
    $this->getJson("/api/galleries/{$this->gallery->public_id}")->assertNotFound();
});

it('stays online when withdrawal fails after the first save', function () {
    $this->post("/galerien/{$this->gallery->public_id}/veroeffentlichen");
    Gallery::saving(function (Gallery $gallery) {
        if ($gallery->isDirty('preview_pass_version')) {
            throw new RuntimeException('rotation failed');
        }
    });

    $this->delete("/galerien/{$this->gallery->public_id}/veroeffentlichung")->assertServerError();

    expect($this->gallery->fresh()->unpublished_at)->toBeNull();
});

it('confirms a set visibility change and a rename', function () {
    $this->patch("/galerien/{$this->gallery->public_id}/sets/{$this->set->public_id}", ['access' => 'guests'])
        ->assertSessionHas('status', __('gallery.access_saved'));

    $this->patch("/galerien/{$this->gallery->public_id}/sets/{$this->set->public_id}", ['name' => 'Neu'])
        ->assertSessionHas('status', __('gallery.set_saved'));
});

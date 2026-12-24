<?php

use App\Catalog\Models\Package;
use App\Catalog\Models\PackageItem;
use App\Enums\StaffRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
});

it('stores a block picture under the tenant’s own catalogue folder', function () {
    $package = Package::factory()->create();
    $item = PackageItem::factory()->for($package)->create();

    $this->post("/pakete/{$package->public_id}/positionen/{$item->public_id}/bild", [
        'image' => UploadedFile::fake()->image('album.png'),
    ])->assertRedirect();

    $path = $item->fresh()->image_path;

    expect($path)->toStartWith("catalog/{$package->tenant_id}/");
    Storage::disk('documents')->assertExists($path);
});

// Der Befund aus der Sicherheitspruefung: ein Pfad aus dem Formular waere das
// Lesen jeder Datei auf dem Disk, ueber eine Route, die das Bild ausliefert.
it('refuses to take a stored path from the form', function () {
    Storage::disk('documents')->put('contracts/secret.pdf', '%PDF-geheim');

    $package = Package::factory()->create();
    $item = PackageItem::factory()->for($package)->create();

    $this->patch("/pakete/{$package->public_id}", [
        'name' => $package->name,
        'items' => [[
            'id' => $item->public_id,
            'title' => $item->title,
            'quantity' => 1,
            'unit_price' => 1000,
            'image_path' => 'contracts/secret.pdf',
        ]],
    ])->assertRedirect();

    expect(Package::query()->sole()->items()->sole()->image_path)->toBeNull();
});

it('keeps the picture across a save that replaces every row', function () {
    $package = Package::factory()->create();
    $item = PackageItem::factory()->for($package)->create();

    $this->post("/pakete/{$package->public_id}/positionen/{$item->public_id}/bild", [
        'image' => UploadedFile::fake()->image('album.png'),
    ]);

    $path = $item->fresh()->image_path;

    $this->patch("/pakete/{$package->public_id}", [
        'name' => 'Umbenannt',
        'items' => [[
            'id' => $item->public_id,
            'title' => 'Album',
            'quantity' => 1,
            'unit_price' => 40_000,
        ]],
    ])->assertRedirect();

    expect(Package::query()->sole()->items()->sole()->image_path)->toBe($path);
});

it('serves a block picture to every role', function (StaffRole $role) {
    Storage::disk('documents')->put('catalog/a.png', 'png');
    $package = Package::factory()->create();
    $item = PackageItem::factory()->for($package)->create(['image_path' => 'catalog/a.png']);

    $this->actingAs(staffMember($role), 'staff')
        ->get("/pakete/{$package->public_id}/positionen/{$item->public_id}/bild")
        ->assertOk();
})->with(StaffRole::cases());

it('hides another studio’s block picture', function () {
    $own = config('tenancy.tenant_id');
    config(['tenancy.tenant_id' => '00000000-0000-4000-8000-00000000beef']);
    $package = Package::factory()->create();
    $item = PackageItem::factory()->for($package)->create(['image_path' => 'catalog/a.png']);
    config(['tenancy.tenant_id' => $own]);

    $this->get("/pakete/{$package->public_id}/positionen/{$item->public_id}/bild")->assertNotFound();
});

it('takes a second upload after a save with the ids the editor holds', function () {
    $package = Package::factory()->create();
    [$first, $second] = PackageItem::factory()->for($package)->count(2)->create();
    $upload = fn (PackageItem $item) => $this->post("/pakete/{$package->public_id}/positionen/{$item->public_id}/bild", [
        'image' => UploadedFile::fake()->image('album.png'),
    ])->assertRedirect();

    $upload($first);
    $this->patch("/pakete/{$package->public_id}", [
        'name' => $package->name,
        'items' => collect([$first, $second])->map(fn (PackageItem $item) => [
            'id' => $item->public_id, 'title' => $item->title, 'quantity' => 1,
        ])->all(),
    ])->assertRedirect();
    $upload($second);

    expect($first->fresh()->image_path)->not->toBeNull()
        ->and($second->fresh()->image_path)->not->toBeNull();
});

it('files a block picture in the documents area', function () {
    Storage::fake('media');
    $package = Package::factory()->create();
    $item = PackageItem::factory()->for($package)->create();

    $this->post("/pakete/{$package->public_id}/positionen/{$item->public_id}/bild", ['image' => UploadedFile::fake()->image('album.png')])
        ->assertRedirect();

    $path = $item->fresh()->image_path;
    Storage::disk('documents')->assertExists($path);
    Storage::disk('media')->assertMissing($path);
});

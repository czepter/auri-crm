<?php

use App\Catalog\Models\Package;
use App\Catalog\Models\PackageItem;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
});

function quoteWithPackageRow(PackageItem $source): Quote
{
    $quote = Quote::factory()->create(['case_id' => ClientCase::factory()->create(['portal_visible' => true])->id]);

    test()->patch("/angebote/{$quote->public_id}", [
        'items' => [['package_item_id' => $source->public_id, 'title' => 'Album', 'quantity' => 1]],
    ])->assertSessionHasNoErrors()->assertRedirect();

    return $quote;
}

function packageItemWithImage(): PackageItem
{
    Storage::disk('documents')->put('catalog/album.png', 'png');

    return PackageItem::factory()->for(Package::factory()->create())->create(['image_path' => 'catalog/album.png']);
}

it('copies the package picture onto the quote, readable in portal and share link', function () {
    $quote = quoteWithPackageRow(packageItemWithImage());
    $row = $quote->items()->sole();

    expect($row->image_path)->not->toBeNull()->not->toBe('catalog/album.png');
    Storage::disk('documents')->assertExists($row->image_path);

    $contact = Contact::factory()->create();
    $quote->case->attachContact($contact, CaseContactRole::Primary);
    $quote->update(['status' => QuoteStatus::Sent, 'sent_at' => now()]);
    useSurface(Surface::PORTAL);

    $this->get("/angebot/{$quote->share_token}/teilen/bild/{$row->public_id}")->assertOk();
    $this->actingAs($contact, 'portal')
        ->get("/projekte/{$quote->case->public_id}/angebot/bild/{$row->public_id}")->assertOk();
});

it('gives no picture for a made-up or foreign package position', function () {
    $own = config('tenancy.tenant_id');
    config(['tenancy.tenant_id' => '00000000-0000-4000-8000-00000000beef']);
    $foreign = packageItemWithImage();
    config(['tenancy.tenant_id' => $own]);

    expect(quoteWithPackageRow($foreign)->items()->sole()->image_path)->toBeNull()
        ->and(quoteWithPackageRow((new PackageItem)->forceFill(['public_id' => 'erfunden']))->items()->sole()->image_path)->toBeNull();
});

it('keeps the quote’s file when the package picture is replaced', function () {
    $source = packageItemWithImage();
    $path = quoteWithPackageRow($source)->items()->sole()->image_path;

    $this->post("/pakete/{$source->package->public_id}/positionen/{$source->public_id}/bild", [
        'image' => UploadedFile::fake()->image('neu.png'),
    ])->assertRedirect();

    Storage::disk('documents')->assertExists($path);
});

it('keeps the picture across two saves with the ids the editor holds', function () {
    $quote = quoteWithPackageRow(packageItemWithImage());
    $row = $quote->items()->sole();
    $payload = ['items' => [['id' => $row->public_id, 'title' => 'Album', 'quantity' => 1]]];

    $this->patch("/angebote/{$quote->public_id}", $payload)->assertRedirect();
    $this->patch("/angebote/{$quote->public_id}", $payload)->assertRedirect();

    expect($quote->items()->sole()->only('public_id', 'image_path'))->toBe($row->only('public_id', 'image_path'));
});

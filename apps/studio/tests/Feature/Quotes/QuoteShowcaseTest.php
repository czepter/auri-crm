<?php

use App\Catalog\Models\Package;
use App\Crm\Models\ClientCase;
use App\Enums\StaffRole;
use App\Quotes\Actions\SeedQuoteFromPackage;
use App\Quotes\Models\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('copies the bytes onto the quote, so removing the package picture leaves it standing', function () {
    Storage::fake('documents');

    $package = Package::factory()->create();
    $package->addShowcaseImage(UploadedFile::fake()->image('schaufenster.jpg'));

    $quote = Quote::factory()->create(['case_id' => ClientCase::factory()->create()->id]);

    app(SeedQuoteFromPackage::class)($quote, $package);

    $copied = $quote->fresh()->showcasePaths();

    expect($copied)->toHaveCount(1)
        ->and($copied[0])->not->toBe($package->showcasePaths()[0]);

    $package->removeShowcaseImage(0);

    expect($quote->fresh()->showcasePaths())->toHaveCount(1)
        ->and(Storage::disk('documents')->exists($copied[0]))->toBeTrue();
});

it('drops the file with the path', function () {
    Storage::fake('documents');

    $package = Package::factory()->create();
    $package->addShowcaseImage(UploadedFile::fake()->image('schaufenster.jpg'));
    $path = $package->showcasePaths()[0];

    $package->removeShowcaseImage(0);

    expect($package->fresh()->showcasePaths())->toBe([])
        ->and(Storage::disk('documents')->exists($path))->toBeFalse();
});

it('lets quote managers change the showcase and refuses the rest', function (StaffRole $role, bool $allowed) {
    Storage::fake('documents');
    $quote = Quote::factory()->create(['case_id' => ClientCase::factory()->create()->id]);
    $this->actingAs(staffMember($role), 'staff');

    $store = $this->post("/angebote/{$quote->public_id}/schaufenster", ['image' => UploadedFile::fake()->image('a.jpg')]);
    $destroy = $this->delete("/angebote/{$quote->public_id}/schaufenster/0");

    foreach ([$store, $destroy] as $response) {
        $allowed ? $response->assertRedirect() : $response->assertForbidden();
    }
})->with([
    'admin' => [StaffRole::Admin, true],
    'manager' => [StaffRole::Manager, true],
    'contributor without crew' => [StaffRole::Contributor, false],
    'reader' => [StaffRole::Reader, false],
]);

it('files a showcase picture in the documents area', function () {
    Storage::fake('media');
    Storage::fake('documents');
    $package = Package::factory()->create();

    $package->addShowcaseImage(UploadedFile::fake()->image('schaufenster.jpg'));

    $path = $package->showcasePaths()[0];
    Storage::disk('documents')->assertExists($path);
    Storage::disk('media')->assertMissing($path);
});

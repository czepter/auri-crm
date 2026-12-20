<?php

use App\Automation\Notifications\AutomationReminder;
use App\Automation\Support\WorkflowPlaceholders;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GallerySet;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Models\PrivateAsset;
use App\Media\Models\Asset;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function anniversaryBytes(): string
{
    $image = imagecreatetruecolor(2000, 1000);
    ob_start();
    imagejpeg($image);

    return ob_get_clean();
}

/** @return array{ClientCase, GalleryVersion} */
function anniversaryCase(): array
{
    Storage::fake('s3');
    $case = ClientCase::factory()->create();
    $case->attachContact(Contact::factory()->create(['email' => 'lena@example.test']), CaseContactRole::Primary);
    $gallery = Gallery::factory()->create(['case_id' => $case->id]);
    $set = GallerySet::where('gallery_id', $gallery->id)->first();

    foreach (['galleries/g/cover.jpg', 'galleries/g/private.jpg'] as $key) {
        Storage::disk('s3')->put($key, anniversaryBytes());
        Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => $key, 'filename' => basename($key), 'width' => 2000, 'height' => 1000]);
    }

    $gallery->update(['cover_asset_id' => Asset::where('key', 'galleries/g/cover.jpg')->value('id')]);

    return [$case, $gallery->fresh()->publish()];
}

function anniversaryPath(string $url): string
{
    return substr($url, strlen(rtrim((string) config('portal.url'), '/')));
}

it('fills the gallery photo only while the case has a published gallery', function () {
    [$case, $version] = anniversaryCase();
    $placeholders = app(WorkflowPlaceholders::class);

    [$text, $missing] = $placeholders->fill('{Galerie-Bild}', $case, null);
    expect($missing)->toBe([])
        ->and($text)->toContain('/mail-bild/'.$version->public_id.'/galleries/g/cover.jpg?signature=');

    $version->gallery->forceFill(['unpublished_at' => now()])->save();

    expect($placeholders->fill('{Galerie-Bild}', $case->fresh(), null)[1])->toBe(['Galerie-Bild']);
});

it('opens only the signed picture, at mail width, while the gallery is published', function () {
    [$case, $version] = anniversaryCase();
    [$url] = app(WorkflowPlaceholders::class)->fill('{Galerie-Bild}', $case, null);
    useSurface(Surface::PORTAL);

    $response = $this->get(anniversaryPath($url))->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('image/jpeg')
        ->and(getimagesizefromstring($response->getContent())[0])->toBe(1200);

    $this->get(str_replace('cover.jpg', 'private.jpg', anniversaryPath($url)))->assertForbidden();
    $this->get(anniversaryPath($url).'&w=2400')->assertForbidden();

    PrivateAsset::create(['gallery_id' => $version->gallery_id, 'asset_key' => 'galleries/g/cover.jpg', 'set_by' => PrivateAsset::CLIENT]);
    $this->get(anniversaryPath($url))->assertNotFound();

    PrivateAsset::query()->delete();
    $version->gallery->forceFill(['unpublished_at' => now()])->save();
    $this->get(anniversaryPath($url))->assertNotFound();
});

it('shows the photo as an image in the mail', function () {
    [$case] = anniversaryCase();
    [$body] = app(WorkflowPlaceholders::class)->fill("Alles Liebe.\n\n{Galerie-Bild}", $case, null);

    $html = (string) (new AutomationReminder('Hochzeitstag', $body))->toMail($case->primaryContact())->render();

    expect($html)->toContain('<img src="'.e(rtrim((string) config('portal.url'), '/').'/mail-bild/'));
});

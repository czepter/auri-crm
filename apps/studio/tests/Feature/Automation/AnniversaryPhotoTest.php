<?php

use App\Automation\Models\WorkflowDefinition;
use App\Automation\Notifications\AutomationReminder;
use App\Automation\Support\WorkflowPlaceholders;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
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
    // A new set is for project contacts only; guests see none of it.
    $set->update(['access' => GallerySet::INTERNAL]);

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
    $path = anniversaryPath($url);
    useSurface(Surface::PORTAL);

    $response = $this->get($path)->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('image/jpeg')
        ->and(getimagesizefromstring($response->getContent())[0])->toBe(1200);

    $this->get(str_replace('cover.jpg', 'private.jpg', $path))->assertForbidden();
    $this->get($path.'&w=2400')->assertForbidden();
    $this->get(substr($path, 0, -4).'0000')->assertForbidden();
    $this->get(preg_replace('/\?.*/', '', $path))->assertForbidden();

    PrivateAsset::create(['gallery_id' => $version->gallery_id, 'asset_key' => 'galleries/g/cover.jpg', 'set_by' => PrivateAsset::CLIENT]);
    $this->get($path)->assertNotFound();

    PrivateAsset::query()->delete();
    $version->gallery->forceFill(['unpublished_at' => now()])->save();
    $this->get($path)->assertNotFound();
});

it('paints the gallery watermark on the mail picture', function () {
    [$case, $version] = anniversaryCase();
    [$url] = app(WorkflowPlaceholders::class)->fill('{Galerie-Bild}', $case, null);
    useSurface(Surface::PORTAL);

    $plain = $this->get(anniversaryPath($url))->assertOk()->getContent();
    $version->gallery->forceFill(['view_mode' => 'text', 'watermark_text' => 'Nordlicht'])->save();
    $marked = $this->get(anniversaryPath($url))->assertOk();

    expect($marked->getContent())->not->toBe($plain)
        ->and($marked->headers->get('Cache-Control'))->toContain('private');
});

it('fills the photo in the editor preview of the case', function () {
    [$case, $version] = anniversaryCase();
    $workflow = WorkflowDefinition::query()->create(['key' => 'test', 'name' => 'Test']);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->postJson("/einstellungen/workflows/{$workflow->public_id}/vorschau", ['body' => '{Galerie-Bild}', 'case' => $case->public_id])
        ->assertOk()
        ->assertJsonPath('missing', [])
        ->assertJsonPath('body', fn (string $body) => str_contains($body, "/mail-bild/{$version->public_id}/galleries/g/cover.jpg?signature="));
});

it('shows the photo as an image in the mail', function () {
    [$case] = anniversaryCase();
    [$body] = app(WorkflowPlaceholders::class)->fill("Alles Liebe.\n\n{Galerie-Bild}", $case, null);

    $html = (string) (new AutomationReminder('Hochzeitstag', $body))->toMail($case->primaryContact())->render();

    expect($html)->toContain('<img src="'.e(rtrim((string) config('portal.url'), '/').'/mail-bild/'));
});

<?php

use App\Crm\Models\ClientCase;
use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryPreset;
use App\Gallery\Models\GallerySet;
use App\Gallery\Support\GalleryWatermark;
use App\Media\Models\Asset;
use App\Media\Support\ImageVariant;
use App\Media\Support\Watermark;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Settings\Data\GallerySettingsData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function solidJpeg(int $width = 800, int $height = 600, int $r = 30, int $g = 35, int $b = 40): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, $r, $g, $b));
    ob_start();
    imagejpeg($image, null, 95);

    return ob_get_clean();
}

function transparentLogoPng(int $width = 160, int $height = 80, int $r = 255, int $g = 255, int $b = 255): string
{
    $image = imagecreatetruecolor($width, $height);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
    imagefill($image, 0, 0, $transparent);
    $bright = imagecolorallocatealpha($image, $r, $g, $b, 0);
    $padX = $width > 20 ? 10 : 0;
    $padY = $height > 20 ? 10 : 0;
    imagefilledrectangle($image, $padX, $padY, max($padX, $width - 1 - $padX), max($padY, $height - 1 - $padY), $bright);
    ob_start();
    imagepng($image);

    return ob_get_clean();
}

function regionDiffCount(GdImage $a, GdImage $b, int $x0, int $y0, int $x1, int $y1): int
{
    $diff = 0;
    for ($y = $y0; $y < $y1; $y += 4) {
        for ($x = $x0; $x < $x1; $x += 4) {
            $ca = imagecolorat($a, $x, $y);
            $cb = imagecolorat($b, $x, $y);
            $dr = abs((($ca >> 16) & 0xFF) - (($cb >> 16) & 0xFF));
            $dg = abs((($ca >> 8) & 0xFF) - (($cb >> 8) & 0xFF));
            $db = abs(($ca & 0xFF) - ($cb & 0xFF));
            if ($dr + $dg + $db > 24) {
                $diff++;
            }
        }
    }

    return $diff;
}

// ---------- Zugriffsmatrix: Board 56 und Wasserzeichen-Endpunkte sind nur für Admins ----------

it('restricts the standalone gallery presets page to admins (404 with forbidden settings state for non-admins)', function (StaffRole $role, int $status) {
    $response = $this->actingAs(staffMember($role), 'staff')
        ->get('/einstellungen/galerie-vorlagen')
        ->assertStatus($status);

    if ($status === 404) {
        $page = $response->viewData('page');
        expect($page['component'])->toBe('Error')
            ->and($page['props']['forbidden'])->toBeTrue()
            ->and($page['props']['area'])->toBe('settings')
            ->and($page['props'])->not->toHaveKeys(['settings', 'presets', 'galleryHost']);
    }
})->with([
    'admin' => [StaffRole::Admin, 200],
    'manager' => [StaffRole::Manager, 404],
    'contributor' => [StaffRole::Contributor, 404],
    'reader' => [StaffRole::Reader, 404],
]);

it('restricts /einstellungen/galerien and watermark endpoints to admins without altering DB or storage', function (StaffRole $role) {
    Storage::fake('documents');
    $user = staffMember($role);
    $preset = GalleryPreset::factory()->create(['name' => 'Bestand', 'is_default' => true]);

    $tenantId = config('tenancy.tenant_id');
    $existingLogoPath = "branding/{$tenantId}/watermark-logo.webp";
    $existingUpload = UploadedFile::fake()->createWithContent('existing.png', transparentLogoPng());
    $existingLogoBytes = ImageVariant::fromFile($existingUpload->getRealPath(), 800, 'webp');
    Storage::disk('documents')->put($existingLogoPath, $existingLogoBytes);

    StudioSettings::query()->update([
        'gallery_watermark_text' => '© Original',
        'gallery_watermark_position' => 'tiled',
        'gallery_watermark_logo_path' => $existingLogoPath,
    ]);
    StudioSettings::forgetCurrent();

    $png = UploadedFile::fake()->createWithContent('attacker.png', transparentLogoPng(120, 60, 200, 10, 10));

    $this->actingAs($user, 'staff');

    $this->get('/einstellungen/galerien')->assertNotFound();
    $this->patch('/einstellungen/galerien', [
        'gallery_watermark_position' => 'bottom_right',
        'gallery_watermark_text' => 'Hacked',
    ])->assertNotFound();
    $this->post('/einstellungen/galerien/wasserzeichen-logo', ['logo' => $png])->assertNotFound();

    $logoResponse = $this->get('/einstellungen/galerien/wasserzeichen-logo')->assertNotFound();
    $logoPage = $logoResponse->viewData('page');
    expect($logoPage['component'])->toBe('Error')
        ->and($logoPage['props']['forbidden'])->toBeTrue()
        ->and($logoPage['props']['area'])->toBe('settings');

    $this->delete('/einstellungen/galerien/wasserzeichen-logo')->assertNotFound();
    $this->post('/einstellungen/galerie-vorlagen', ['name' => 'Neu', 'expiry_mode' => 'inherit'])->assertNotFound();
    $this->patch("/einstellungen/galerie-vorlagen/{$preset->public_id}", ['name' => 'Alt', 'expiry_mode' => 'inherit'])->assertNotFound();
    $this->patch("/einstellungen/galerie-vorlagen/{$preset->public_id}/standard")->assertNotFound();
    $this->delete("/einstellungen/galerie-vorlagen/{$preset->public_id}")->assertNotFound();

    StudioSettings::forgetCurrent();
    $studio = StudioSettings::current();
    expect($studio->gallery_watermark_text)->toBe('© Original')
        ->and($studio->gallery_watermark_position)->toBe('tiled')
        ->and($studio->gallery_watermark_logo_path)->toBe($existingLogoPath)
        ->and(Storage::disk('documents')->get($existingLogoPath))->toBe($existingLogoBytes)
        ->and(GalleryPreset::query()->count())->toBe(1)
        ->and($preset->fresh()->name)->toBe('Bestand')
        ->and($preset->fresh()->is_default)->toBeTrue();
})->with([
    'manager' => [StaffRole::Manager],
    'contributor' => [StaffRole::Contributor],
    'reader' => [StaffRole::Reader],
]);

it('isolates gallery presets across tenants for admins', function () {
    $admin = staffMember(StaffRole::Admin);
    $otherTenant = (string) Str::uuid();
    $foreign = GalleryPreset::factory()->create([
        'tenant_id' => $otherTenant,
        'name' => 'Fremd-Vorlage',
        'is_default' => true,
    ]);

    $this->actingAs($admin, 'staff');

    $this->patch("/einstellungen/galerie-vorlagen/{$foreign->public_id}", [
        'name' => 'Überschrieben',
        'expiry_mode' => 'inherit',
    ])->assertNotFound();

    $this->patch("/einstellungen/galerie-vorlagen/{$foreign->public_id}/standard")->assertNotFound();
    $this->delete("/einstellungen/galerie-vorlagen/{$foreign->public_id}")->assertNotFound();

    $reloaded = GalleryPreset::withoutGlobalScope('tenant')->whereKey($foreign->id)->first();
    expect($reloaded)->not->toBeNull()
        ->and($reloaded->name)->toBe('Fremd-Vorlage')
        ->and($reloaded->is_default)->toBeTrue();
});

it('renders Settings/GalleryPresets Inertia page for admins with settings, presets and host without unused mailTemplates', function () {
    $admin = staffMember(StaffRole::Admin);
    $preset = GalleryPreset::factory()->create(['name' => 'Hochzeit Klassik', 'is_default' => true]);

    $response = $this->actingAs($admin, 'staff')
        ->get('/einstellungen/galerie-vorlagen')
        ->assertOk();

    $page = $response->viewData('page');
    expect($page['component'])->toBe('Settings/GalleryPresets')
        ->and($page['props']['settings'])->toHaveKeys(['watermarkText', 'watermarkPosition', 'hasWatermarkLogo', 'hasCustomWatermarkLogo', 'watermarkLogoUrl', 'homeMode'])
        ->and($page['props'])->not->toHaveKey('mailTemplates')
        ->and(collect($page['props']['presets'])->pluck('id')->all())->toContain($preset->public_id)
        ->and($page['props']['galleryHost'])->toBeString()->not->toBeEmpty();
});

// ---------- 820-D1: Standard-Vorlage wirkt auf neue Galerien, ältere bleiben unverändert ----------

it('applies the default preset to newly created galleries while leaving existing galleries untouched (820-D1)', function () {
    $admin = staffMember(StaffRole::Admin);
    $weddingCase = ClientCase::factory()->create(['type' => 'wedding']);

    $existing = Gallery::factory()->for($weddingCase, 'case')->create([
        'title' => 'Ältere Galerie',
        'design' => ['cover' => 'zentriert', 'type' => 'serif', 'colour' => 'hell', 'size' => 'mittel', 'spacing' => 'eng', 'flow' => 'zeilen'],
        'view_mode' => 'none',
        'watermark_text' => null,
        'download_rule' => 'off',
        'expires_at' => now()->addDays(30)->toDateString(),
        'expiry_reminder' => false,
    ]);
    $existingSnapshot = $existing->only(['design', 'view_mode', 'watermark_text', 'download_rule', 'expiry_reminder']);
    $existingExpiry = $existing->expires_at->toDateString();

    $defaultDesign = [
        'cover' => 'geteilt',
        'type' => 'sans',
        'colour' => 'sand',
        'size' => 'gross',
        'spacing' => 'weit',
        'flow' => 'spalten',
    ];

    $preset = GalleryPreset::factory()->create([
        'name' => 'Hochzeit',
        'is_default' => true,
        'design' => $defaultDesign,
        'view_mode' => 'text',
        'watermark_text' => '© Nordlicht Hochzeit',
        'download_rule' => 'after_payment',
        'download_sizes' => ['original', 'web'],
        'permissions' => [
            'client' => ['favorites' => true, 'comments' => true, 'hide' => true, 'share' => true],
            'guest' => ['favorites' => true, 'comments' => false, 'hide' => false, 'share' => true],
        ],
        'sets' => [
            ['name' => 'Highlights', 'access' => 'guests'],
            ['name' => 'Trauung', 'access' => 'internal'],
            ['name' => 'Feier', 'access' => 'internal'],
        ],
        'expiry_mode' => 'days',
        'expiry_days' => 180,
        'expiry_reminder' => true,
    ]);

    $this->actingAs($admin, 'staff')
        ->post("/auftraege/{$weddingCase->public_id}/galerien")
        ->assertRedirect();

    $created = Gallery::query()
        ->where('case_id', $weddingCase->id)
        ->whereKeyNot($existing->id)
        ->latest('id')
        ->firstOrFail();

    expect($created->gallery_preset_id)->toBe($preset->id)
        ->and($created->design)->toEqual($defaultDesign)
        ->and($created->view_mode)->toBe('text')
        ->and($created->watermark_text)->toBe('© Nordlicht Hochzeit')
        ->and($created->download_rule)->toBe('after_payment')
        ->and($created->download_sizes)->toBe(['original', 'web'])
        ->and($created->expiry_reminder)->toBeTrue()
        ->and($created->expires_at?->toDateString())->toBe(now()->addDays(180)->toDateString())
        ->and($created->sets()->orderBy('position')->get()->map->only(['name', 'access'])->all())->toBe([
            ['name' => 'Highlights', 'access' => 'guests'],
            ['name' => 'Trauung', 'access' => 'internal'],
            ['name' => 'Feier', 'access' => 'internal'],
        ]);

    $existing->refresh();
    expect($existing->only(['design', 'view_mode', 'watermark_text', 'download_rule', 'expiry_reminder']))->toEqual($existingSnapshot)
        ->and($existing->expires_at->toDateString())->toBe($existingExpiry);
});

// ---------- 820-D2: Wasserzeichen-Logo (PNG/WebP ok, SVG 422), Positionen & Cache-Invalidierung ----------

it('rejects svg watermark logos with 422 and accepts png, switching rendered position and cache key (820-D2)', function () {
    Storage::fake('documents');
    Storage::fake('media');

    $admin = staffMember(StaffRole::Admin);
    $this->actingAs($admin, 'staff');

    // 1. SVG wird mit 422 abgelehnt
    $svg = UploadedFile::fake()->createWithContent('mark.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect width="10" height="10"/></svg>');
    $this->postJson('/einstellungen/galerien/wasserzeichen-logo', ['logo' => $svg])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['logo']);

    expect(StudioSettings::current()->gallery_watermark_logo_path)->toBeNull();

    // 2. PNG wird akzeptiert und gespeichert
    $png = UploadedFile::fake()->createWithContent('mark.png', transparentLogoPng());
    $this->post('/einstellungen/galerien/wasserzeichen-logo', ['logo' => $png])
        ->assertRedirect();

    $logoPath = StudioSettings::current()->gallery_watermark_logo_path;
    expect($logoPath)->not->toBeNull()
        ->and(Storage::disk('documents')->exists($logoPath))->toBeTrue();

    $this->get('/einstellungen/galerien/wasserzeichen-logo')
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    // 3. Veröffentlichte Galerie mit view_mode=logo und vorab gecachtem tiled-Derivat
    $gallery = Gallery::factory()->create(['view_mode' => 'logo']);
    $set = GallerySet::query()->where('gallery_id', $gallery->id)->firstOrFail();
    $set->update(['access' => GallerySet::GUESTS]);
    Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => $set->id,
        'key' => 'galleries/w/photo.jpg',
        'filename' => 'photo.jpg',
    ]);
    $gallery->fresh()->publish();

    $originalBytes = solidJpeg(800, 600);
    Storage::disk('media')->put('galleries/w/photo.jpg', $originalBytes);

    $cleanImg = imagecreatefromstring(ImageVariant::deliver('galleries/w/photo.jpg', 800, 'jpeg', null));

    $tiledWatermark = GalleryWatermark::for($gallery->fresh());
    expect($tiledWatermark)->not->toBeNull()
        ->and($tiledWatermark->position)->toBe('tiled')
        ->and($tiledWatermark->logoBytes)->not->toBeNull();

    $tiledBytes = ImageVariant::deliver('galleries/w/photo.jpg', 800, 'jpeg', $tiledWatermark);
    $tiledKey = $tiledWatermark->key();
    expect(Storage::disk('media')->exists("variants/800/jpeg/{$tiledKey}/galleries/w/photo.jpg.jpeg"))->toBeTrue();

    // 4. Position auf bottom_right umstellen: neuer Cache-Key, Rendering unten rechts statt gekachelt
    $this->patch('/einstellungen/galerien', [
        'gallery_watermark_position' => 'bottom_right',
        'gallery_watermark_text' => '© Nordlicht Fotografie',
    ])->assertRedirect();

    expect(StudioSettings::current()->gallery_watermark_position)->toBe('bottom_right')
        ->and(StudioSettings::current()->gallery_watermark_text)->toBe('© Nordlicht Fotografie');

    $bottomRightWatermark = GalleryWatermark::for($gallery->fresh());
    expect($bottomRightWatermark->position)->toBe('bottom_right')
        ->and($bottomRightWatermark->key())->not->toBe($tiledKey);

    $bottomRightBytes = ImageVariant::deliver('galleries/w/photo.jpg', 800, 'jpeg', $bottomRightWatermark);
    expect($bottomRightBytes)->not->toBe($tiledBytes);

    $brImg = imagecreatefromstring($bottomRightBytes);
    // Oben links unverändert, unten rechts markiert
    expect(regionDiffCount($cleanImg, $brImg, 0, 0, 260, 200))->toBe(0)
        ->and(regionDiffCount($cleanImg, $brImg, 540, 400, 800, 600))->toBeGreaterThan(20);

    // 5. Position auf center umstellen: neuer Cache-Key, Rendering mittig
    $this->patch('/einstellungen/galerien', ['gallery_watermark_position' => 'center'])
        ->assertRedirect();

    $centerWatermark = GalleryWatermark::for($gallery->fresh());
    expect($centerWatermark->position)->toBe('center')
        ->and($centerWatermark->key())->not->toBe($bottomRightWatermark->key())
        ->and($centerWatermark->key())->not->toBe($tiledKey);

    $centerImg = imagecreatefromstring(ImageVariant::deliver('galleries/w/photo.jpg', 800, 'jpeg', $centerWatermark));
    expect(regionDiffCount($cleanImg, $centerImg, 0, 0, 150, 150))->toBe(0)
        ->and(regionDiffCount($cleanImg, $centerImg, 250, 180, 550, 420))->toBeGreaterThan(20);

    // 6. Ungültige Position wird mit 422 abgelehnt
    $this->patchJson('/einstellungen/galerien', ['gallery_watermark_position' => 'top_left'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['gallery_watermark_position']);

    // 7. Logo löschen entfernt Datei und fällt auf Text zurück
    $this->delete('/einstellungen/galerien/wasserzeichen-logo')->assertRedirect();

    expect(StudioSettings::current()->gallery_watermark_logo_path)->toBeNull()
        ->and(Storage::disk('documents')->exists($logoPath))->toBeFalse();

    $this->get('/einstellungen/galerien/wasserzeichen-logo')->assertNotFound();

    $fallbackWatermark = GalleryWatermark::for($gallery->fresh());
    expect($fallbackWatermark->logoBytes)->toBeNull()
        ->and($fallbackWatermark->text)->toBe('© Nordlicht Fotografie')
        ->and($fallbackWatermark->position)->toBe('center');

    expect(AuditLog::query()->where('event', 'studio_settings.updated')->exists())->toBeTrue();
});

it('renders studio-wide text watermark fallback across tiled, center and bottom_right positions', function () {
    Storage::fake('media');
    $admin = staffMember(StaffRole::Admin);
    $this->actingAs($admin, 'staff');

    $this->patch('/einstellungen/galerien', [
        'gallery_watermark_text' => '© Atelier Nordlicht',
        'gallery_watermark_position' => 'bottom_right',
    ])->assertRedirect();

    $gallery = Gallery::factory()->create(['view_mode' => 'text', 'watermark_text' => null]);
    Storage::disk('media')->put('galleries/t/photo.jpg', solidJpeg(800, 600));
    $cleanImg = imagecreatefromstring(ImageVariant::deliver('galleries/t/photo.jpg', 800, 'jpeg', null));

    $watermark = GalleryWatermark::for($gallery);
    expect($watermark)->not->toBeNull()
        ->and($watermark->text)->toBe('© Atelier Nordlicht')
        ->and($watermark->position)->toBe('bottom_right');

    $brImg = imagecreatefromstring(ImageVariant::deliver('galleries/t/photo.jpg', 800, 'jpeg', $watermark));
    expect(regionDiffCount($cleanImg, $brImg, 0, 0, 260, 200))->toBe(0)
        ->and(regionDiffCount($cleanImg, $brImg, 450, 480, 800, 600))->toBeGreaterThan(5);

    $center = new Watermark('© Atelier Nordlicht', null, 'center');
    $centerImg = imagecreatefromstring(ImageVariant::deliver('galleries/t/photo.jpg', 800, 'jpeg', $center));
    expect(regionDiffCount($cleanImg, $centerImg, 0, 0, 150, 150))->toBe(0)
        ->and(regionDiffCount($cleanImg, $centerImg, 200, 220, 600, 380))->toBeGreaterThan(5);

    // Wasserzeichen-Position ist nur studioweit: PATCH an einer Galerie ändert sie nicht
    $this->patch("/galerien/{$gallery->public_id}", [
        'view_mode' => 'text',
        'watermark_position' => 'center',
    ])->assertRedirect();

    expect(StudioSettings::current()->gallery_watermark_position)->toBe('bottom_right')
        ->and(GalleryWatermark::for($gallery->fresh())->position)->toBe('bottom_right');
});

// ---------- H1: Extreme Logo-Maße (sehr flach/breit, sehr hoch/schmal, 1x1) ----------

it('renders watermark logos with extreme aspect ratios without throwing ValueError (H1)', function (int $logoW, int $logoH, int $variantW, string $position) {
    Storage::fake('media');
    Storage::disk('media')->put('galleries/extreme/photo.jpg', solidJpeg(800, 600));

    $logoBytes = transparentLogoPng($logoW, $logoH);
    $watermark = new Watermark('© Studio', $logoBytes, $position);

    $rendered = ImageVariant::deliver('galleries/extreme/photo.jpg', $variantW, 'jpeg', $watermark);

    expect($rendered)->not->toBeEmpty()
        ->and(@imagecreatefromstring($rendered))->not->toBeFalse();
})->with([
    'flat 800x2 on 400px bottom_right' => [800, 2, 400, 'bottom_right'],
    'flat 800x2 on 400px center' => [800, 2, 400, 'center'],
    'flat 800x2 on 400px tiled' => [800, 2, 400, 'tiled'],
    'flat 800x2 on 800px bottom_right' => [800, 2, 800, 'bottom_right'],
    'narrow 2x800 on 400px bottom_right' => [2, 800, 400, 'bottom_right'],
    'narrow 2x800 on 400px center' => [2, 800, 400, 'center'],
    'narrow 2x800 on 400px tiled' => [2, 800, 400, 'tiled'],
    'tiny 1x1 on 400px tiled' => [1, 1, 400, 'tiled'],
]);

// ---------- H2: Bestand view_mode=logo mit/ohne Studiologo & Ersetzen/Entfernen ohne Studiologo-Verlust ----------

it('keeps existing view_mode=logo galleries visible via studio raster logo and never deletes studio logo on replace/remove (H2)', function () {
    Storage::fake('documents');
    $admin = staffMember(StaffRole::Admin);
    $this->actingAs($admin, 'staff');

    $tenantId = config('tenancy.tenant_id');
    $studioLogoPath = "branding/{$tenantId}/logo.webp";
    $studioUpload = UploadedFile::fake()->createWithContent('studio.png', transparentLogoPng(180, 60, 220, 220, 220));
    $studioLogoBytes = ImageVariant::fromFile($studioUpload->getRealPath(), 800, 'webp');
    Storage::disk('documents')->put($studioLogoPath, $studioLogoBytes);

    StudioSettings::query()->update([
        'logo_path' => $studioLogoPath,
        'gallery_watermark_logo_path' => null,
    ]);
    StudioSettings::forgetCurrent();

    $gallery = Gallery::factory()->create(['view_mode' => 'logo']);

    // Bestand: Raster-Studiologo bleibt als Wasserzeichen aktiv
    $watermark = GalleryWatermark::for($gallery);
    expect($watermark)->not->toBeNull()
        ->and($watermark->logoBytes)->toBe($studioLogoBytes);

    $settingsData = GallerySettingsData::current();
    expect($settingsData->hasWatermarkLogo)->toBeTrue()
        ->and($settingsData->hasCustomWatermarkLogo)->toBeFalse()
        ->and($settingsData->watermarkLogoUrl)->not->toBeNull();

    $this->get('/einstellungen/galerien/wasserzeichen-logo')
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    // Ersetzen: legt eigenes Wasserzeichen-Logo an, lässt studio_settings.logo_path unangetastet
    $customPng = UploadedFile::fake()->createWithContent('custom.png', transparentLogoPng(140, 70, 50, 120, 240));
    $this->post('/einstellungen/galerien/wasserzeichen-logo', ['logo' => $customPng])
        ->assertRedirect();

    $afterReplace = StudioSettings::current();
    expect($afterReplace->logo_path)->toBe($studioLogoPath)
        ->and(Storage::disk('documents')->get($studioLogoPath))->toBe($studioLogoBytes)
        ->and($afterReplace->gallery_watermark_logo_path)->toBe("branding/{$tenantId}/watermark-logo.webp")
        ->and(GallerySettingsData::current()->hasCustomWatermarkLogo)->toBeTrue()
        ->and(GalleryWatermark::for($gallery->fresh())->logoBytes)->not->toBe($studioLogoBytes);

    // Entfernen: löscht nur das eigene Wasserzeichen-Logo, studio_settings.logo_path bleibt bestehen
    $this->delete('/einstellungen/galerien/wasserzeichen-logo')->assertRedirect();

    $afterRemove = StudioSettings::current();
    expect($afterRemove->gallery_watermark_logo_path)->toBeNull()
        ->and($afterRemove->logo_path)->toBe($studioLogoPath)
        ->and(Storage::disk('documents')->get($studioLogoPath))->toBe($studioLogoBytes)
        ->and(Storage::disk('documents')->exists("branding/{$tenantId}/watermark-logo.webp"))->toBeFalse()
        ->and(GallerySettingsData::current()->hasWatermarkLogo)->toBeTrue()
        ->and(GallerySettingsData::current()->hasCustomWatermarkLogo)->toBeFalse()
        ->and(GalleryWatermark::for($gallery->fresh())->logoBytes)->toBe($studioLogoBytes);
});

it('does not treat an SVG studio logo as a watermark logo (H2)', function () {
    Storage::fake('documents');
    $admin = staffMember(StaffRole::Admin);
    $this->actingAs($admin, 'staff');

    $tenantId = config('tenancy.tenant_id');
    $svgPath = "branding/{$tenantId}/logo.svg";
    Storage::disk('documents')->put($svgPath, '<svg xmlns="http://www.w3.org/2000/svg"><rect width="10" height="10"/></svg>');

    StudioSettings::query()->update([
        'logo_path' => $svgPath,
        'gallery_watermark_logo_path' => null,
    ]);
    StudioSettings::forgetCurrent();

    $gallery = Gallery::factory()->create(['view_mode' => 'logo']);
    expect(GalleryWatermark::for($gallery)->logoBytes)->toBeNull()
        ->and(GallerySettingsData::current()->hasWatermarkLogo)->toBeFalse()
        ->and(GallerySettingsData::current()->hasCustomWatermarkLogo)->toBeFalse();

    $this->get('/einstellungen/galerien/wasserzeichen-logo')->assertNotFound();
});

// ---------- H3: gallery_home_mode=redirect + URL bleiben bei Wasserzeichen-Update unverändert ----------

it('preserves gallery_home_mode=redirect and its URL when saving watermark settings (H3)', function () {
    $admin = staffMember(StaffRole::Admin);
    $this->actingAs($admin, 'staff');

    StudioSettings::query()->update([
        'gallery_home_mode' => 'redirect',
        'gallery_home_redirect_url' => 'https://example.org/galerien',
    ]);
    StudioSettings::forgetCurrent();

    $this->patch('/einstellungen/galerien', [
        'gallery_watermark_text' => '© Nordlicht Neu',
        'gallery_watermark_position' => 'center',
    ])->assertRedirect();

    $studio = StudioSettings::current();
    expect($studio->gallery_home_mode)->toBe('redirect')
        ->and($studio->gallery_home_redirect_url)->toBe('https://example.org/galerien')
        ->and($studio->gallery_watermark_text)->toBe('© Nordlicht Neu')
        ->and($studio->gallery_watermark_position)->toBe('center');
});

// ---------- M4: Cache-Busting-URL ändert sich beim Ersetzen des Wasserzeichen-Logos ----------

it('changes watermarkLogoUrl cache-busting query when replacing the watermark logo (M4)', function () {
    Storage::fake('documents');
    $admin = staffMember(StaffRole::Admin);
    $this->actingAs($admin, 'staff');

    $first = UploadedFile::fake()->createWithContent('first.png', transparentLogoPng(160, 80, 255, 255, 255));
    $this->post('/einstellungen/galerien/wasserzeichen-logo', ['logo' => $first])->assertRedirect();
    $firstUrl = GallerySettingsData::current()->watermarkLogoUrl;

    $second = UploadedFile::fake()->createWithContent('second.png', transparentLogoPng(160, 80, 20, 180, 90));
    $this->post('/einstellungen/galerien/wasserzeichen-logo', ['logo' => $second])->assertRedirect();
    $secondUrl = GallerySettingsData::current()->watermarkLogoUrl;

    expect($firstUrl)->not->toBeNull()
        ->and($secondUrl)->not->toBeNull()
        ->and($secondUrl)->not->toBe($firstUrl);
});

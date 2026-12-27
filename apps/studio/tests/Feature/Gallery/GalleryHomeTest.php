<?php

use App\Gallery\Models\Gallery;
use App\Media\Models\Asset;
use App\Models\StudioSettings;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::API);
    StudioSettings::query()->update(['display_name' => 'Atelier Nordlicht', 'gallery_home_mode' => 'overview']);
    StudioSettings::forgetCurrent();
});

it('returns the title for ?adresse= only when the gallery is publicly listed on home', function () {
    $listed = Gallery::factory()->create(['title' => 'Hochzeit Öffentlich', 'listed_on_home' => true]);
    Asset::factory()->for($listed)->create();
    $listed->publish();

    $unlisted = Gallery::factory()->create(['title' => 'Hochzeit Merle und Ole', 'listed_on_home' => false]);
    Asset::factory()->for($unlisted)->create();
    $unlisted->rotateViewPassword('geheim');
    $unlisted->publish();

    $draft = Gallery::factory()->create(['title' => 'Entwurf Geheim', 'listed_on_home' => true]);

    $this->getJson("/api/gallery-home?adresse={$listed->prefix}/{$listed->slug}")
        ->assertOk()
        ->assertJsonPath('title', 'Hochzeit Öffentlich');

    $unlistedResponse = $this->getJson("/api/gallery-home?adresse={$unlisted->prefix}/{$unlisted->slug}")
        ->assertOk()
        ->assertJsonPath('title', null);
    expect($unlistedResponse->content())->not->toContain('Merle');

    $draftResponse = $this->getJson("/api/gallery-home?adresse={$draft->prefix}/{$draft->slug}")
        ->assertOk()
        ->assertJsonPath('title', null);
    expect($draftResponse->content())->not->toContain('Entwurf Geheim');
});

<?php

use App\Crm\Models\Contact;
use App\Gallery\Models\Gallery;
use App\Media\Models\MultipartUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('media');
    Storage::fake('documents');

    $gallery = Gallery::factory()->create(['case_id' => null]);
    $upload = MultipartUpload::factory()->create(['gallery_id' => $gallery->id]);
    Contact::factory()->count(2)->create(['name' => 'Max Muster']);
    Contact::factory()->create(['name' => 'Tom Kowalski']);

    $this->owned = [
        ...cachedVariants("galleries/{$gallery->tenant_id}/{$gallery->public_id}/originals/a/x.jpg"),
        $upload->key,
    ];
    Storage::disk('media')->put($upload->key, 'x');
    $this->export = deletedGalleryExport('alt', null, [['file' => 'a.jpg', 'by' => 'Max Muster'], ['file' => 'a.jpg', 'by' => 'Tom Kowalski'], ['file' => 'b.jpg', 'by' => 'Max Muster']]);

    $this->orphans = [...cachedVariants('galleries/t/weg/originals/a/x.jpg'), 'quarantine/weg/x.jpg'];
    Storage::disk('media')->put('quarantine/weg/x.jpg', 'x');
    Storage::disk('documents')->put('exports/galleries/weg.json', '{}');

    foreach ([...$this->owned, ...$this->orphans] as $path) {
        touch(Storage::disk('media')->path($path), now()->subDays(2)->getTimestamp());
    }
    foreach ([$this->export, 'exports/galleries/weg.json'] as $path) {
        touch(Storage::disk('documents')->path($path), now()->subDays(2)->getTimestamp());
    }

    Storage::disk('media')->put('quarantine/neu/x.jpg', 'x');
});

it('lists orphans and old entries no contact can be told by, and deletes nothing', function () {
    expect(Artisan::call('storage:orphans'))->toBe(0);
    $output = Artisan::output();

    foreach ([...$this->orphans, 'exports/galleries/weg.json'] as $path) {
        expect($output)->toContain("orphan: {$path}\n");
    }

    expect($output)->toContain('unattributed: exports/galleries/alt.json (2 entries)')
        ->not->toContain('quarantine/neu')
        ->not->toContain($this->owned[0])
        ->not->toContain($this->owned[2]);

    Storage::disk('media')->assertExists([...$this->owned, ...$this->orphans]);
    Storage::disk('documents')->assertExists('exports/galleries/weg.json');
});

it('deletes only orphans, and only when asked', function () {
    $this->artisan('storage:orphans --delete')->expectsOutput('deleted: quarantine/weg/x.jpg')->assertExitCode(0);

    Storage::disk('media')->assertMissing($this->orphans);
    Storage::disk('documents')->assertMissing('exports/galleries/weg.json');
    Storage::disk('media')->assertExists([...$this->owned, 'quarantine/neu/x.jpg']);
    Storage::disk('documents')->assertExists($this->export);
});

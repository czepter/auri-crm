<?php

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('media');
    Storage::fake('documents-bucket');
    config([
        'filesystems.disks.media.bucket' => 'media',
        'filesystems.disks.media.endpoint' => 'http://rustfs:9000',
        'filesystems.disks.documents-bucket' => ['bucket' => 'documents', 'endpoint' => 'http://rustfs-documents:9000', 'key' => 'k', 'secret' => 's'],
        'filesystems.disks.documents' => ['driver' => 'documents', 'primary' => 'documents-bucket', 'fallback' => 'media'],
    ]);
});

it('copies the documents once and leaves media objects alone', function () {
    Storage::disk('media')->put('invoices/s/a.pdf', 'rechnung');
    Storage::disk('media')->put('exports/galleries/g.json', '{}');
    Storage::disk('media')->put('exports/s/export.zip', 'zip');
    Storage::disk('media')->put('galleries/g/bild.jpg', 'bild');

    $this->artisan('storage:move-documents')->expectsOutput('copied: invoices/s/a.pdf')->assertExitCode(0);

    expect(Storage::disk('documents-bucket')->allFiles())->toEqualCanonicalizing(['invoices/s/a.pdf', 'exports/galleries/g.json']);

    $this->artisan('storage:move-documents')->doesntExpectOutputToContain('copied:')->assertExitCode(0);
});

it('never overwrites a target and reports the difference', function () {
    Storage::disk('media')->put('branding/s/logo.webp', 'alt');
    Storage::disk('documents-bucket')->put('branding/s/logo.webp', 'neu');

    $this->artisan('storage:move-documents')->expectsOutputToContain('differs: branding/s/logo.webp')->assertExitCode(1);

    Storage::disk('documents-bucket')->assertExists('branding/s/logo.webp', 'neu');
});

it('reports a target uploaded again after the deploy without failing', function () {
    Storage::disk('media')->put('branding/s/logo.webp', 'alt');
    touch(Storage::disk('media')->path('branding/s/logo.webp'), now()->subHour()->getTimestamp());
    Storage::disk('documents-bucket')->put('branding/s/logo.webp', 'neu');

    $this->artisan('storage:move-documents')->expectsOutputToContain('differs: branding/s/logo.webp')->assertExitCode(0);
});

it('leaves no copy of a file deleted while it was copied', function () {
    Storage::disk('media')->put('invoices/a.pdf', 'x');
    $fake = Storage::disk('documents-bucket');
    Storage::set('documents-bucket', new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
    {
        public function writeStream($path, $resource, array $options = [])
        {
            $written = parent::writeStream($path, $resource, $options);
            Storage::disk('media')->delete($path);

            return $written;
        }
    });

    $this->artisan('storage:move-documents')->assertExitCode(0);

    Storage::disk('documents-bucket')->assertMissing('invoices/a.pdf');
});

it('reports a key under an unknown prefix without copying it', function () {
    Storage::disk('media')->put('fremd/a.bin', 'x');

    $this->artisan('storage:move-documents')->expectsOutput('unknown prefix: fremd/a.bin')->assertExitCode(0);

    Storage::disk('documents-bucket')->assertMissing('fremd/a.bin');
});

it('fails while a database path is missing from the documents bucket', function () {
    DB::table('studio_settings')->update(['logo_path' => 'branding/s/logo.webp']);

    $this->artisan('storage:move-documents')
        ->expectsOutput('missing file: studio_settings.logo_path branding/s/logo.webp')
        ->assertExitCode(1);
});

it('refuses without a documents bucket or with the same endpoint and bucket', function (array $config) {
    config($config);
    Storage::disk('media')->put('invoices/a.pdf', 'x');

    $this->artisan('storage:move-documents')->assertExitCode(1);

    Storage::disk('documents-bucket')->assertMissing('invoices/a.pdf');
})->with([
    'no DOCUMENTS_BUCKET' => [['filesystems.disks.documents.driver' => 's3']],
    'same endpoint and bucket' => [['filesystems.disks.documents-bucket.bucket' => 'media', 'filesystems.disks.documents-bucket.endpoint' => 'http://rustfs:9000/']],
]);

it('writes nothing on a dry run', function () {
    Storage::disk('media')->put('invoices/a.pdf', 'x');

    $this->artisan('storage:move-documents --dry-run')->expectsOutput('would copy: invoices/a.pdf')->assertExitCode(1);
    $this->artisan('storage:move-documents --dry-run --reverse')->assertExitCode(0);

    expect(Storage::disk('documents-bucket')->allFiles())->toBe([])
        ->and(Storage::disk('media')->allFiles())->toBe(['invoices/a.pdf']);
});

it('overwrites differing bytes on the way back and deletes nothing', function () {
    Storage::disk('documents-bucket')->put('branding/s/logo.webp', 'neu');
    Storage::disk('documents-bucket')->put('invoices/neu.pdf', 'x');
    Storage::disk('media')->put('branding/s/logo.webp', 'alt');
    Storage::disk('media')->put('invoices/nur-alt.pdf', 'x');

    $this->artisan('storage:move-documents --reverse')->assertExitCode(0);

    Storage::disk('media')->assertExists('branding/s/logo.webp', 'neu');
    Storage::disk('media')->assertExists('invoices/neu.pdf', 'x');
    Storage::disk('media')->assertExists('invoices/nur-alt.pdf');
    Storage::disk('documents-bucket')->assertMissing('invoices/nur-alt.pdf');
});

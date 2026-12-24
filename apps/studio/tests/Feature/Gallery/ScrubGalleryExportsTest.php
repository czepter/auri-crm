<?php

use App\Documents\Support\DocumentStorageFailed;
use App\Documents\Support\FallbackAdapter;
use App\Gallery\Jobs\ScrubGalleryExports;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToDeleteFile;

function galleryExport(array $favorites, array $comments = []): string
{
    return json_encode(['gallery' => 'g', 'title' => 'Hochzeit', 'favorites' => $favorites, 'comments' => $comments]);
}

it('drops entries by contact id and, in old files, by a name nobody else had', function () {
    Storage::fake('documents');
    Storage::disk('documents')->put('exports/galleries/g.json', galleryExport(
        [['file' => 'a.jpg', 'by' => 'Lena', 'contact' => 'c-lena'], ['file' => 'a.jpg', 'by' => 'Max', 'contact' => 'c-max'], ['file' => 'b.jpg', 'by' => 'Lena']],
        [['file' => 'a.jpg', 'by' => 'Lena', 'body' => 'Schön'], ['file' => 'a.jpg', 'by' => null, 'contact' => null, 'body' => 'Gast']],
    ));

    ScrubGalleryExports::dispatchSync(['exports/galleries/g.json', 'exports/galleries/missing.json'], 'c-lena', hash('sha256', 'Lena'));

    $export = json_decode(Storage::disk('documents')->get('exports/galleries/g.json'), true);
    expect($export['favorites'])->toBe([['file' => 'a.jpg', 'by' => 'Max', 'contact' => 'c-max']])
        ->and($export['comments'])->toBe([['file' => 'a.jpg', 'by' => null, 'contact' => null, 'body' => 'Gast']])
        ->and($export['title'])->toBe('Hochzeit');
});

it('keeps an old entry whose name another contact also had', function () {
    Storage::fake('documents');
    Storage::disk('documents')->put('exports/galleries/g.json', $json = galleryExport([['file' => 'b.jpg', 'by' => 'Lena']]));

    ScrubGalleryExports::dispatchSync(['exports/galleries/g.json'], 'c-lena', null);

    expect(Storage::disk('documents')->get('exports/galleries/g.json'))->toBe($json);
});

it('writes the new file to the documents bucket and removes the old copy from the media bucket', function () {
    Storage::fake('media');
    Storage::fake('documents-bucket');
    config(['filesystems.disks.documents' => ['driver' => 'documents', 'primary' => 'documents-bucket', 'fallback' => 'media', 'throw' => false, 'report' => false]]);
    Storage::forgetDisk('documents');
    Storage::disk('media')->put('exports/galleries/g.json', galleryExport([['file' => 'a.jpg', 'by' => 'Lena', 'contact' => 'c-lena'], ['file' => 'a.jpg', 'by' => 'Max', 'contact' => 'c-max']]));

    ScrubGalleryExports::dispatchSync(['exports/galleries/g.json'], 'c-lena', null);

    Storage::disk('media')->assertMissing('exports/galleries/g.json');
    expect(json_decode(Storage::disk('documents-bucket')->get('exports/galleries/g.json'), true)['favorites'])
        ->toBe([['file' => 'a.jpg', 'by' => 'Max', 'contact' => 'c-max']]);
});

it('removes the old copy on the retry after a failed delete, though the new file needs no change', function () {
    $media = Storage::fake('media');
    $flaky = new class($media->path('')) extends LocalFilesystemAdapter
    {
        public bool $fail = true;

        public function delete(string $path): void
        {
            $this->fail ? throw UnableToDeleteFile::atLocation($path) : parent::delete($path);
        }
    };
    $adapter = new FallbackAdapter(Storage::fake('documents-bucket'), new FilesystemAdapter(new Filesystem($flaky), $flaky));
    Storage::set('documents', new FilesystemAdapter(new Filesystem($adapter), $adapter));
    $media->put('exports/galleries/g.json', galleryExport([['file' => 'a.jpg', 'by' => 'Lena', 'contact' => 'c-lena'], ['file' => 'a.jpg', 'by' => 'Max', 'contact' => 'c-max']]));
    $job = new ScrubGalleryExports(['exports/galleries/g.json'], 'c-lena', null);

    expect(fn () => $job->handle())->toThrow(DocumentStorageFailed::class);
    $written = Storage::disk('documents-bucket')->get('exports/galleries/g.json');
    $flaky->fail = false;
    $job->handle();

    $media->assertMissing('exports/galleries/g.json');
    expect(Storage::disk('documents-bucket')->get('exports/galleries/g.json'))->toBe($written)
        ->and(json_decode($written, true)['favorites'])->toBe([['file' => 'a.jpg', 'by' => 'Max', 'contact' => 'c-max']]);
});

it('leaves a file not yet moved alone when nothing in it is theirs', function () {
    Storage::fake('media');
    Storage::fake('documents-bucket');
    config(['filesystems.disks.documents' => ['driver' => 'documents', 'primary' => 'documents-bucket', 'fallback' => 'media', 'throw' => false, 'report' => false]]);
    Storage::forgetDisk('documents');
    Storage::disk('media')->put('exports/galleries/g.json', $json = galleryExport([['file' => 'a.jpg', 'by' => 'Max', 'contact' => 'c-max']]));

    ScrubGalleryExports::dispatchSync(['exports/galleries/g.json'], 'c-lena', null);

    expect(Storage::disk('media')->get('exports/galleries/g.json'))->toBe($json)
        ->and(Storage::disk('documents-bucket')->allFiles())->toBe([]);
});

<?php

use App\Documents\Support\DocumentStorageFailed;
use App\Documents\Support\FallbackAdapter;
use App\Gallery\Jobs\ScrubGalleryExports;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToWriteFile;

uses(RefreshDatabase::class);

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

it('empties the title only in the files it is given for that, and keeps doing so on a rerun', function () {
    Storage::fake('documents');
    Storage::disk('documents')->put('exports/galleries/g.json', galleryExport([['file' => 'b.jpg', 'by' => 'Max']]));
    Storage::disk('documents')->put('exports/galleries/other.json', $other = galleryExport([['file' => 'b.jpg', 'by' => 'Max']]));
    $job = new ScrubGalleryExports(['exports/galleries/g.json', 'exports/galleries/other.json'], 'c-lena', null, ['exports/galleries/g.json']);

    $job->handle();
    $job->handle();

    expect(json_decode(Storage::disk('documents')->get('exports/galleries/g.json'), true))
        ->toBe(['gallery' => 'g', 'title' => null, 'favorites' => [['file' => 'b.jpg', 'by' => 'Max']], 'comments' => []])
        ->and(Storage::disk('documents')->get('exports/galleries/other.json'))->toBe($other);
});

it('lands in failed_jobs once every attempt failed to write', function () {
    $root = Storage::fake('documents')->path('');
    $refusing = new class($root) extends LocalFilesystemAdapter
    {
        public function write(string $path, string $contents, Config $config): void
        {
            throw UnableToWriteFile::atLocation($path, 'refused');
        }
    };
    Storage::set('documents', new FilesystemAdapter(new Filesystem($refusing), $refusing, ['throw' => false]));
    file_put_contents($root.'g.json', galleryExport([]));
    $job = new ScrubGalleryExports(['g.json'], 'c-lena', null, ['g.json']);

    dispatch($job->onConnection('database'));

    for ($attempt = 1; $attempt <= $job->tries; $attempt++) {
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'default', '--once' => true]);
        $this->travel(1)->hours();
    }

    $failed = DB::table('failed_jobs')->sole();
    expect($failed->payload)->toContain('ScrubGalleryExports')
        ->and($failed->exception)->toContain('Cannot write g.json')
        ->and(DB::table('queue_jobs')->count())->toBe(0)
        ->and(json_decode(file_get_contents($root.'g.json'), true)['title'])->toBe('Hochzeit');
});

<?php

use App\Documents\Support\DocumentStorageFailed;
use App\Documents\Support\FallbackAdapter;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Providers\AppServiceProvider;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\GotenbergClient;
use Aws\Command;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;

uses(RefreshDatabase::class);

function s3Error(int $status): S3Exception
{
    return new S3Exception("HTTP {$status}", new Command('HeadObject'), ['response' => new Response($status)]);
}

/** @param  list<mixed>  $queue */
function mockedDisk(string $name, array $queue): MockHandler
{
    $handler = new MockHandler($queue);

    config(["filesystems.disks.{$name}" => [
        'driver' => 's3', 'key' => 'test', 'secret' => 'test', 'region' => 'eu-central-1', 'bucket' => $name,
        'handler' => $handler, 'retries' => 0, 'throw' => false, 'report' => false,
    ]]);
    Storage::forgetDisk([$name, 'documents']);

    return $handler;
}

beforeEach(function () {
    Storage::fake('media');
    Storage::fake('documents-bucket');
    config(['filesystems.disks.documents' => [
        'driver' => 'documents', 'primary' => 'documents-bucket', 'fallback' => 'media', 'throw' => false, 'report' => false,
    ]]);
    Storage::forgetDisk('documents');
});

it('falls back on a 404 from the documents bucket', function () {
    mockedDisk('documents-bucket', [s3Error(404), s3Error(404), s3Error(404)]);
    Storage::disk('media')->put('invoices/a.pdf', 'alt');

    expect(Storage::disk('documents')->exists('invoices/a.pdf'))->toBeTrue()
        ->and(Storage::disk('documents')->get('invoices/a.pdf'))->toBe('alt');
});

it('falls back on a 403 when the bucket itself answers', function () {
    $handler = mockedDisk('documents-bucket', [s3Error(403), new Result]);
    Storage::disk('media')->put('invoices/a.pdf', 'alt');

    expect(Storage::disk('documents')->exists('invoices/a.pdf'))->toBeTrue()
        ->and($handler->getLastCommand()->getName())->toBe('HeadBucket');
});

it('throws on a 403 when the bucket refuses the credentials too', function () {
    mockedDisk('documents-bucket', [s3Error(403), s3Error(403)]);
    Storage::disk('media')->put('invoices/a.pdf', 'alt');

    Storage::disk('documents')->exists('invoices/a.pdf');
})->throws(DocumentStorageFailed::class);

it('throws on a server or connection error instead of falling back', function (Closure $error) {
    mockedDisk('documents-bucket', [$error(), $error(), $error(), $error()]);
    Storage::disk('media')->put('invoices/a.pdf', 'alt');

    expect(fn () => Storage::disk('documents')->exists('invoices/a.pdf'))->toThrow(DocumentStorageFailed::class)
        ->and(fn () => Storage::disk('documents')->get('invoices/a.pdf'))->toThrow(DocumentStorageFailed::class);
})->with([
    'status 500' => [fn () => s3Error(500)],
    'connection refused' => [fn () => new AwsException('Connection refused', new Command('HeadObject'), [
        'connection_error' => true,
        'exception' => new ConnectException('Connection refused', new Request('HEAD', '/')),
    ])],
]);

it('does not render an invoice again while the documents bucket fails', function (Closure $error) {
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    $invoice = app(IssueInvoice::class)(invoiceablePlan());
    mockedDisk('documents-bucket', [$error()]);
    $this->mock(GotenbergClient::class)->shouldNotReceive('htmlToPdf');

    expect(fn () => (new RenderInvoiceJob($invoice->fresh()))->handle(app(GotenbergClient::class), app(RenderInvoicePdf::class)))
        ->toThrow(DocumentStorageFailed::class);
})->with([
    'status 500' => [fn () => s3Error(500)],
    'connection refused' => [fn () => new AwsException('Connection refused', new Command('HeadObject'), ['connection_error' => true])],
]);

it('answers null for a document that is in neither bucket', function () {
    expect(Storage::disk('documents')->exists('invoices/fehlt.pdf'))->toBeFalse()
        ->and(Storage::disk('documents')->get('invoices/fehlt.pdf'))->toBeNull()
        ->and(Storage::disk('documents')->copy('invoices/fehlt.pdf', 'invoices/neu.pdf'))->toBeFalse();
});

it('writes to the documents bucket only and lists, copies and moves across both', function () {
    $documents = Storage::disk('documents');
    Storage::disk('media')->put('invoices/alt/a.pdf', 'alt');
    $documents->put('contracts/neu/b.pdf', 'neu');

    Storage::disk('media')->assertMissing('contracts/neu/b.pdf');
    expect($documents->directories())->toEqualCanonicalizing(['invoices', 'contracts']);

    $documents->copy('invoices/alt/a.pdf', 'invoices/kopie.pdf');
    Storage::disk('documents-bucket')->assertExists('invoices/kopie.pdf', 'alt');
    Storage::disk('media')->assertMissing('invoices/kopie.pdf');

    $documents->move('invoices/alt/a.pdf', 'invoices/verschoben.pdf');
    Storage::disk('documents-bucket')->assertExists('invoices/verschoben.pdf', 'alt');
    Storage::disk('media')->assertMissing('invoices/alt/a.pdf');
});

it('deletes files and directories in both buckets', function () {
    foreach (['media', 'documents-bucket'] as $disk) {
        Storage::disk($disk)->put('invoices/s/a.pdf', 'x');
        Storage::disk($disk)->put('contracts/s/b.pdf', 'x');
    }

    Storage::disk('documents')->delete('invoices/s/a.pdf');
    Storage::disk('documents')->deleteDirectory('contracts/s');

    foreach (['media', 'documents-bucket'] as $disk) {
        expect(Storage::disk($disk)->allFiles())->toBe([]);
    }
});

it('leaves no copy behind when the move command copies during a delete', function () {
    Storage::disk('media')->put('invoices/a.pdf', 'x');
    $media = new class(Storage::disk('media')->path('')) extends LocalFilesystemAdapter
    {
        public function delete(string $path): void
        {
            if ($this->fileExists($path)) {
                Storage::disk('documents-bucket')->put($path, $this->read($path));
            }

            parent::delete($path);
        }
    };
    Storage::set('media', new FilesystemAdapter(new Filesystem($media), $media));

    Storage::disk('documents')->delete('invoices/a.pdf');

    expect(Storage::disk('media')->allFiles())->toBe([])
        ->and(Storage::disk('documents-bucket')->allFiles())->toBe([]);
});

it('tries both sides, throws when one fails and survives a retry', function (string $broken, string $healthy) {
    mockedDisk($broken, [s3Error(500), new Result]);
    Storage::disk($healthy)->put('invoices/a.pdf', 'x');

    expect(fn () => Storage::disk('documents')->delete('invoices/a.pdf'))
        ->toThrow(DocumentStorageFailed::class, "Cannot delete invoices/a.pdf on {$broken}");
    Storage::disk($healthy)->assertMissing('invoices/a.pdf');

    expect(Storage::disk('documents')->delete('invoices/a.pdf'))->toBeTrue();
})->with([['documents-bucket', 'media'], ['media', 'documents-bucket']]);

it('reads a fallback object through the S3 client', function () {
    mockedDisk('documents-bucket', [s3Error(404), s3Error(404)]);
    mockedDisk('media', [new Result(['Body' => Utils::streamFor('alt')])]);

    expect(Storage::disk('documents')->get('invoices/a.pdf'))->toBe('alt');
});

/** @return array<string, mixed> */
function filesystemsWithBucket(string $bucket): array
{
    $before = $_SERVER['DOCUMENTS_BUCKET'] ?? null;
    $_SERVER['DOCUMENTS_BUCKET'] = $bucket;

    try {
        return require config_path('filesystems.php');
    } finally {
        $_SERVER['DOCUMENTS_BUCKET'] = $before;

        if ($before === null) {
            unset($_SERVER['DOCUMENTS_BUCKET']);
        }
    }
}

it('keeps documents a plain media disk without DOCUMENTS_BUCKET', function () {
    $config = filesystemsWithBucket('');

    expect($config['disks']['documents'])->toBe($config['disks']['media'])
        ->and($config['disks']['documents']['driver'])->toBe('s3')
        ->and($config['disks'])->not->toHaveKey('documents-bucket');

    config(['filesystems.disks.documents' => config('filesystems.disks.media')]);
    Storage::forgetDisk('documents');

    expect(Storage::disk('documents')->getAdapter())->not->toBeInstanceOf(FallbackAdapter::class);
});

it('configures the fallback disk with DOCUMENTS_BUCKET', function () {
    $disks = filesystemsWithBucket('documents')['disks'];

    expect($disks['documents']['driver'])->toBe('documents')
        ->and($disks['documents-bucket']['bucket'])->toBe('documents')
        ->and($disks['documents-bucket']['url'])->toBeNull();
});

it('refuses to boot with incomplete DOCUMENTS variables', function () {
    config(['filesystems.disks.documents-bucket' => ['endpoint' => 'http://rustfs-documents:9000', 'key' => '', 'secret' => null]]);

    (new AppServiceProvider(app()))->boot();
})->throws(RuntimeException::class, 'DOCUMENTS_BUCKET is set, but these are missing: DOCUMENTS_ACCESS_KEY_ID, DOCUMENTS_SECRET_ACCESS_KEY');

<?php

use App\Crm\Models\Contact;
use App\Documents\Actions\DeleteLegacyDocument;
use App\Documents\Jobs\PurgeDocumentObjects;
use App\Documents\Models\LegacyDocument;
use App\Documents\Support\DocumentStorageFailed;
use App\Payments\Actions\DeleteImportedInvoice;
use App\Payments\Models\Invoice;
use Aws\Command;
use Aws\MockHandler;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('deletes the file only after the transaction commits', function () {
    Storage::fake('documents');
    Storage::disk('documents')->put('legacy-documents/a.pdf', 'x');
    $document = LegacyDocument::factory()->for(Contact::factory())->create(['file_path' => 'legacy-documents/a.pdf']);

    DB::transaction(function () use ($document) {
        app(DeleteLegacyDocument::class)($document);
        Storage::disk('documents')->assertExists('legacy-documents/a.pdf');
    });

    Storage::disk('documents')->assertMissing('legacy-documents/a.pdf');
});

it('dispatches nothing for an empty path list', function () {
    Queue::fake();

    app(DeleteImportedInvoice::class)(Invoice::forceCreate([
        'number' => '2019-0114', 'issued_at' => '2019-06-21 12:00:00+00', 'imported_at' => now(),
        'tax_lines' => [['rate' => 1900, 'net' => 100, 'vat' => 19]],
    ]));

    Queue::assertNotPushed(PurgeDocumentObjects::class);
});

it('throws when the disk only answers false', function () {
    config(['filesystems.disks.documents' => [
        'driver' => 's3', 'key' => 'test', 'secret' => 'test', 'region' => 'eu-central-1', 'bucket' => 'documents',
        'handler' => new MockHandler([new S3Exception('HTTP 500', new Command('DeleteObject'), ['response' => new Response(500)])]),
        'retries' => 0, 'throw' => false, 'report' => false,
    ]]);
    Storage::forgetDisk('documents');

    (new PurgeDocumentObjects(['legacy-documents/a.pdf']))->handle();
})->throws(DocumentStorageFailed::class, 'Cannot delete legacy-documents/a.pdf');

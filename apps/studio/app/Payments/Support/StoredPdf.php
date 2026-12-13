<?php

namespace App\Payments\Support;

use App\Payments\Jobs\RenderCreditNoteJob;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class StoredPdf
{
    public static function response(Invoice|CreditNote $document, string $name): StreamedResponse
    {
        $disk = Storage::disk('s3');

        // A PDF written to the container-local disk before eb324978 is gone;
        // the render job re-renders it from the frozen merge data.
        if ($document->pdf_path === null || ! $disk->exists($document->pdf_path)) {
            $document instanceof Invoice
                ? RenderInvoiceJob::dispatchSync($document)
                : RenderCreditNoteJob::dispatchSync($document);
            $document->refresh();
        }

        abort_if($document->pdf_path === null || ! $disk->exists($document->pdf_path), 404);

        return $disk->response($document->pdf_path, $name);
    }
}

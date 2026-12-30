<?php

namespace App\Payments\Support;

use App\Payments\Jobs\RenderCreditNoteJob;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class StoredPdf
{
    public static function response(Invoice|CreditNote $document, string $name): StreamedResponse
    {
        $disk = Storage::disk('documents');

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

    /**
     * The invoice PDF for a mail, rendered first where it is missing. Null rather
     * than an exception: the S3-compatible store answers 403 where AWS would say
     * 404, and Flysystem's existence check throws on anything but 404 (AURIC-77).
     */
    public static function contents(Invoice $invoice): ?string
    {
        if ($invoice->isImported()) {
            return null;
        }

        try {
            $pdf = self::read($invoice);

            if ($pdf === null) {
                RenderInvoiceJob::dispatchSync($invoice);
                $invoice->refresh();
                $pdf = self::read($invoice);
            }

            return $pdf;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    public static function creditNoteContents(CreditNote $creditNote): ?string
    {
        if ($creditNote->isImported()) {
            return null;
        }

        try {
            $pdf = self::read($creditNote);

            if ($pdf === null) {
                RenderCreditNoteJob::dispatchSync($creditNote);
                $creditNote->refresh();
                $pdf = self::read($creditNote);
            }

            return $pdf;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private static function read(Invoice|CreditNote $document): ?string
    {
        return $document->pdf_path === null ? null : Storage::disk('documents')->get($document->pdf_path);
    }
}

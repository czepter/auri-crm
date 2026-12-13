<?php

namespace App\Payments\Support;

use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;

final class PdfFilename
{
    public static function for(Invoice|CreditNote $document): string
    {
        $invoice = $document instanceof Invoice ? $document : $document->invoice;

        $parts = [
            $document instanceof Invoice ? 'Rechnung' : 'Gutschrift',
            $document->number,
            $invoice?->contact?->name,
        ];

        return collect($parts)
            ->map(fn (?string $part) => trim((string) preg_replace(['/[^\p{L}\p{N}._\s-]+/u', '/[\s-]+/u'], ['', '-'], (string) $part), '-.'))
            ->filter()
            ->implode('_').'.pdf';
    }
}

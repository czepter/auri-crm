<?php

use App\Crm\Models\Contact;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Support\PdfFilename;

function invoiceFor(?string $contactName): Invoice
{
    $invoice = new Invoice(['number' => 'RE-2026-5']);
    $invoice->setRelation('contact', $contactName === null ? null : new Contact(['name' => $contactName]));

    return $invoice;
}

it('names an invoice by type, number and contact', function () {
    expect(PdfFilename::for(invoiceFor('Marie Fuhrmann')))->toBe('Rechnung_RE-2026-5_Marie-Fuhrmann.pdf')
        ->and(PdfFilename::for(invoiceFor('Jörg  Müller / Söhne')))->toBe('Rechnung_RE-2026-5_Jörg-Müller-Söhne.pdf');
});

it('names a credit note after its invoice contact', function () {
    $note = new CreditNote(['number' => 'GS-2026-1']);
    $note->setRelation('invoice', invoiceFor('Marie Fuhrmann'));

    expect(PdfFilename::for($note))->toBe('Gutschrift_GS-2026-1_Marie-Fuhrmann.pdf');
});

it('drops the name part without a contact', function () {
    expect(PdfFilename::for(invoiceFor(null)))->toBe('Rechnung_RE-2026-5.pdf');
});

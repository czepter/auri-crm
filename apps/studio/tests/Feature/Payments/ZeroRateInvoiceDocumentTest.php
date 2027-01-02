<?php

use App\Crm\Models\Contact;
use App\Documents\Support\DocumentMergeData;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Enums\SettledVia;
use App\Payments\Support\InvoiceDocument;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

it('shows net and vat rows when a 0 % position is the largest position on a standard-vat invoice and credit note', function () {
    app(UpdateStudioSetting::class)('zero_rate_note', 'Steuerfrei nach Vorgabe.', null);
    $contact = Contact::factory()->create();
    $invoice = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [
            ['title' => 'Steuerfreie Auslage', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 0],
            ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => 1900],
            ['title' => 'Fotobuch', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
        ],
        now()->addDays(14)->toDateString(),
    )->fresh(['items.installment', 'installments', 'contact']);

    $merge = app(InvoiceMergeData::class)->forInvoice($invoice);
    $document = InvoiceDocument::forInvoice($invoice, $merge);

    expect($document->smallBusiness)->toBeFalse()
        ->and($document->summaryRows())->toBe([
            ['Netto', DocumentMergeData::money(130_000), false],
            ["Umsatzsteuer 0\u{00A0}%", DocumentMergeData::money(0), false],
            ["Umsatzsteuer 19\u{00A0}%", DocumentMergeData::money(3_800), false],
            ["Umsatzsteuer 7\u{00A0}%", DocumentMergeData::money(700), false],
            ['Gesamtbetrag', DocumentMergeData::money(134_500), true],
        ]);

    $html = app(RenderInvoicePdf::class)->forInvoice($invoice);
    expect($html)
        ->toContain('Netto')
        ->toContain("Umsatzsteuer 0\u{00A0}%")
        ->toContain("Umsatzsteuer 19\u{00A0}%")
        ->toContain("Umsatzsteuer 7\u{00A0}%");

    app(MarkInstallmentPaid::class)($invoice->installments()->sole(), SettledVia::Transfer, now()->toDateString(), null);
    $creditNote = app(IssueCreditNote::class)($invoice->fresh(), 10_000, 'Korrektur');
    $cnMerge = app(InvoiceMergeData::class)->forInvoice($invoice->fresh(['items.installment', 'installments', 'creditNotes', 'contact']), $creditNote);
    $cnDocument = InvoiceDocument::forCreditNote($creditNote, $cnMerge);
    $cnFigures = InvoiceFigures::forInvoice($invoice->fresh(['items.installment', 'installments']))->share(10_000);

    expect($cnDocument->smallBusiness)->toBeFalse()
        ->and($cnDocument->summaryRows())->toBe([
            ['Netto', '−'.DocumentMergeData::money($cnFigures->net), false],
            ["Umsatzsteuer 0\u{00A0}%", '−'.DocumentMergeData::money($cnFigures->rates[0]['vat']), false],
            ["Umsatzsteuer 19\u{00A0}%", '−'.DocumentMergeData::money($cnFigures->rates[1]['vat']), false],
            ["Umsatzsteuer 7\u{00A0}%", '−'.DocumentMergeData::money($cnFigures->rates[2]['vat']), false],
            ['Gesamtbetrag', '−'.DocumentMergeData::money(10_000), true],
        ]);
});

it('does not treat a standard-vat invoice with only a 0 % position as small business', function () {
    app(UpdateStudioSetting::class)('zero_rate_note', 'Steuerfrei nach Vorgabe.', null);
    $contact = Contact::factory()->create();
    $invoice = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [['title' => 'Steuerfreie Leistung', 'quantity' => 1, 'unit_price' => 50_000, 'vat_rate' => 0]],
        now()->addDays(14)->toDateString(),
    )->fresh(['items.installment', 'installments', 'contact']);

    $merge = app(InvoiceMergeData::class)->forInvoice($invoice);
    $document = InvoiceDocument::forInvoice($invoice, $merge);

    expect($document->smallBusiness)->toBeFalse()
        ->and($document->vatNote)->toBe('Steuerfrei nach Vorgabe.')
        ->and($document->summaryRows())->toBe([
            ['Netto', DocumentMergeData::money(50_000), false],
            ["Umsatzsteuer 0\u{00A0}%", DocumentMergeData::money(0), false],
            ['Gesamtbetrag', DocumentMergeData::money(50_000), true],
        ]);
});

it('still renders a single Gesamtbetrag without Netto or USt under § 19 small_business', function () {
    $note = 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.';
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', $note, null);

    $contact = Contact::factory()->create();
    $invoice = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 50_000, 'vat_rate' => 1900]],
        now()->addDays(14)->toDateString(),
    )->fresh(['items.installment', 'installments', 'contact']);

    $merge = app(InvoiceMergeData::class)->forInvoice($invoice);
    $document = InvoiceDocument::forInvoice($invoice, $merge);

    expect($document->smallBusiness)->toBeTrue()
        ->and($document->vatNote)->toBe($note)
        ->and($document->summaryRows())->toBe([
            ['Gesamtbetrag', DocumentMergeData::money(50_000), true],
        ]);
});

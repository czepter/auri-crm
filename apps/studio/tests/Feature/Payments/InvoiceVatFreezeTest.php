<?php

use App\Crm\Models\Contact;
use App\Documents\Support\DocumentMergeData;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::store('redis')->flush();
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

it('keeps 0% VAT and the § 19 note on a standalone free-position invoice and its credit note after switching to standard VAT', function () {
    $note = 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.';
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', $note, null);

    $contact = Contact::factory()->create();
    $invoice = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [['title' => 'Print-Nachbestellung', 'quantity' => 2, 'unit_price' => 15_000, 'vat_rate' => 1900]],
        now()->addDays(14)->toDateString(),
    );

    expect($invoice->vat_mode)->toBe('small_business')
        ->and($invoice->vat_rate)->toBe(0)
        ->and($invoice->vat_note)->toBe($note);

    app(MarkInstallmentPaid::class)($invoice->installments()->sole(), SettledVia::Transfer, now()->toDateString(), null);

    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    $fresh = $invoice->fresh(['items.installment', 'installments', 'creditNotes', 'contact']);
    $figures = InvoiceFigures::forInvoice($fresh);

    expect($figures->gross)->toBe(30_000)
        ->and($figures->net)->toBe(30_000)
        ->and($figures->vat)->toBe(0)
        ->and($figures->rate)->toBe(0)
        ->and($figures->vatNote)->toBe($note);

    $detail = InvoiceDetailData::fromModel($fresh);
    expect($detail->gross)->toBe(30_000)
        ->and($detail->vat)->toBe(0)
        ->and($detail->items[0]['gross'])->toBe(30_000);

    $creditNote = app(IssueCreditNote::class)($fresh, 15_000, 'Ein Print storniert');
    $merge = app(InvoiceMergeData::class)->forInvoice($fresh->fresh(['items.installment', 'installments', 'creditNotes', 'contact']), $creditNote);

    expect($merge['invoice']['vat'])->toBe(DocumentMergeData::money(0))
        ->and($merge['invoice']['vatNote'])->toBe($note)
        ->and($merge['invoice']['lines'][0]['vatRate'])->toBe('')
        ->and($merge['creditNote']['net'])->toBe(DocumentMergeData::money(15_000))
        ->and($merge['creditNote']['vat'])->toBe(DocumentMergeData::money(0))
        ->and($merge['creditNote']['vatRate'])->toBe('0 %')
        ->and($merge['creditNote']['vatNote'])->toBe($note);
});

it('keeps frozen VAT on a quote-less plan invoice after switching from small_business to standard', function () {
    $note = 'Steuerfrei nach § 19 UStG.';
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', $note, null);

    $project = bookedContactProject();
    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 50_000]);
    $installment = PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 50_000,
        'due_on' => now()->addDays(14)->toDateString(),
    ]);
    $invoice = app(IssueInvoice::class)($installment);

    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    $figures = InvoiceFigures::forInvoice($invoice->fresh(['items', 'installments', 'case']));

    expect($figures->gross)->toBe(50_000)
        ->and($figures->net)->toBe(50_000)
        ->and($figures->vat)->toBe(0)
        ->and($figures->rate)->toBe(0)
        ->and($figures->vatNote)->toBe($note);
});

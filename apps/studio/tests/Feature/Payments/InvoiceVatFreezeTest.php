<?php

use App\Crm\Models\Contact;
use App\Documents\Support\DocumentMergeData;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\InvoiceDocument;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Payments\Support\MergeDataSnapshot;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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

    app(MarkInstallmentPaid::class)($invoice->installments()->sole(), SettledVia::Transfer, now()->toDateString(), null);

    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    $fresh = $invoice->fresh(['items.installment', 'installments', 'creditNotes', 'contact']);
    $figures = InvoiceFigures::forInvoice($fresh);

    expect($figures->gross)->toBe(30_000)
        ->and($figures->net)->toBe(30_000)
        ->and($figures->vat)->toBe(0)
        ->and($figures->rate)->toBe(0)
        ->and($figures->smallBusiness)->toBeTrue()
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

it('keeps standard VAT on an issued invoice after switching the studio to small_business', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    $contact = Contact::factory()->create();
    $invoice = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [['title' => 'Print-Nachbestellung', 'quantity' => 1, 'unit_price' => 10_000]],
        now()->addDays(14)->toDateString(),
    );

    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', '§ 19 UStG', null);

    $fresh = $invoice->fresh(['items.installment', 'installments', 'contact']);
    $figures = InvoiceFigures::forInvoice($fresh);
    $merge = app(InvoiceMergeData::class)->forInvoice($fresh);
    $document = InvoiceDocument::forInvoice($fresh, $merge);

    expect($figures->gross)->toBe(11_900)
        ->and($figures->net)->toBe(10_000)
        ->and($figures->vat)->toBe(1_900)
        ->and($figures->rate)->toBe(1900)
        ->and($document->smallBusiness)->toBeFalse()
        ->and($document->vatNote)->toBe('');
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

it('freezes the accepted quote VAT snapshot and item net price on a rate invoice issued after switching to small_business', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    $project = bookedContactProject();
    $quote = Quote::factory()->for($project, 'case')->create([
        'status' => QuoteStatus::Draft,
    ]);
    $quote->items()->create(['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 10_000, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 11_900]);
    $installment = PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 11_900,
        'due_on' => now()->addDays(14)->toDateString(),
        'quote_id' => $quote->id,
    ]);

    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', '§ 19 UStG', null);

    $invoice = app(IssueInvoice::class)($installment)->fresh(['items.installment', 'installments', 'case']);
    $figures = InvoiceFigures::forInvoice($invoice);

    expect($invoice->vat_mode)->toBe('standard')
        ->and($invoice->vat_rate)->toBe(1900)
        ->and($invoice->vat_note)->toBeNull()
        ->and($invoice->items->sole()->unit_price)->toBe(10_000)
        ->and($figures->net)->toBe(10_000)
        ->and($figures->vat)->toBe(1_900);
});

it('keeps 19 % VAT on an accepted standard quote rate when combined with a free position after switching to small_business', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    $project = bookedContactProject();
    $quote = Quote::factory()->for($project, 'case')->create([
        'status' => QuoteStatus::Draft,
    ]);
    $quote->items()->create(['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 10_000, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 11_900]);
    $first = PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 5_950,
        'due_on' => now()->addDays(14)->toDateString(),
        'quote_id' => $quote->id,
        'sort_order' => 0,
    ]);
    PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 5_950,
        'due_on' => now()->addDays(30)->toDateString(),
        'quote_id' => $quote->id,
        'sort_order' => 1,
    ]);

    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', '§ 19 UStG', null);

    $invoice = app(IssueInvoice::class)->positions(
        $project->primaryContact(),
        $project,
        [
            ['title' => 'Anzahlung', 'installment' => $first],
            ['title' => 'Versand', 'quantity' => 1, 'unit_price' => 1_000],
        ],
        now()->addDays(14)->toDateString(),
    )->fresh(['items.installment', 'installments', 'case', 'contact']);

    $figures = InvoiceFigures::forInvoice($invoice);
    $merge = app(InvoiceMergeData::class)->forInvoice($invoice);
    $document = InvoiceDocument::forInvoice($invoice, $merge);

    expect($invoice->items->firstWhere('payment_installment_id', $first->id)->unit_price)->toBe(5_000)
        ->and($figures->vat)->toBe(950)
        ->and($figures->smallBusiness)->toBeFalse()
        ->and($document->smallBusiness)->toBeFalse()
        ->and($merge['invoice']['lines'][0]['vatRate'])->toBe('19 %');
});

it('keeps smallBusiness from a legacy JSON snapshot when invoices.vat_mode is NULL and studio settings flip', function () {
    $note = 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.';
    $contact = Contact::factory()->create();

    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', $note, null);
    $smallBiz = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [['title' => 'Altbestand §19', 'quantity' => 1, 'unit_price' => 20_000]],
        now()->addDays(14)->toDateString(),
    );
    $smallBizPath = "invoices/{$smallBiz->tenant_id}/{$smallBiz->public_id}.pdf";
    $smallBizSnap = app(InvoiceMergeData::class)->forInvoice($smallBiz->fresh(['items.installment', 'installments', 'contact']));
    unset($smallBizSnap['invoice']['smallBusiness']);
    Storage::disk('documents')->put(MergeDataSnapshot::pathFor($smallBizPath), json_encode($smallBizSnap));
    DB::table('invoices')->where('id', $smallBiz->id)->update(['vat_mode' => null, 'vat_rate' => null, 'vat_note' => null, 'pdf_path' => $smallBizPath]);

    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
    $smallBizHtml = app(RenderInvoicePdf::class)->forInvoice($smallBiz->fresh(['items.installment', 'installments', 'contact']), snapshotPath: $smallBizPath);

    expect($smallBizHtml)->not->toContain("Umsatzsteuer 0\u{00A0}%")
        ->and($smallBizHtml)->toContain($note);

    $standard = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [['title' => 'Altbestand 19 %', 'quantity' => 1, 'unit_price' => 20_000]],
        now()->addDays(14)->toDateString(),
    );
    $standardPath = "invoices/{$standard->tenant_id}/{$standard->public_id}.pdf";
    $standardSnap = app(InvoiceMergeData::class)->forInvoice($standard->fresh(['items.installment', 'installments', 'contact']));
    unset($standardSnap['invoice']['smallBusiness']);
    Storage::disk('documents')->put(MergeDataSnapshot::pathFor($standardPath), json_encode($standardSnap));
    DB::table('invoices')->where('id', $standard->id)->update(['vat_mode' => null, 'vat_rate' => null, 'vat_note' => null, 'pdf_path' => $standardPath]);

    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    $standardHtml = app(RenderInvoicePdf::class)->forInvoice($standard->fresh(['items.installment', 'installments', 'contact']), snapshotPath: $standardPath);

    expect($standardHtml)->toContain('Netto')
        ->and($standardHtml)->toContain("Umsatzsteuer 19\u{00A0}%");
});

it('enforces database check constraints on invoices vat_mode and vat_rate', function () {
    $contact = Contact::factory()->create();
    $invoice = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [['title' => 'Check', 'quantity' => 1, 'unit_price' => 10_000]],
        now()->addDays(14)->toDateString(),
    );

    expect(fn () => DB::table('invoices')->where('id', $invoice->id)->update(['vat_mode' => 'invalid']))
        ->toThrow(QueryException::class);

    expect(fn () => DB::table('invoices')->where('id', $invoice->id)->update(['vat_rate' => -1]))
        ->toThrow(QueryException::class);

    expect(fn () => DB::table('invoices')->where('id', $invoice->id)->update(['vat_rate' => 10_001]))
        ->toThrow(QueryException::class);
});

it('keeps smallBusiness true on a legacy § 19 Endrechnung snapshot without vat_note or smallBusiness key', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', '', null);

    $project = bookedContactProject();
    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Draft]);
    $quote->items()->create(['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 40_000, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 40_000]);
    $finalRate = PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 40_000,
        'due_on' => now()->addDays(14)->toDateString(),
        'quote_id' => $quote->id,
    ]);

    $invoice = app(IssueInvoice::class)($finalRate)->fresh(['items.installment', 'installments.plan', 'installments.quote', 'case', 'contact']);
    $path = "invoices/{$invoice->tenant_id}/{$invoice->public_id}.pdf";
    $snap = app(InvoiceMergeData::class)->forInvoice($invoice);
    unset($snap['invoice']['smallBusiness']);
    $snap['invoice']['vatNote'] = '';
    Storage::disk('documents')->put(MergeDataSnapshot::pathFor($path), json_encode($snap));
    DB::table('invoices')->where('id', $invoice->id)->update(['vat_mode' => null, 'vat_rate' => null, 'vat_note' => null, 'pdf_path' => $path]);

    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    $fresh = $invoice->fresh(['items.installment', 'installments.plan', 'installments.quote', 'case', 'contact']);
    $document = InvoiceDocument::forInvoice($fresh, $snap);
    $html = app(RenderInvoicePdf::class)->forInvoice($fresh, snapshotPath: $path);

    expect($snap['invoice']['lines'][0]['vatRate'])->toBe('0 %')
        ->and($document->smallBusiness)->toBeTrue()
        ->and($document->summaryRows())->toBe([['Gesamtbetrag', DocumentMergeData::money(40_000), true]])
        ->and($html)->not->toContain("Umsatzsteuer 0\u{00A0}%")
        ->and($html)->not->toContain('Netto');
});

it('handles empty positions in IssueInvoice::positions without crashing on picked first', function () {
    $contact = Contact::factory()->create();

    $invoice = app(IssueInvoice::class)->positions($contact, null, [], null);

    expect($invoice->exists)->toBeTrue()
        ->and($invoice->items)->toBeEmpty();
});

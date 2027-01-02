<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Shoot;
use App\Models\StudioSettings;
use App\Payments\Actions\DateTickedInstallment;
use App\Payments\Actions\ImportCreditNote;
use App\Payments\Actions\ImportInvoice;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Actions\UndoInstallmentPayment;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\InvoiceDocument;
use App\Payments\Support\InvoiceMergeData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Support\GotenbergClient;
use App\Support\Surface;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::PORTAL);
    Cache::store('redis')->flush();
    // T-08's "see payment status" switch gates this page as it gates the
    // plan screen it is reached from — see CapabilitySwitchesTest.
    StudioSettings::query()->update([
        'portal_payment_status_enabled' => true,
        'tax_number' => '22/123/45678',
    ]);
});

/** @return array{0: ClientCase, 1: Contact, 2: Invoice} */
function portalIssuedInvoice(): array
{
    Storage::fake('documents');
    Bus::fake();

    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create(['street' => 'Gartenweg 4', 'postcode' => '22765', 'city' => 'Hamburg']);
    $project->attachContact($contact, CaseContactRole::Primary);

    markBooked($project);
    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 100_000]);
    $installment = PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 100_000,
        'due_on' => now()->addWeek()->toDateString(),
    ]);

    return [$project, $contact, app(IssueInvoice::class)($installment)->fresh()];
}

it('404s the page for a contact who cannot see the project', function () {
    [$project, , $invoice] = portalIssuedInvoice();

    $this->actingAs(Contact::factory()->create(), 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}")
        ->assertNotFound();
});

it('404s the page for a rate that was never issued', function () {
    [$project, $contact] = portalIssuedInvoice();

    $sibling = PaymentInstallment::factory()
        ->for($project->paymentPlan, 'plan')
        ->create(['amount' => 0, 'due_on' => now()->addMonth()->toDateString()]);

    $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$sibling->public_id}")
        ->assertNotFound();
});

it('renders the invoice PDF on download when none is stored', function () {
    [$project, $contact, $invoice] = portalIssuedInvoice();
    Bus::getFacadeRoot()->except(RenderInvoiceJob::class);
    $this->mock(GotenbergClient::class)->shouldReceive('htmlToPdf')->once()->andReturn('%PDF-1.4 fake');

    $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}/rechnung")
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    Storage::disk('documents')->assertExists($invoice->fresh()->pdf_path);
});

it('serves no imported invoice in the plan, the page or the PDF', function () {
    [$project, $contact] = portalIssuedInvoice();
    $import = app(ImportInvoice::class)(
        ['number' => '2019-0114', 'issued_on' => '2019-06-21', 'total' => 119_000, 'vat_rate' => 1900],
        $contact,
        $project,
        null,
    );

    $plan = $this->actingAs($contact, 'portal')->get("/projekte/{$project->public_id}/zahlungen")->assertOk()->viewData('page')['props']['plan'];

    expect(collect($plan['installments'])->pluck('id')->all())->not->toContain($import->installments->first()->public_id);
    $this->get("/projekte/{$project->public_id}/zahlungen/{$import->public_id}")->assertNotFound();
    $this->get("/projekte/{$project->public_id}/zahlungen/{$import->public_id}/pdf")->assertNotFound();
});

it('serves no credit note of an imported invoice', function () {
    [$project, $contact] = portalIssuedInvoice();
    $import = app(ImportInvoice::class)(
        ['number' => '2019-0114', 'issued_on' => '2019-06-21', 'total' => 119_000, 'vat_rate' => 1900],
        $contact,
        $project,
        null,
    );
    $note = app(ImportCreditNote::class)($import, ['number' => 'GS-1', 'issued_on' => '2019-08-02', 'amount' => 1_000], legacyPdf());

    $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$import->public_id}/gutschrift/{$note->public_id}")
        ->assertNotFound();
});

// --- Die Seite aus den Daten der ausgestellten Rechnung ------------------

/** @return array{0: ClientCase, 1: Contact, 2: Invoice} An Endrechnung over an accepted quote. */
function portalFinalInvoice(bool $frozen): array
{
    [$project, $contact] = portalIssuedInvoice();
    $project->paymentPlan->installments()->delete();

    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft]);
    $quote->items()->create(['title' => 'Hochzeitsreportage', 'quantity' => 1, 'unit_price' => 100_000, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $installment = PaymentInstallment::factory()->for($project->paymentPlan, 'plan')->create([
        'amount' => $quote->fresh()->gross(),
        'due_on' => now()->addWeek()->toDateString(),
    ]);
    $invoice = app(IssueInvoice::class)($installment)->fresh();

    if ($frozen) {
        $path = "invoices/{$invoice->tenant_id}/{$invoice->public_id}.pdf";
        app(RenderInvoicePdf::class)->forInvoice($invoice, snapshotPath: $path);
        $invoice->update(['pdf_path' => $path]);
    }

    // Query builder: an accepted quote's lines cannot change through the model.
    QuoteItem::query()->where('quote_id', $quote->id)->update(['title' => 'Nachträglich geändert']);

    return [$project, $contact, $invoice->fresh()];
}

function portalInvoicePage(Contact $contact, ClientCase $project, Invoice $invoice): array
{
    return test()->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
}

/** @return list<array{0: string, 1: string}> the header rows that date the supply */
function serviceRows(Invoice $invoice): array
{
    $rows = InvoiceDocument::forInvoice($invoice->fresh(), app(InvoiceMergeData::class)->forInvoice($invoice->fresh()))->metaRows;

    return array_values(array_filter($rows, fn (array $row) => in_array($row[0], ['Leistungszeitraum', 'Zahlungseingang'], true)));
}

it('shows the lines frozen with the issued invoice, not what the quote says now', function () {
    [$project, $contact, $invoice] = portalFinalInvoice(frozen: true);

    $props = portalInvoicePage($contact, $project, $invoice);

    expect(collect($props['invoice']['lines'])->pluck('title')->all())->toBe(['Hochzeitsreportage'])
        ->and($props['invoice']['statusLabel'])->toBe('Offen')
        ->and($props['invoice']['hasDocument'])->toBeTrue();
});

it('builds the page live when the snapshot cannot be read', function () {
    [$project, $contact, $invoice] = portalFinalInvoice(frozen: true);
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('get')->andThrow(new RuntimeException('403'));
    Storage::set('documents', $disk);

    $props = portalInvoicePage($contact, $project, $invoice);

    expect(collect($props['invoice']['lines'])->pluck('title')->all())->toBe(['Nachträglich geändert']);
});

it('keeps the status live on a frozen invoice once it is paid', function () {
    [$project, $contact, $invoice] = portalFinalInvoice(frozen: true);
    StudioSettings::query()->update(['payments_stripe_enabled' => true]);
    Cache::store('redis')->flush();

    expect(portalInvoicePage($contact, $project, $invoice)['payInstallmentId'])->not->toBeNull();

    app(MarkInstallmentPaid::class)($invoice->installments->first(), SettledVia::Transfer, today()->toDateString(), null);

    $props = portalInvoicePage($contact, $project, $invoice);

    expect($props['invoice']['statusLabel'])->toBe('Bezahlt')
        ->and($props['payInstallmentId'])->toBeNull()
        ->and(collect($props['invoice']['lines'])->pluck('title')->all())->toBe(['Hochzeitsreportage']);
});

it('keeps Leistungszeitraum unchanged when paid_on is backfilled after issue without PDF or with a pre-v0.9.5 PDF', function (bool $preSnapshotPdf) {
    $this->travelTo('2026-08-20 10:00:00');
    [$project, $contact, $invoice] = portalIssuedInvoice();
    Shoot::factory()->for($project, 'case')->create(['date' => '2026-09-15', 'is_primary' => true]);
    $invoice->forceFill(['service_on' => '2026-09-15'])->save();
    $rate = $invoice->installments()->sole();
    $rate->update(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => null, 'paid_amount' => 0, 'settled_via' => null]);

    if ($preSnapshotPdf) {
        // Pre-v0.9.5: PDF file exists on disk without a .json snapshot beside it.
        $path = "invoices/{$invoice->tenant_id}/{$invoice->public_id}.pdf";
        Storage::disk('documents')->put($path, '%PDF-1.4 pre-0.9.5');
        $invoice->update(['pdf_path' => $path]);
    }

    $rows = fn () => collect(portalInvoicePage($contact, $project, $invoice->fresh())['invoice']['metaRows'])
        ->whereIn(0, ['Leistungszeitraum', 'Zahlungseingang'])->values()->all();
    expect($rows())->toBe([['Leistungszeitraum', '15.09.2026']]);

    // Backfill a payment date lying before issued_at.
    $this->travelTo('2026-08-25 10:00:00');
    app(DateTickedInstallment::class)($rate->fresh(), '2026-07-14');

    $pdfHtml = app(RenderInvoicePdf::class)->forInvoice($invoice->fresh(['items.installment', 'installments', 'contact', 'case']));

    expect($rows())->toBe([['Leistungszeitraum', '15.09.2026']])
        ->and($pdfHtml)->toContain('15.09.2026')
        ->and($pdfHtml)->not->toContain('14.07.2026');
})->with(['without PDF' => false, 'pre-v0.9.5 PDF without snapshot' => true]);

it('does not change Leistungszeitraum on an imported invoice when a payment is recorded later', function () {
    $this->travelTo('2026-08-20 10:00:00');
    [$project, $contact] = portalIssuedInvoice();
    Shoot::factory()->for($project, 'case')->create(['date' => '2026-09-15', 'is_primary' => true]);

    $import = app(ImportInvoice::class)(
        ['number' => '2026-IMP-781', 'issued_on' => '2026-08-10', 'due_on' => '2026-09-01', 'total' => 119_000, 'vat_rate' => 1900],
        $contact,
        $project,
        null,
    );

    $before = serviceRows($import);

    $this->travelTo('2026-08-25 10:00:00');
    app(MarkInstallmentPaid::class)($import->installments()->sole(), SettledVia::Transfer, '2026-08-05', null);

    expect($before)->toBe([['Leistungszeitraum', '15.09.2026']])
        ->and(serviceRows($import))->toBe($before);
});

it('hides Zahlbar bis on paid invoices in Portal and newly rendered PDF while keeping already-sent PDFs untouched', function () {
    $this->travelTo('2026-08-20 10:00:00');
    [$project, $contact, $invoice] = portalFinalInvoice(frozen: true);
    $sentPdfPath = $invoice->pdf_path;
    Storage::disk('documents')->put($sentPdfPath, '%PDF-1.4 original-sent-with-due-date');
    $invoice->update(['sent_at' => now()]);

    // While unpaid, Portal shows both Fällig am and Zahlbar bis.
    $unpaidProps = portalInvoicePage($contact, $project, $invoice->fresh())['invoice'];
    expect(collect($unpaidProps['metaRows'])->pluck(0)->all())->toContain('Fällig am')
        ->and(collect($unpaidProps['paymentLines'])->contains(fn (string $line) => str_contains($line, 'Zahlbar bis')))->toBeTrue();

    // Mark invoice paid.
    app(MarkInstallmentPaid::class)($invoice->installments()->sole(), SettledVia::Transfer, '2026-08-20', 'REF-791');

    // Portal page hides Fällig am and Zahlbar bis live, even with a frozen snapshot.
    $paidProps = portalInvoicePage($contact, $project, $invoice->fresh())['invoice'];
    expect(collect($paidProps['metaRows'])->pluck(0)->all())->not->toContain('Fällig am')
        ->and($paidProps['paymentLines'])->toBe([])
        // Already-sent PDF file stays completely unchanged.
        ->and(Storage::disk('documents')->get($sentPdfPath))->toBe('%PDF-1.4 original-sent-with-due-date');

    // Newly rendered PDF of a paid invoice omits Fällig am and Zahlbar bis.
    $freshPdfHtml = app(RenderInvoicePdf::class)->forInvoice($invoice->fresh(['items.installment', 'installments', 'contact', 'case']));
    expect($freshPdfHtml)->not->toContain('Zahlbar bis')
        ->and($freshPdfHtml)->not->toContain('Fällig am');
});

it('keeps Leistungszeitraum unchanged when paid_on_changed moves a post-issue date before issued_at, and preserves pre-issue date on typo fix', function () {
    $this->travelTo('2026-08-20 10:00:00');
    [$project, $contact, $invoice] = portalIssuedInvoice();
    Shoot::factory()->for($project, 'case')->create(['date' => '2026-09-15', 'is_primary' => true]);
    $invoice->forceFill(['service_on' => '2026-09-15'])->save();
    $rate = $invoice->installments()->sole();

    // Case A: paid_on was after issued_at (no Leistungszeitraum override); editing it to before issued_at must NOT rewrite Leistungszeitraum.
    $rate->update(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => '2026-08-25', 'paid_amount' => $rate->amount, 'settled_via' => null]);
    $this->travelTo('2026-08-26 10:00:00');
    app(DateTickedInstallment::class)($rate->fresh(), '2026-07-14');

    expect(serviceRows($invoice))->toBe([['Leistungszeitraum', '15.09.2026']]);

    // Case B: rate was paid BEFORE issue (08.08.2026); fixing a typo to 09.08.2026 keeps the at-issue Zahlungseingang (08.08.2026).
    $this->travelTo('2026-08-20 10:00:00');
    [$project2, , $invoice2] = portalIssuedInvoice();
    Shoot::factory()->for($project2, 'case')->create(['date' => '2026-09-15', 'is_primary' => true]);
    $invoice2->forceFill(['service_on' => '2026-09-15'])->save();
    $rate2 = $invoice2->installments()->sole();
    $rate2->update(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => '2026-08-08', 'paid_amount' => $rate2->amount, 'settled_via' => null]);

    $this->travelTo('2026-08-26 10:00:00');
    app(DateTickedInstallment::class)($rate2->fresh(), '2026-08-09');

    expect(serviceRows($invoice2))->toBe([['Zahlungseingang', '08.08.2026']]);
});

it('keeps Leistungszeitraum unchanged when an imported invoice is marked paid within the exact same second', function () {
    $this->travelTo('2026-08-20 10:00:00');
    [$project, $contact] = portalIssuedInvoice();
    Shoot::factory()->for($project, 'case')->create(['date' => '2026-09-15', 'is_primary' => true]);

    $import = app(ImportInvoice::class)(
        ['number' => '2026-IMP-SAME-SEC', 'issued_on' => '2026-08-10', 'due_on' => '2026-09-01', 'total' => 119_000, 'vat_rate' => 1900],
        $contact,
        $project,
        null,
    );

    // Same timestamp (no travelTo): must still detect payment happened after import via monotonic audit id.
    app(MarkInstallmentPaid::class)($import->installments()->sole(), SettledVia::Transfer, '2026-08-05', null);

    expect(serviceRows($import))->toBe([['Leistungszeitraum', '15.09.2026']]);
});

it('keeps at-issue Leistungszeitraum when a pre-issue payment is undone after issue, and avoids redundant audit queries on unpaid invoices', function () {
    $this->travelTo('2026-08-20 10:00:00');
    [$project, , $invoice] = portalIssuedInvoice();
    Shoot::factory()->for($project, 'case')->create(['date' => '2026-09-15', 'is_primary' => true]);
    $invoice->forceFill(['service_on' => '2026-09-15'])->save();
    $rate = $invoice->installments()->sole();

    // Rate was paid BEFORE issue on 2026-08-08 -> at-issue Zahlungseingang is 08.08.2026.
    $rate->update(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => '2026-08-08', 'paid_amount' => $rate->amount, 'settled_via' => SettledVia::Transfer]);
    expect(serviceRows($invoice))->toBe([['Zahlungseingang', '08.08.2026']]);

    // Undo after issue -> must still preserve 08.08.2026.
    $this->travelTo('2026-08-25 10:00:00');
    app(UndoInstallmentPayment::class)($rate->fresh());
    expect(serviceRows($invoice))->toBe([['Zahlungseingang', '08.08.2026']]);

    // Re-pay after undo -> must STILL preserve 08.08.2026.
    app(MarkInstallmentPaid::class)($rate->fresh(), SettledVia::Transfer, '2026-08-26', 'REF-REPAY');
    expect(serviceRows($invoice))->toBe([['Zahlungseingang', '08.08.2026']]);

    // Unpaid invoice with no payment audit events executes at most 1 audit_logs query (not 2).
    [, , $unpaid] = portalIssuedInvoice();
    DB::flushQueryLog();
    DB::enableQueryLog();
    app(InvoiceMergeData::class)->forInvoice($unpaid->fresh());
    $auditQueries = collect(DB::getQueryLog())
        ->filter(fn (array $q) => str_contains($q['query'], 'audit_logs'))
        ->count();
    DB::disableQueryLog();

    expect($auditQueries)->toBeLessThanOrEqual(1);
});

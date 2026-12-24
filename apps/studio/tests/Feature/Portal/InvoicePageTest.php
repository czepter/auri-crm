<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\ImportCreditNote;
use App\Payments\Actions\ImportInvoice;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Support\GotenbergClient;
use App\Support\Surface;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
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

it('shows the invoice as a page, with the recipient, the meta rows and the summary chain', function () {
    [$project, $contact, $invoice] = portalIssuedInvoice();

    $props = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['invoice']['number'])->toBe($invoice->number)
        ->and(collect($props['invoice']['metaRows'])->pluck(0)->all())
        ->toContain('Rechnungsnummer', 'Rechnungsdatum', 'Fällig am')
        ->and(collect($props['invoice']['summaryRows'])->pluck(0)->all())
        ->toContain('Netto', 'Gesamtbetrag')
        ->and($props['project']['name'])->toBe($project->name);
});

it('drops the pay button on a cancelled invoice and keeps the page readable', function () {
    [$project, $contact, $invoice] = portalIssuedInvoice();

    app(CancelInvoice::class)($invoice, CancellationKind::Void, 'Termin abgesagt');

    $props = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['invoice']['statusLabel'])->toBe('Storniert')
        ->and($props['payInstallmentId'])->toBeNull();
});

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

it('404s the page while the payment-status switch is off', function () {
    [$project, $contact, $invoice] = portalIssuedInvoice();

    Cache::store('redis')->flush();
    StudioSettings::query()->update(['portal_payment_status_enabled' => false]);

    $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}")
        ->assertNotFound();
});

// --- #415: die Rechnungsliste am Projekt und der erste Blick ------------

it('names the invoice number on the rate it belongs to and leaves the others without', function () {
    [$project, $contact, $invoice] = portalIssuedInvoice();

    PaymentInstallment::factory()->for($invoice->plan(), 'plan')->create([
        'amount' => 50_000,
        'due_on' => now()->addMonth()->toDateString(),
        'sort_order' => 1,
    ]);

    $props = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect(collect($props['project']['payments']['rows'])->pluck('invoiceNumber')->all())->toBe([$invoice->number, null]);
});

it('records every look at the invoice', function () {
    [$project, $contact, $invoice] = portalIssuedInvoice();

    expect($invoice->views()->count())->toBe(0);

    foreach ([1, 2] as $_) {
        $this->actingAs($contact, 'portal')
            ->get("/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}")
            ->assertOk();
    }

    expect($invoice->views()->where('via', 'portal')->count())->toBe(2);
});

it('shows a cancelled invoice as cancelled with its date and a credit note with amount and date', function () {
    [$project, $contact, $invoice] = portalIssuedInvoice();

    $cancelled = PaymentInstallment::query()->where('invoice_id', $invoice->id)->first();
    app(CancelInvoice::class)($invoice, CancellationKind::Void, 'Termin abgesagt');

    $rows = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}")
        ->assertOk()
        ->viewData('page')['props']['project']['payments'];

    $row = collect($rows['rows'])->firstWhere('id', $cancelled->public_id);

    expect($row['status'])->toBe('cancelled')
        ->and($row['cancelledOn'])->toBe(today()->toDateString())
        ->and($row['invoiceNumber'])->toBe($invoice->number)
        ->and($rows['openTotal'])->toBe(0);
});

it('carries amount and date on the credit notes of a paid invoice', function () {
    [$project, $contact, $invoice] = portalIssuedInvoice();
    $invoice->installments()->update(['status' => PaymentInstallmentStatus::Paid, 'paid_amount' => 100_000]);
    $note = app(IssueCreditNote::class)($invoice->fresh(), 20_000, 'Teilerstattung');

    $props = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}")
        ->assertOk()
        ->viewData('page')['props']['project'];

    $shown = collect($props['payments']['rows'])->flatMap(fn ($row) => $row['creditNotes'])->firstWhere('id', $note->public_id);

    expect($shown['amount'])->toBe(20_000)
        ->and($shown['issuedOn'])->toBe($note->issued_at->format('Y-m-d'));

    $page = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}")
        ->viewData('page')['props']['invoice']['creditNotes'];

    expect($page[0]['amount'])->toBe(20_000)->and($page[0]['hasDocument'])->toBeFalse();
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

it('shows the lines frozen with the issued invoice, not what the quote says now', function () {
    [$project, $contact, $invoice] = portalFinalInvoice(frozen: true);

    $props = portalInvoicePage($contact, $project, $invoice);

    expect(collect($props['invoice']['lines'])->pluck('title')->all())->toBe(['Hochzeitsreportage'])
        ->and($props['invoice']['statusLabel'])->toBe('Offen')
        ->and($props['invoice']['hasDocument'])->toBeTrue();
});

it('builds the page live for an invoice without a snapshot', function () {
    [$project, $contact, $invoice] = portalFinalInvoice(frozen: false);

    $props = portalInvoicePage($contact, $project, $invoice);

    expect(collect($props['invoice']['lines'])->pluck('title')->all())->toBe(['Nachträglich geändert']);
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

it('keeps the status live on a frozen invoice once it is cancelled', function () {
    [$project, $contact, $invoice] = portalFinalInvoice(frozen: true);
    StudioSettings::query()->update(['payments_stripe_enabled' => true]);
    Cache::store('redis')->flush();

    expect(portalInvoicePage($contact, $project, $invoice)['payInstallmentId'])->not->toBeNull();

    app(CancelInvoice::class)($invoice, CancellationKind::Void, 'Termin abgesagt');

    $props = portalInvoicePage($contact, $project, $invoice);

    expect($props['invoice']['statusLabel'])->toBe('Storniert')
        ->and($props['payInstallmentId'])->toBeNull()
        ->and(collect($props['invoice']['lines'])->pluck('title')->all())->toBe(['Hochzeitsreportage']);
});

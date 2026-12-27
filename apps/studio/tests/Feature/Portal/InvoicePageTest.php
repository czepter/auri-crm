<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use App\Payments\Actions\ImportCreditNote;
use App\Payments\Actions\ImportInvoice;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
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

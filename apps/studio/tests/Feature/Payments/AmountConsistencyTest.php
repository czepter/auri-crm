<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Enums\CancellationKind;
use App\Payments\Models\Invoice;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('documents');
    Bus::fake();

    StudioSettings::query()->update([
        'tax_number' => '22/123/45678',
        'portal_payment_status_enabled' => true,
    ]);
    StudioSettings::forgetCurrent();
});

/** @return array{0: ClientCase, 1: Contact} */
function amountConsistencyProject(): array
{
    $project = ClientCase::factory()->booked()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create([
        'name' => 'Lena Brandt',
        'email' => 'lena@example.test',
        'street' => 'Gartenweg 4',
        'postcode' => '22765',
        'city' => 'Hamburg',
    ]);
    $project->attachContact($contact, CaseContactRole::Primary);

    return [$project, $contact];
}

function submitAndAcceptQuote(ClientCase $project, int $unitPriceCents, string $title = 'Hochzeitsreportage'): Quote
{
    $staff = staffMember();
    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Draft]);

    useSurface(Surface::ADMIN);

    test()->actingAs($staff, 'staff')
        ->patch("/angebote/{$quote->public_id}", [
            'pricing_mode' => 'classic',
            'items' => [[
                'title' => $title,
                'quantity' => 1,
                'unit_price' => $unitPriceCents,
                'selectable' => false,
                'selected' => false,
            ]],
        ])
        ->assertRedirect();

    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    return $quote->fresh();
}

/** @return array<string, mixed> */
function studioInvoiceProp(Invoice $invoice): array
{
    useSurface(Surface::ADMIN);

    return test()->actingAs(staffMember(), 'staff')
        ->get("/rechnungen/{$invoice->public_id}")
        ->assertOk()
        ->viewData('page')['props']['invoice'];
}

/** @return array<string, mixed> */
function portalInvoiceProp(ClientCase $project, Contact $contact, Invoice $invoice): array
{
    useSurface(Surface::PORTAL);

    return test()->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}")
        ->assertOk()
        ->viewData('page')['props']['invoice'];
}

/** @return array<string, mixed> */
function portalPlanProp(ClientCase $project, Contact $contact): array
{
    useSurface(Surface::PORTAL);

    return test()->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen")
        ->assertOk()
        ->viewData('page')['props']['plan'];
}

/** @param list<array{0: string, 1: string, 2: bool}> $rows */
function summaryAmount(array $rows, string $prefix): ?string
{
    foreach ($rows as [$label, $amount]) {
        if (str_starts_with($label, $prefix)) {
            return $amount;
        }
    }

    return null;
}

it('matches standard VAT amounts across Studio, Portal, and PDF', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    [$project, $contact] = amountConsistencyProject();
    $quote = submitAndAcceptQuote($project, 150_000);
    expect($quote->net)->toBe(150_000)->and($quote->vat_amount)->toBe(28_500);

    $plan = app(CreatePaymentPlan::class)($project, 178_500, ['2026-09-01']);
    $invoice = app(IssueInvoice::class)($plan->installments()->sole())->fresh();

    $studio = studioInvoiceProp($invoice);
    $portal = portalInvoiceProp($project, $contact, $invoice);
    $pdfHtml = app(RenderInvoicePdf::class)->forInvoice($invoice);

    expect($studio['net'])->toBe(150_000)
        ->and($studio['vat'])->toBe(28_500)
        ->and($studio['gross'])->toBe(178_500)
        ->and($studio['row']['amount'])->toBe(178_500)
        ->and(summaryAmount($portal['summaryRows'], 'Netto'))->toContain('1.500,00')
        ->and(summaryAmount($portal['summaryRows'], 'Umsatzsteuer'))->toContain('285,00')
        ->and(summaryAmount($portal['summaryRows'], 'Gesamtbetrag'))->toContain('1.785,00')
        ->and($pdfHtml)->toContain('1.500,00')
        ->and($pdfHtml)->toContain('285,00')
        ->and($pdfHtml)->toContain('1.785,00');
});

it('matches § 19 small business amounts across Studio, Portal, and PDF', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.', null);

    [$project, $contact] = amountConsistencyProject();
    $quote = submitAndAcceptQuote($project, 150_000);
    expect($quote->net)->toBe(150_000)->and($quote->vat_amount)->toBe(0);

    $plan = app(CreatePaymentPlan::class)($project, 150_000, ['2026-09-01']);
    $invoice = app(IssueInvoice::class)($plan->installments()->sole())->fresh();

    $studio = studioInvoiceProp($invoice);
    $portal = portalInvoiceProp($project, $contact, $invoice);
    $pdfHtml = app(RenderInvoicePdf::class)->forInvoice($invoice);

    expect($studio['net'])->toBe(150_000)
        ->and($studio['vat'])->toBe(0)
        ->and($studio['gross'])->toBe(150_000)
        ->and(summaryAmount($portal['summaryRows'], 'Umsatzsteuer'))->toBeNull()
        ->and(summaryAmount($portal['summaryRows'], 'Gesamtbetrag'))->toContain('1.500,00')
        ->and($portal['vatNote'])->toContain('§ 19 UStG')
        ->and($pdfHtml)->toContain('1.500,00')
        ->and($pdfHtml)->toContain('§ 19 UStG');
});

it('matches final invoice (Endrechnung) amounts across Studio, Portal, and PDF', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    [$project, $contact] = amountConsistencyProject();
    submitAndAcceptQuote($project, 150_000);

    $plan = app(CreatePaymentPlan::class)($project, 178_500, ['2026-09-01', '2026-10-01']);
    [$deposit, $final] = $plan->installments()->orderBy('sort_order')->get()->all();
    $deposit->update(['amount' => 50_000]);
    $final->update(['amount' => 128_500]);

    app(IssueInvoice::class)($deposit->fresh());
    $finalInvoice = app(IssueInvoice::class)($final->fresh())->fresh();

    $studio = studioInvoiceProp($finalInvoice);
    $portal = portalInvoiceProp($project, $contact, $finalInvoice);
    $pdfHtml = app(RenderInvoicePdf::class)->forInvoice($finalInvoice);

    expect($studio['gross'])->toBe(128_500)
        ->and($studio['net'] + $studio['vat'])->toBe(128_500)
        ->and(summaryAmount($portal['summaryRows'], 'Gesamtbetrag'))->toContain('1.285,00')
        ->and($portal['deposits'])->toHaveCount(1)
        ->and($pdfHtml)->toContain('1.285,00')
        ->and($pdfHtml)->toContain('500,00');
});

it('matches cancelled invoice amounts across Studio, Portal, and PDF', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    [$project, $contact] = amountConsistencyProject();
    submitAndAcceptQuote($project, 150_000);

    $plan = app(CreatePaymentPlan::class)($project, 178_500, ['2026-09-01']);
    $invoice = app(IssueInvoice::class)($plan->installments()->sole())->fresh();

    app(CancelInvoice::class)($invoice, CancellationKind::Void, 'Termin abgesagt');
    $invoice->refresh();

    $studio = studioInvoiceProp($invoice);
    $portal = portalInvoiceProp($project, $contact, $invoice);
    $pdfHtml = app(RenderInvoicePdf::class)->forInvoice($invoice);

    expect($studio['row']['status'])->toBe('cancelled')
        ->and($studio['gross'])->toBe(178_500)
        ->and($portal['status'])->toBe('cancelled')
        ->and(summaryAmount($portal['summaryRows'], 'Gesamtbetrag'))->toContain('1.785,00')
        ->and($pdfHtml)->toContain('1.785,00');
});

it('matches partial payment amounts across Studio, Portal, and PDF', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    [$project, $contact] = amountConsistencyProject();
    submitAndAcceptQuote($project, 150_000);

    $plan = app(CreatePaymentPlan::class)($project, 178_500, ['2026-09-01']);
    $installment = $plan->installments()->sole();
    $invoice = app(IssueInvoice::class)($installment)->fresh();

    useSurface(Surface::ADMIN);
    $this->actingAs(staffMember(), 'staff')
        ->post("/raten/{$installment->public_id}/bezahlt", [
            'amount' => 50_000,
            'paid_on' => '2026-09-02',
            'method' => 'transfer',
        ])
        ->assertRedirect();

    $invoice->refresh();

    $studio = studioInvoiceProp($invoice);
    $portalInvoice = portalInvoiceProp($project, $contact, $invoice);
    $portalPlan = portalPlanProp($project, $contact);
    $pdfHtml = app(RenderInvoicePdf::class)->forInvoice($invoice);

    expect($studio['row']['amount'])->toBe(178_500)
        ->and($studio['row']['paidAmount'])->toBe(50_000)
        ->and($studio['row']['openAmount'])->toBe(128_500)
        ->and($portalPlan['paidTotal'])->toBe(50_000)
        ->and($portalPlan['openTotal'])->toBe(128_500)
        ->and($portalPlan['installments'][0]['amount'])->toBe(178_500)
        ->and(summaryAmount($portalInvoice['summaryRows'], 'Gesamtbetrag'))->toContain('1.785,00')
        ->and($pdfHtml)->toContain('1.785,00');
});

it('matches amounts per quote with two quotes across Studio, Portal, and PDF', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    [$project, $contact] = amountConsistencyProject();
    $quoteA = submitAndAcceptQuote($project, 150_000, 'Reportage');

    app(UpdateStudioSetting::class)('vat_rate', 700, null);
    $quoteB = submitAndAcceptQuote($project, 50_000, 'Fotoalbum');
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    $plan = app(CreatePaymentPlan::class)($project, 232_000, ['2026-09-01', '2026-10-01']);
    [$rateA, $rateB] = $plan->installments()->orderBy('sort_order')->get()->all();
    $rateA->update(['amount' => 178_500, 'quote_id' => $quoteA->id]);
    $rateB->update(['amount' => 53_500, 'quote_id' => $quoteB->id]);

    $invoiceA = app(IssueInvoice::class)($rateA->fresh())->fresh();
    $invoiceB = app(IssueInvoice::class)($rateB->fresh())->fresh();

    $studioA = studioInvoiceProp($invoiceA);
    $portalA = portalInvoiceProp($project, $contact, $invoiceA);
    $pdfA = app(RenderInvoicePdf::class)->forInvoice($invoiceA);

    $studioB = studioInvoiceProp($invoiceB);
    $portalB = portalInvoiceProp($project, $contact, $invoiceB);
    $pdfB = app(RenderInvoicePdf::class)->forInvoice($invoiceB);

    expect($studioA['gross'])->toBe(178_500)
        ->and($studioA['vat'])->toBe(28_500)
        ->and(summaryAmount($portalA['summaryRows'], 'Gesamtbetrag'))->toContain('1.785,00')
        ->and(summaryAmount($portalA['summaryRows'], 'Umsatzsteuer'))->toContain('285,00')
        ->and($pdfA)->toContain('1.785,00')->and($pdfA)->toContain('285,00')
        ->and($studioB['gross'])->toBe(53_500)
        ->and($studioB['vat'])->toBe(3_500)
        ->and(summaryAmount($portalB['summaryRows'], 'Gesamtbetrag'))->toContain('535,00')
        ->and(summaryAmount($portalB['summaryRows'], 'Umsatzsteuer'))->toContain('35,00')
        ->and($pdfB)->toContain('535,00')->and($pdfB)->toContain('35,00');
});

<?php

use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Models\StudioSettings;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\Invoice;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Cache::store('redis')->flush();
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    StudioSettings::query()->update(['portal_payment_status_enabled' => true]);
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

function auric541Quote($project, string $number, int $net, int $rate, string $vatMode = 'standard'): Quote
{
    app(UpdateStudioSetting::class)('vat_mode', $vatMode, null);
    app(UpdateStudioSetting::class)('vat_rate', $vatMode === 'small_business' ? 0 : $rate, null);
    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Draft, 'number' => $number]);
    $quote->items()->create(['title' => "Leistung {$number}", 'quantity' => 1, 'unit_price' => $net, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    return $quote->fresh();
}

it('blocks unclear quote_id=null installments in MCP and allows assigning quote_id in Studio and API before issuing', function () {
    $project = bookedContactProject();
    $quoteA = auric541Quote($project, 'AN-541-A', 100_000, 1900);
    $this->travel(1)->minutes();
    $quoteB = auric541Quote($project, 'AN-541-B', 50_000, 700);

    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01', '2026-10-01']);
    $plan->installments()->update(['quote_id' => null]);
    [$first, $second] = $plan->installments()->orderBy('sort_order')->get()->all();

    $token = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
    useSurface(Surface::API);
    request()->headers->set('Authorization', 'Bearer '.$token);
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_invoice'));

    CrmServer::tool($tool, ['installment' => $first->public_id])
        ->assertHasErrors()
        ->assertSee(__('payments.unclearQuoteNotIssuable'));

    // Assign first rate via Studio route.
    useSurface(Surface::ADMIN);
    $admin = staffMember(StaffRole::Admin);
    $this->actingAs($admin, 'staff')
        ->patch("/raten/{$first->public_id}/angebot", ['quote_id' => $quoteA->public_id])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($first->fresh()->quote_id)->toBe($quoteA->id);

    // Assign second rate via API route.
    useSurface(Surface::API);
    $this->withHeader('Authorization', 'Bearer '.$token)
        ->withHeader('Idempotency-Key', 'auric-541-assign')
        ->patchJson("/api/payment-installments/{$second->public_id}/quote", ['quote_id' => $quoteA->public_id])
        ->assertOk()
        ->assertJsonPath('data.quoteNumber', 'AN-541-A')
        ->assertJsonPath('data.unclear', false);

    // Reject re-assigning an already assigned rate.
    $this->withHeader('Authorization', 'Bearer '.$token)
        ->withHeader('Idempotency-Key', 'auric-541-reassign')
        ->patchJson("/api/payment-installments/{$second->public_id}/quote", ['quote_id' => $quoteB->public_id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('quote_id');

    // Now both rates issue cleanly with Quote A's 19 % VAT.
    $inv1 = app(IssueInvoice::class)($first->fresh())->fresh();
    $inv2 = app(IssueInvoice::class)($second->fresh())->fresh();

    expect(InvoiceFigures::forInvoice($inv1)->rate)->toBe(1900)
        ->and(InvoiceFigures::forInvoice($inv2)->rate)->toBe(1900)
        ->and($inv1->tax_lines)->toEqual([['rate' => 1900, 'net' => 50_000, 'vat' => 9_500]]);
});

it('keeps frozen VAT rate and tax_lines across Studio, Portal, API, CSV and CreditNote after a second quote with another VAT rate is accepted later', function (string $secondMode, int $secondRate) {
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);

    $quoteA = auric541Quote($project, 'AN-541-19', 100_000, 1900); // 1.190,00 € @ 19 %
    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01', '2026-10-01']);
    $plan->installments()->update(['quote_id' => null]);
    [$first, $second] = $plan->installments()->orderBy('sort_order')->get()->all();
    $first->update(['amount' => 59_500]);
    $second->update(['amount' => 59_500]);

    // Issued while only Quote A (19 %) is accepted.
    $inv1 = app(IssueInvoice::class)($first->fresh())->fresh();
    $inv2 = app(IssueInvoice::class)($second->fresh())->fresh();

    // Partial payment on inv1, Storno on inv2.
    $admin = staffMember(StaffRole::Admin);
    app(MarkInstallmentPaid::class)($first->fresh(), SettledVia::Transfer, '2026-08-20', 'REF-PART', $admin, 20_000);
    app(CancelInvoice::class)($inv2, CancellationKind::Void, 'Entfällt', $admin);

    // Later, Quote B with a different VAT rate (7 % or § 19) is accepted!
    $this->travel(5)->minutes();
    auric541Quote($project, 'AN-541-LATER', 50_000, $secondRate, $secondMode);

    // 1. Studio InvoiceDetailData keeps 19 % (500 € net / 95 € VAT).
    $detail = InvoiceDetailData::fromModel($inv1->fresh());
    expect($detail->vatRate)->toBe('19 %')
        ->and($detail->net)->toBe(50_000)
        ->and($detail->vat)->toBe(9_500)
        ->and($detail->gross)->toBe(59_500)
        ->and($detail->taxLines)->toBe([['rate' => 1900, 'net' => 50_000, 'vat' => 9_500]]);

    // Even if tax_lines were NULL (legacy pre-snapshot row), frozen vat_mode/vat_rate still keeps 19 %!
    $legacyProbe = $inv1->fresh();
    $legacyProbe->tax_lines = null;
    $legacyFigures = InvoiceFigures::forInvoice($legacyProbe);
    expect($legacyFigures->rate)->toBe(1900)
        ->and($legacyFigures->net)->toBe(50_000)
        ->and($legacyFigures->vat)->toBe(9_500);

    // 2. CreditNote keeps 19 %.
    $note = app(IssueCreditNote::class)($inv1->fresh(), 11_900, 'Teilgutschrift', $admin);
    $merge = app(InvoiceMergeData::class)->forInvoice($inv1->fresh(), $note);
    expect($merge['creditNote']['vatRate'])->toBe('19 %')
        ->and($merge['creditNote']['net'])->toContain('100,00')
        ->and($merge['creditNote']['vat'])->toContain('19,00');

    // 3. CSV export keeps 19 % for both inv1 and cancelled inv2.
    $csv = $this->actingAs($admin, 'staff')
        ->get('/einstellungen/rechnungen/export?jahr=2026')
        ->assertOk()
        ->streamedContent();
    $rows = collect(explode("\n", trim(substr($csv, 3))))->skip(1)
        ->map(fn (string $line) => str_getcsv($line, ';', '"', '\\'))->keyBy(0)->all();

    expect($rows[$inv1->number][5])->toBe('19 %')
        ->and($rows[$inv1->number][4])->toBe('500,00')
        ->and($rows[$inv1->number][6])->toBe('95,00')
        ->and($rows[$inv2->number][5])->toBe('19 %');

    // 4. API keeps 19 %.
    $token = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
    useSurface(Surface::API);
    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson("/api/invoices/{$inv1->public_id}")
        ->assertOk()
        ->assertJsonPath('data.vatRate', '19 %')
        ->assertJsonPath('data.net', 50_000)
        ->assertJsonPath('data.vat', 9_500);

    // 5. Portal keeps 19 %.
    useSurface(Surface::PORTAL);
    $this->actingAs($project->primaryContact(), 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$inv1->public_id}")
        ->assertOk()
        ->assertSee('500,00');
})->with([
    '7 % later quote' => ['standard', 700],
    '§ 19 later quote' => ['small_business', 0],
]);

it('backfills missing tax_lines on mixed-rate legacy invoices via invoices:backfill-vat', function () {
    $project = bookedContactProject();
    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Draft]);
    $quote->items()->createMany([
        ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900, 'sort_order' => 0],
        ['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000, 'vat_rate' => 700, 'sort_order' => 1],
    ]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()->subHour()])->save();

    $plan = app(CreatePaymentPlan::class)($project, $quote->gross(), ['2026-09-01']);
    $invoice = app(IssueInvoice::class)($plan->installments()->sole())->fresh();

    // Freeze snapshot and simulate a legacy invoice with vat_mode filled but tax_lines NULL.
    $path = "invoices/{$invoice->tenant_id}/{$invoice->public_id}.pdf";
    app(RenderInvoicePdf::class)->forInvoice($invoice->fresh(['template', 'case', 'contact', 'installments.plan.case', 'items']), snapshotPath: $path);
    DB::table('invoices')->where('id', $invoice->id)->update(['pdf_path' => $path, 'tax_lines' => null]);

    Artisan::call('invoices:backfill-vat', ['--write' => true]);

    $fresh = $invoice->fresh();
    expect($fresh->tax_lines)->toHaveCount(2)
        ->and(InvoiceFigures::forInvoice($fresh)->rates)->toBe([
            ['rate' => 1900, 'net' => 100_000, 'vat' => 19_000],
            ['rate' => 700, 'net' => 50_000, 'vat' => 3_500],
        ]);
});

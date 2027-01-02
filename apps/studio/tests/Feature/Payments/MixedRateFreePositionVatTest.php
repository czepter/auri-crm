<?php

use App\Crm\Models\ClientCase;
use App\Documents\Support\DocumentMergeData;
use App\Enums\Capability;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Actions\UpdatePaymentPlan;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

/** @return array{ClientCase, PaymentInstallment} */
function auric449SevenPercentRate(string $vatMode = 'standard'): array
{
    if ($vatMode === 'small_business') {
        app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
        app(UpdateStudioSetting::class)('vat_note', 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.', null);
    }

    $project = bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft]);
    $quote->items()->createMany([
        ['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000, 'tax_category' => 'reduced', 'sort_order' => 0],
        ['title' => 'Bonus-Abzug', 'quantity' => 1, 'unit_price' => null, 'tax_category' => 'standard', 'sort_order' => 1],
        ['title' => 'Optionale Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'tax_category' => 'standard', 'selectable' => true, 'selected' => false, 'sort_order' => 2],
    ]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $gross = $quote->fresh()->gross();
    $deposit = intdiv($gross * 3, 10);
    $plan = app(CreatePaymentPlan::class)($project, $gross, ['2026-09-01', '2026-10-01']);
    $payload = $plan->installments()->get()->values()->map(fn ($row, int $index) => [
        'public_id' => $row->public_id,
        'amount' => [$deposit, $gross - $deposit][$index],
        'due_on' => $row->due_on->toDateString(),
    ])->all();
    $plan = app(UpdatePaymentPlan::class)($plan->fresh(), $gross, $payload);

    return [$project, $plan->installments()->orderBy('sort_order')->first()->fresh()];
}

it('taxes a 7 % quote rate combined with a 7 % free position at 7 % instead of 19 %', function () {
    [$project, $rate] = auric449SevenPercentRate();

    $invoice = app(IssueInvoice::class)->positions(
        $project->primaryContact(),
        $project,
        [
            ['title' => '1. Rate', 'installment' => $rate],
            ['title' => 'Zusatzbuch', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
        ],
        '2026-09-01',
    )->fresh(['items.installment', 'installments', 'case', 'contact']);

    $figures = InvoiceFigures::forInvoice($invoice);
    $merge = app(InvoiceMergeData::class)->forInvoice($invoice)['invoice'];
    $html = app(RenderInvoicePdf::class)->forInvoice($invoice);

    expect($figures->rates)->toBe([['rate' => 700, 'net' => 25_000, 'vat' => 1_750]])
        ->and($figures->rate)->toBe(700)
        ->and($figures->gross)->toBe(26_750)
        ->and($invoice->items->firstWhere('payment_installment_id', $rate->id)->unit_price)->toBe(15_000)
        ->and($merge['vatRate'])->toBe('7 %')
        ->and($merge['lines'][0]['unitPrice'])->toBe(DocumentMergeData::money(15_000))
        ->and($merge['lines'][0]['vatRate'])->toBe('7 %')
        ->and($html)->toContain("Umsatzsteuer 7\u{00A0}%")
        ->and($html)->not->toContain("19\u{00A0}%");
});

it('does not add a phantom 19 % row when a 7 % quote rate is combined with a 0 € free position', function () {
    [$project, $rate] = auric449SevenPercentRate();

    $invoice = app(IssueInvoice::class)->positions(
        $project->primaryContact(),
        $project,
        [
            ['title' => '1. Rate', 'installment' => $rate],
            ['title' => 'Verpackung inklusive', 'quantity' => 1, 'unit_price' => 0],
        ],
        '2026-09-01',
    )->fresh(['items.installment', 'installments', 'case', 'contact']);

    $figures = InvoiceFigures::forInvoice($invoice);

    expect($figures->rates)->toBe([['rate' => 700, 'net' => 15_000, 'vat' => 1_050]])
        ->and($figures->rate)->toBe(700);
});

it('taxes a 7 % quote rate combined with a 7 % free position at 7 % via api', function () {
    useSurface(Surface::API);

    [$apiProject, $apiRate] = auric449SevenPercentRate();
    $token = ApiToken::factory()->withScopes(Capability::ManageContracts)->create();

    $apiData = $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'auric-449-api')
        ->postJson('/api/invoices', [
            'case_id' => $apiProject->public_id,
            'due_on' => '2026-09-01',
            'items' => [
                ['title' => '1. Rate', 'installment_id' => $apiRate->public_id],
                ['title' => 'Zusatzbuch', 'quantity' => 1, 'unit_price' => 10_000, 'tax_category' => 'reduced'],
            ],
        ])
        ->assertCreated()
        ->json('data');

    expect($apiData['vatRate'])->toBe('7 %')
        ->and($apiData['taxLines'])->toBe([['rate' => 700, 'net' => 25_000, 'vat' => 1_750]]);
});

it('taxes a 7 % quote rate combined with a 7 % free position at 7 % via mcp', function () {
    useSurface(Surface::API);

    [$mcpProject, $mcpRate] = auric449SevenPercentRate();
    $token = ApiToken::factory()->withScopes(Capability::ManageContracts)->create();
    request()->headers->set('Authorization', 'Bearer '.bearerToken($token));
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_invoice_from_items'));

    CrmServer::tool($tool, [
        'case_id' => $mcpProject->public_id,
        'due_on' => '2026-09-01',
        'items' => [
            ['title' => '1. Rate', 'installment_id' => $mcpRate->public_id],
            ['title' => 'Zusatzbuch', 'quantity' => 1, 'unit_price' => 10_000, 'tax_category' => 'reduced'],
        ],
    ])->assertOk();

    $mcpInvoice = Invoice::where('case_id', $mcpProject->id)->with(['items.installment', 'installments'])->sole();
    expect(InvoiceFigures::forInvoice($mcpInvoice)->rates)->toBe([['rate' => 700, 'net' => 25_000, 'vat' => 1_750]]);
});

it('keeps 0 % without VAT when a rate and free position are billed under § 19', function () {
    [$project, $rate] = auric449SevenPercentRate(vatMode: 'small_business');

    $invoice = app(IssueInvoice::class)->positions(
        $project->primaryContact(),
        $project,
        [
            ['title' => '1. Rate', 'installment' => $rate],
            ['title' => 'Zusatzbuch', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
        ],
        '2026-09-01',
    )->fresh(['items.installment', 'installments', 'case', 'contact']);

    $figures = InvoiceFigures::forInvoice($invoice);

    expect($figures->rates)->toBe([['rate' => 0, 'net' => 25_000, 'vat' => 0]])
        ->and($figures->vat)->toBe(0)
        ->and($figures->vatNote)->toContain('§ 19');
});

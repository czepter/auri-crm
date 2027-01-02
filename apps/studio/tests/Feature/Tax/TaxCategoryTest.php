<?php

use App\Catalog\Models\Package;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Models\StudioSettings;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Models\Invoice;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Actions\UpdateQuote;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use App\Tax\Data\TaxContext;
use App\Tax\Enums\TaxCategory;
use App\Tax\Models\TaxRate;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

dataset('tax inputs', [
    'vat_rate' => [['vat_rate' => 700], 'items.0.vat_rate'],
    'category beside an installment' => [['tax_category' => 'reduced', 'installment_id' => 'rate'], 'items.0.tax_category'],
]);

function taxInvoiceBody(array $extra): array
{
    $project = bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id]);
    $quote->items()->create(['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 10_000]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();
    $plan = app(CreatePaymentPlan::class)($project, $quote->gross(), ['2026-09-01']);
    if (isset($extra['installment_id'])) {
        $extra['installment_id'] = $plan->installments()->value('public_id');
    }

    return ['case_id' => $project->public_id, 'due_on' => '2026-09-01', 'items' => [['title' => 'Album', 'quantity' => 1, 'unit_price' => 10_000, ...$extra]]];
}

it('refuses a percentage on an invoice in the studio', function (array $extra, string $field) {
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post('/rechnungen', taxInvoiceBody($extra))
        ->assertSessionHasErrors($field);

    expect(Invoice::count())->toBe(0);
})->with('tax inputs');

it('refuses a percentage over REST', function (array $extra, string $field) {
    useSurface(Surface::API);
    $body = taxInvoiceBody($extra);

    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()))
        ->withHeader('Idempotency-Key', 'tax-'.$field)
        ->postJson('/api/invoices', $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(Invoice::count())->toBe(0);
})->with('tax inputs');

it('refuses a percentage over MCP', function (array $extra, string $field) {
    useSurface(Surface::API);
    $body = taxInvoiceBody($extra);
    request()->headers->set('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()));

    CrmServer::tool(new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_invoice_from_items')), $body)
        ->assertHasErrors();

    expect(Invoice::count())->toBe(0);
})->with('tax inputs');

it('refuses a percentage on a quote and a package over REST', function () {
    useSurface(Surface::API);
    $project = bookedContactProject();
    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageQuotes, Capability::ManagePackages)->create()));

    $this->withHeader('Idempotency-Key', 'tax-quote')
        ->postJson("/api/cases/{$project->public_id}/quotes", ['items' => [['title' => 'Album', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 700]]])
        ->assertJsonValidationErrors('items.0.vat_rate');
    $this->withHeader('Idempotency-Key', 'tax-package')
        ->postJson('/api/packages', ['name' => 'Paket', 'items' => [['title' => 'Album', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 700]]])
        ->assertJsonValidationErrors('items.0.vat_rate');
});

it('picks the rate by the date of the service', function () {
    TaxRate::create(['category' => TaxCategory::Standard, 'rate' => 1900, 'valid_from' => '1970-01-01']);
    TaxRate::create(['category' => TaxCategory::Standard, 'rate' => 2100, 'valid_from' => '2027-01-01']);

    $at = fn (string $issued, ?string $service = null) => TaxContext::for(CarbonImmutable::parse($issued), $service ? CarbonImmutable::parse($service) : null)
        ->rate(TaxCategory::Standard);

    expect($at('2026-12-31'))->toBe(1900)
        ->and($at('2027-01-01'))->toBe(2100)
        ->and($at('2027-02-01', '2026-12-24'))->toBe(1900)
        ->and(TaxContext::for(CarbonImmutable::parse('2027-01-01'))->rate(TaxCategory::Reduced))->toBe(700);
});

it('carries the reduced category of a product to the invoice', function () {
    $project = bookedContactProject();
    $package = Package::factory()->create();
    $package->items()->create(['title' => 'Buch', 'quantity' => 1, 'unit_price' => 10_000, 'tax_category' => TaxCategory::Reduced]);

    $quote = Quote::factory()->create(['case_id' => $project->id]);
    app(UpdateQuote::class)($quote, ['items' => $package->copyItems()]);
    app(MarkQuoteSent::class)($quote->fresh(), 'email');
    app(AcceptQuote::class)($quote->fresh(), $project->primaryContact(), '127.0.0.1');

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post('/rechnungen', [
        'case_id' => $project->public_id,
        'due_on' => '2026-09-01',
        'items' => [['title' => 'Zusatzbuch', 'quantity' => 1, 'unit_price' => 1_000, 'tax_category' => 'reduced']],
    ])->assertSessionHasNoErrors();

    expect($quote->items()->sole()->only(['tax_category', 'vat_rate']))->toBe(['tax_category' => TaxCategory::Reduced, 'vat_rate' => 700])
        ->and(Invoice::sole()->items()->sole()->vat_rate)->toBe(700);
});

it('keeps the old rate for the days before a scheduled change', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch('/einstellungen/ust', ['vat_mode' => 'standard', 'vat_rate' => 2100, 'vat_valid_from' => '2027-01-01', 'vat_note' => null])
        ->assertSessionHasNoErrors();

    expect(TaxContext::for(CarbonImmutable::parse('2026-12-31'))->rate(TaxCategory::Standard))->toBe(1900)
        ->and(TaxContext::for(CarbonImmutable::parse('2027-01-01'))->rate(TaxCategory::Standard))->toBe(2100)
        ->and(StudioSettings::current()->vat_rate)->toBe(1900);
});

it('offers no percentage on a line in the API description', function () {
    $spec = json_decode(file_get_contents(base_path('../../packages/contracts/openapi.json')), true, 512, JSON_THROW_ON_ERROR);
    $rates = [];
    $find = function (array $node) use (&$find, &$rates): void {
        if (isset($node['properties']['vat_rate'])) {
            $rates[] = (array) $node['properties']['vat_rate']['type'];
        }
        foreach (array_filter($node, is_array(...)) as $child) {
            $find($child);
        }
    };
    $find($spec);

    expect(array_filter($rates, fn (array $types) => ! in_array('integer', $types, true)))->toBe([]);
});

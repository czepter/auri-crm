<?php

use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Data\StudioSettingsReadData;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Models\StudioSettings;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Models\Invoice;
use App\Payments\Support\InvoiceFigures;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.', null);
});

function untaxedInvoice(string $serviceOn): Invoice
{
    $project = anotherBookedProject();

    return app(IssueInvoice::class)->positions($project->primaryContact(), $project, [
        ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 10_000],
    ], '2026-09-01', ['service_on' => $serviceOn])->fresh(['items', 'installments', 'case', 'contact']);
}

function patchTaxed(array $attributes): TestResponse
{
    return test()->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch('/einstellungen/ust', ['vat_mode' => 'standard', 'vat_rate' => 1900, ...$attributes]);
}

function switchToTaxed(string $from): void
{
    patchTaxed(['vat_valid_from' => $from, 'vat_limit_exceeded' => ! str_ends_with($from, '-01-01')])->assertSessionHasNoErrors();
}

it('switches from 1 January without a confirmation', function () {
    patchTaxed(['vat_valid_from' => '2026-01-01'])->assertSessionHasNoErrors();

    expect(StudioSettings::current()->taxed_since->toDateString())->toBe('2026-01-01');
});

it('refuses a switch without a date or mid-year without the confirmed limit', function () {
    patchTaxed([])->assertSessionHasErrors('vat_valid_from');
    patchTaxed(['vat_valid_from' => '2026-05-01'])->assertSessionHasErrors('vat_limit_exceeded');
    expect(StudioSettings::current()->vat_mode)->toBe('small_business')
        ->and(StudioSettings::current()->taxed_since)->toBeNull();

    patchTaxed(['vat_valid_from' => '2026-05-01', 'vat_limit_exceeded' => true])->assertSessionHasNoErrors();
    expect(StudioSettings::current()->taxed_since->toDateString())->toBe('2026-05-01');
});

it('has no way to write the tax status over API or MCP', function () {
    useSurface(Surface::API);

    $this->patchJson('/api/studio-settings', ['vat_mode' => 'standard', 'vat_valid_from' => '2026-01-01'])->assertMethodNotAllowed();

    expect(StudioSettings::current()->vat_mode)->toBe('small_business');
});

it('switches retroactively and taxes by the date of service', function () {
    switchToTaxed('2026-01-01');

    expect(StudioSettings::current()->taxed_since->toDateString())->toBe('2026-01-01')
        ->and(InvoiceFigures::forInvoice(untaxedInvoice('2026-01-01'))->vat)->toBe(1_900)
        ->and(InvoiceFigures::forInvoice(untaxedInvoice('2025-12-31'))->vat)->toBe(0)
        ->and(untaxedInvoice('2025-12-31')->vat_mode)->toBe('small_business');
});

it('leaves issued § 19 invoices as they are and lists the ones from the date on', function () {
    $before = untaxedInvoice('2026-03-01');
    $after = untaxedInvoice('2026-07-01');
    $frozen = [$after->vat_mode, $after->vat_rate, $after->tax_lines, $after->vat_note];

    switchToTaxed('2026-05-01');

    $after->refresh();
    expect([$after->vat_mode, $after->vat_rate, $after->tax_lines, $after->vat_note])->toBe($frozen);

    $this->get('/einstellungen/allgemein')->assertInertia(fn ($page) => $page
        ->where('untaxedSinceSwitch', [['id' => $after->public_id, 'number' => $after->number]]));
});

it('refuses the way back to § 19, also in the database', function () {
    switchToTaxed('2026-05-01');

    $this->patch('/einstellungen/ust', ['vat_mode' => 'small_business', 'vat_rate' => 1900])
        ->assertSessionHasErrors('vat_mode');

    expect(fn () => DB::table('studio_settings')->update(['vat_mode' => 'small_business']))->toThrow(QueryException::class)
        ->and(fn () => DB::table('studio_settings')->update(['taxed_since' => null]))->toThrow(QueryException::class);
});

it('refuses § 19 once an own taxed invoice exists', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    untaxedInvoice('2026-08-01');

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch('/einstellungen/ust', ['vat_mode' => 'small_business', 'vat_rate' => 1900])
        ->assertSessionHasErrors('vat_mode');
});

it('keeps the agreed price of a § 19 quote on a rate billed after the switch', function () {
    [$first] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    switchToTaxed('2026-01-01');

    $figures = InvoiceFigures::forInvoice(app(IssueInvoice::class)($first->fresh())->fresh(['items', 'installments', 'case']));

    expect($figures->gross)->toBe(55_000)->and($figures->vat)->toBe(8_782);
});

dataset('service dates around the switch', [
    'before' => ['2026-12-31', 'small_business', [0, 0]],
    'from the date' => ['2027-01-01', 'standard', [19_000, 700]],
]);

function scheduleSwitch(): void
{
    patchTaxed(['vat_valid_from' => '2027-01-01'])->assertSessionHasNoErrors();
}

function aheadBody(string $serviceOn): array
{
    $project = anotherBookedProject();

    return ['case_id' => $project->public_id, 'due_on' => '2026-09-01', 'service_on' => $serviceOn, 'items' => [
        ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000],
        ['title' => 'Buch', 'quantity' => 1, 'unit_price' => 10_000, 'tax_category' => 'reduced'],
    ]];
}

function expectTaxByDate(string $mode, array $vat): void
{
    $invoice = Invoice::query()->latest('id')->firstOrFail();

    expect($invoice->vat_mode)->toBe($mode)
        ->and(array_column($invoice->tax_lines, 'vat'))->toBe($mode === 'standard' ? $vat : [0]);
}

it('takes 1 January of the next year in advance and stays under § 19 until then', function () {
    scheduleSwitch();

    expect(StudioSettings::current()->taxed_since->toDateString())->toBe('2027-01-01')
        ->and(StudioSettings::current()->vat_mode)->toBe('small_business')
        ->and(StudioSettingsReadData::current()->vatMode)->toBe('small_business');
    $this->get('/einstellungen/allgemein')->assertInertia(fn ($page) => $page->where('settings.taxedFrom', '2027-01-01'));

    $this->travelTo('2027-01-01 00:00:00');
    StudioSettings::forgetCurrent();

    expect(StudioSettings::current()->vat_mode)->toBe('standard');
});

it('refuses every other date in the future', function (string $from) {
    patchTaxed(['vat_valid_from' => $from, 'vat_limit_exceeded' => true])->assertSessionHasErrors('vat_valid_from');

    expect(StudioSettings::current()->taxed_since)->toBeNull();
})->with(['2026-09-01', '2027-01-02', '2027-05-01', '2028-01-01']);

it('keeps the scheduled date while the § 19 form is saved again', function () {
    scheduleSwitch();

    patchTaxed(['vat_mode' => 'small_business'])->assertSessionHasNoErrors();
    patchTaxed(['vat_valid_from' => '2027-01-01'])->assertSessionHasNoErrors();
    patchTaxed(['vat_valid_from' => '2026-01-01'])->assertSessionHasErrors('vat_valid_from');

    expect(StudioSettings::current()->taxed_since->toDateString())->toBe('2027-01-01');
});

it('taxes a studio invoice by its date of service', function (string $serviceOn, string $mode, array $vat) {
    scheduleSwitch();

    $this->post('/rechnungen', aheadBody($serviceOn))->assertSessionHasNoErrors();

    expectTaxByDate($mode, $vat);
})->with('service dates around the switch');

it('taxes an API invoice by its date of service', function (string $serviceOn, string $mode, array $vat) {
    scheduleSwitch();
    useSurface(Surface::API);

    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()))
        ->withHeader('Idempotency-Key', "ahead-{$serviceOn}")
        ->postJson('/api/invoices', aheadBody($serviceOn))
        ->assertCreated();

    expectTaxByDate($mode, $vat);
})->with('service dates around the switch');

it('taxes an MCP invoice by its date of service', function (string $serviceOn, string $mode, array $vat) {
    scheduleSwitch();
    useSurface(Surface::API);
    request()->headers->set('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()));

    CrmServer::tool(new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_invoice_from_items')), aheadBody($serviceOn))
        ->assertOk();

    expectTaxByDate($mode, $vat);
})->with('service dates around the switch');

it('keeps the agreed price of a § 19 quote for a service after the scheduled date', function () {
    [$first] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    scheduleSwitch();

    $invoice = app(IssueInvoice::class)($first->fresh(), null, ['service_on' => '2027-02-01'])->fresh(['items', 'installments', 'case']);

    expect(InvoiceFigures::forInvoice($invoice))->gross->toBe(55_000)->vat->toBe(8_782);
});

it('calculates the invoice form at the status of the date of service', function (string $serviceOn, string $mode, array $vat) {
    scheduleSwitch();

    $response = $this->postJson('/angebote/berechnen', ['service_on' => $serviceOn, 'items' => [
        ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000],
        ['title' => 'Buch', 'quantity' => 1, 'unit_price' => 10_000, 'tax_category' => 'reduced'],
    ]])->assertOk();

    expect($response->json('vatSettings.mode'))->toBe($mode)
        ->and(array_column($response->json('figures.vatLines'), 'vat'))->toBe($mode === 'standard' ? $vat : []);
})->with('service dates around the switch');

it('taxes a pre-switch § 19 draft line at the rate of its category', function () {
    app(UpdateStudioSetting::class)('prices_include_vat', true, null);
    $project = bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft]);
    $quote->items()->create(['title' => 'Buch', 'quantity' => 1, 'tax_category' => 'reduced', 'unit_price' => 10_700]);
    $quote->recalculateTotal();
    switchToTaxed('2026-01-01');
    $quote->refresh()->snapshotVat();

    expect($quote->fresh()->gross())->toBe(10_700)
        ->and($quote->fresh()->tax_lines)->toEqual([['category' => 'reduced', 'rate' => 700, 'net' => 10_000, 'vat' => 700]]);
});

it('saves nothing of the switch when a later field is refused', function () {
    app(UpdateStudioSetting::class)('prices_include_vat', true, null);
    patchTaxed(['vat_valid_from' => '2027-01-01', 'prices_include_vat' => false, 'vat_note' => 'neu'])->assertSessionHasErrors('prices_include_vat');

    StudioSettings::forgetCurrent();

    expect(StudioSettings::current()->taxed_since)->toBeNull();
});

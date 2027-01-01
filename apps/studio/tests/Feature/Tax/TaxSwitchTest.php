<?php

use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Models\Invoice;
use App\Payments\Support\InvoiceFigures;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;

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

it('refuses a final invoice over § 19 deposits until they can be deducted', function () {
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    app(IssueInvoice::class)($first);
    switchToTaxed('2026-08-20');

    expect(fn () => app(IssueInvoice::class)($second->fresh()))->toThrow(ValidationException::class);
});

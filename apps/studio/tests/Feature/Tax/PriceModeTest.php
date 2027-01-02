<?php

use App\Catalog\Data\CatalogItemData;
use App\Catalog\Data\PackageData;
use App\Catalog\Models\CatalogItem;
use App\Catalog\Models\Package;
use App\Crm\Models\ClientCase;
use App\Documents\Support\DocumentMergeData;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Models\StudioSettings;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Models\Invoice;
use App\Payments\Support\InvoiceDocument;
use App\Payments\Support\InvoiceMergeData;
use App\Quotes\Actions\CreatePackageFromQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Actions\RenderQuotePdf;
use App\Quotes\Enums\QuoteLayout;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Settings\Actions\ChangePriceMode;
use App\Settings\Actions\ChangeTaxStatus;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Once;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    $this->staff = staffMember(StaffRole::Admin);
});

function grossStudio(): void
{
    app(ChangePriceMode::class)(true, null);
}

/** @param  list<array{int, int}>  $items  quantity and unit price */
function priceQuote(array $items): Quote
{
    $quote = Quote::factory()->create(['case_id' => anotherBookedProject()->id, 'status' => QuoteStatus::Draft]);
    foreach ($items as $index => [$quantity, $price]) {
        $quote->items()->create(['title' => "P{$index}", 'quantity' => $quantity, 'unit_price' => $price, 'sort_order' => $index]);
    }
    $quote->recalculateTotal();

    return $quote->fresh();
}

it('takes end prices for a § 19 studio and net prices otherwise', function () {
    expect(priceQuote([[1, 100]])->prices_include_vat)->toBeFalse();

    app(ChangeTaxStatus::class)('small_business', null, null);

    expect(priceQuote([[1, 100]])->prices_include_vat)->toBeTrue();
});

it('computes the contained VAT of an end price (C14, C15)', function (array $items, int $net, int $vat) {
    grossStudio();
    $quote = priceQuote($items);

    expect($quote)->prices_include_vat->toBeTrue()->net->toBe($net)
        ->and($quote->gross())->toBe($net + $vat);

    $sent = app(MarkQuoteSent::class)($quote, 'email')->fresh();

    expect($sent)->net->toBe($net)->vat_amount->toBe($vat)
        ->and($sent->gross())->toBe($net + $vat)
        ->and($sent->tax_lines)->toEqual([['category' => 'standard', 'rate' => 1900, 'net' => $net, 'vat' => $vat]]);
})->with([
    'C14' => [[[1, 9_999]], 8_403, 1_596],
    'C15' => [[[3, 3_333]], 8_403, 1_596],
]);

it('invoices an end price position by position (C14)', function () {
    grossStudio();
    $project = bookedContactProject();

    $invoice = app(IssueInvoice::class)->positions($project->primaryContact(), $project, [
        ['title' => 'Reportage', 'quantity' => 3, 'unit_price' => 3_333],
    ], '2026-09-01', ['service_on' => '2026-08-20'])->fresh();

    expect($invoice->prices_include_vat)->toBeTrue()
        ->and($invoice->amount())->toBe(9_999)
        ->and($invoice->tax_lines)->toEqual([['rate' => 1900, 'net' => 8_403, 'vat' => 1_596]]);
});

it('bills the rates of an end price quote to exactly that price', function () {
    grossStudio();
    $quote = app(MarkQuoteSent::class)(priceQuote([[3, 3_333]]), 'email')->fresh();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();
    $plan = app(CreatePaymentPlan::class)($quote->case, $quote->gross(), ['2026-09-01', '2026-10-01']);

    $invoices = $plan->installments()->orderBy('sort_order')->get()
        ->map(fn ($row) => app(IssueInvoice::class)($row->fresh(), null, ['service_on' => '2026-08-20'])->fresh());

    expect($invoices->sum(fn (Invoice $invoice) => $invoice->amount()))->toBe(9_999)
        ->and($invoices->sum(fn (Invoice $invoice) => array_sum(array_column($invoice->tax_lines, 'vat'))))->toBe(1_596);
});

it('keeps the end price of a § 19 draft after the switch and shows the VAT in it', function () {
    app(ChangeTaxStatus::class)('small_business', null, null);
    $quote = priceQuote([[1, 100_000]]);
    expect($quote->gross())->toBe(100_000);

    app(ChangeTaxStatus::class)('standard', CarbonImmutable::parse('2026-01-01'), null);
    StudioSettings::forgetCurrent();

    expect($quote->fresh()->gross())->toBe(100_000);
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get("/angebote/{$quote->public_id}/vorschau")
        ->assertOk()
        ->assertSee(DocumentMergeData::money(15_966), false)
        ->assertDontSee(DocumentMergeData::money(119_000), false);
    $this->post("/angebote/{$quote->public_id}/vorschau", ['items' => [['title' => 'P', 'quantity' => 1, 'unit_price' => 100_000]], 'prices_include_vat' => true])
        ->assertOk()
        ->assertSee(DocumentMergeData::money(15_966), false)
        ->assertDontSee(DocumentMergeData::money(119_000), false);
    $sent = app(MarkQuoteSent::class)($quote->fresh(), 'email')->fresh();
    expect($sent)->net->toBe(84_034)->vat_amount->toBe(15_966);
});

it('refuses a form that still holds the other price mode', function () {
    $quote = priceQuote([[1, 10_000]]);
    $items = [['title' => 'P', 'quantity' => 1, 'unit_price' => 10_000]];

    $this->actingAs($this->staff, 'staff')
        ->patch("/angebote/{$quote->public_id}", ['prices_include_vat' => true, 'items' => $items])
        ->assertSessionHasErrors('prices_include_vat');

    grossStudio();
    $this->post('/pakete', ['name' => 'Paket', 'prices_include_vat' => false, 'items' => $items])
        ->assertSessionHasErrors('prices_include_vat');

    useSurface(Surface::API);
    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManagePackages)->create()))
        ->withHeader('Idempotency-Key', 'mode-1')
        ->postJson('/api/packages', ['name' => 'Paket', 'prices_include_vat' => false, 'items' => $items])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('prices_include_vat');
});

it('keeps a remembered price in the studio unit', function () {
    $quote = priceQuote([[1, 10_000]]);
    grossStudio();

    app(CreatePackageFromQuote::class)($quote->fresh(), 'Paket');

    expect(Package::query()->latest('id')->firstOrFail()->items->first()->unit_price)->toBe(11_900);
});

it('converts catalog and package prices with the price mode', function () {
    $catalog = CatalogItem::factory()->create(['unit_price' => 10_000]);
    $package = Package::factory()->create();
    $line = $package->items()->create(['title' => 'Buch', 'quantity' => 1, 'unit_price' => 10_000, 'tax_category' => 'reduced']);

    app(ChangePriceMode::class)(true, null);
    expect($catalog->fresh()->unit_price)->toBe(11_900)->and($line->fresh()->unit_price)->toBe(10_700)
        ->and(StudioSettings::current()->prices_include_vat)->toBeTrue();

    app(ChangePriceMode::class)(false, null);
    expect($catalog->fresh()->unit_price)->toBe(10_000)->and($line->fresh()->unit_price)->toBe(10_000);
});

it('switches the price mode in the studio and lists the prices no net figure reproduces', function () {
    CatalogItem::factory()->create(['title' => 'Buch', 'unit_price' => 10_000]);
    $switch = fn (bool $included) => $this->actingAs($this->staff, 'staff')
        ->patch('/einstellungen/ust', ['vat_mode' => 'standard', 'vat_rate' => 1900, 'prices_include_vat' => $included])
        ->assertSessionHasNoErrors();

    $switch(true);
    // 99,99 € has no net price at 19 %.
    CatalogItem::factory()->create(['title' => 'Album', 'unit_price' => 9_999]);

    $this->get('/einstellungen/allgemein')->assertInertia(fn ($page) => $page
        ->where('settings.pricesIncludeVat', true)
        ->where('inexactNetPrices', [['title' => 'Album', 'price' => 9_999]]));
});

/** An accepted quote of one 119000-cent end price, written net, billed after the studio turned to end prices. */
function netLineUnderGrossStudio(): array
{
    $project = bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft]);
    $quote->items()->create(['title' => 'Paket', 'quantity' => 1, 'unit_price' => 100_000]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();
    grossStudio();

    return [$project, $quote->items()->firstOrFail()];
}

function billing(mixed $project, array $items, array $more = []): array
{
    return ['case_id' => $project->public_id, 'issued_on' => '2026-08-20', 'service_on' => '2026-08-20', 'due_on' => '2026-09-30', 'items' => $items, ...$more];
}

it('bills a quote line in the price mode of its quote', function () {
    [$project, $item] = netLineUnderGrossStudio();

    $this->actingAs($this->staff)->post('/rechnungen', billing($project, [
        ['title' => 'Paket', 'quantity' => 1, 'unit_price' => $item->unit_price, 'quote_item_id' => $item->public_id],
    ]))->assertSessionHasNoErrors();

    $invoice = Invoice::query()->latest('id')->firstOrFail();

    expect($invoice->prices_include_vat)->toBeFalse()->and($invoice->amount())->toBe(119_000);
});

it('refuses positions that mix price modes', function () {
    [$project, $item] = netLineUnderGrossStudio();

    $this->actingAs($this->staff)->post('/rechnungen', billing($project, [
        ['title' => 'Paket', 'quantity' => 1, 'unit_price' => $item->unit_price, 'quote_item_id' => $item->public_id],
        ['title' => 'Album', 'quantity' => 1, 'unit_price' => 11_900],
    ], ['prices_include_vat' => true]))->assertSessionHasErrors('prices_include_vat');

    expect(Invoice::query()->count())->toBe(0);
});

it('converts the hourly rate of a package with its positions', function () {
    $package = Package::factory()->create(['hourly_rate' => 10_000]);

    grossStudio();

    expect($package->fresh()->hourly_rate)->toBe(11_900);
});

it('calculates a saved draft in the price mode of its quote', function () {
    $quote = priceQuote([[1, 8_403]]);
    grossStudio();

    $this->actingAs($this->staff)->postJson('/angebote/berechnen', [
        'quote_id' => $quote->public_id, 'items' => [['title' => 'A', 'quantity' => 1, 'unit_price' => 8_403]],
    ])->assertOk()->assertJsonPath('figures.gross', 10_000);
});

it('hands the editors catalog and package prices in both units', function () {
    $catalog = CatalogItem::factory()->create(['unit_price' => 10_000]);
    $package = Package::factory()->create();
    $package->items()->create(['title' => 'Buch', 'quantity' => 1, 'tax_category' => 'reduced', 'unit_price' => 10_000]);

    expect(CatalogItemData::fromModel($catalog))->netPrice->toBe(10_000)->endPrice->toBe(11_900)
        ->and(PackageData::fromModel($package->fresh())->items[0])->netPrice->toBe(10_000)->endPrice->toBe(10_700);

    grossStudio();

    expect(CatalogItemData::fromModel($catalog->fresh()))->netPrice->toBe(10_000)->endPrice->toBe(11_900);
});

it('tells the invoice form the price mode of each quote line', function () {
    netLineUnderGrossStudio();

    $this->actingAs($this->staff)->get('/rechnungen/neu')
        ->assertInertia(fn (Assert $page) => $page->where('quoteLines.'.Quote::query()->firstOrFail()->case->public_id.'.0.pricesIncludeVat', false));
});

it('previews a quote line in the price mode of its quote', function () {
    [$project, $item] = netLineUnderGrossStudio();

    $this->actingAs($this->staff)->post('/rechnungen/vorschau', billing($project, [
        ['title' => 'Paket', 'quantity' => 1, 'unit_price' => $item->unit_price, 'quote_item_id' => $item->public_id],
    ]))->assertOk()->assertSee('1.190,00', false);
});

it('states net and the contained tax on a printed end price quote', function (string $layout) {
    grossStudio();
    app(UpdateStudioSetting::class)('document_layout', $layout, null);
    $quote = priceQuote([[1, 11_900]]);

    expect(app(RenderQuotePdf::class)->html($quote))
        ->toContain('>Netto<', 'enthaltene USt. 19 %', DocumentMergeData::money(10_000));
})->with(array_column(QuoteLayout::cases(), 'value'));

it('prints every position of an end price invoice gross', function () {
    grossStudio();
    $quote = priceQuote([[1, 23_800]]);
    $quote->update(['status' => QuoteStatus::Accepted, 'accepted_at' => now()]);
    $plan = app(CreatePaymentPlan::class)($quote->case, 23_800, ['2026-09-01', '2026-10-01']);
    $invoice = app(IssueInvoice::class)($plan->installments()->orderBy('sort_order')->first());
    $invoice->items()->create(['title' => 'Extra', 'quantity' => 1, 'unit_price' => 5_950, 'vat_rate' => 1900, 'sort_order' => 1]);
    $invoice = $invoice->fresh(['items.installment', 'installments', 'case']);
    $document = InvoiceDocument::forInvoice($invoice, app(InvoiceMergeData::class)->forInvoice($invoice));

    expect(array_column($document->lines, 'total'))->toBe([DocumentMergeData::money(11_900), DocumentMergeData::money(5_950)])
        ->and(array_column($document->summaryRows(), 0))->toContain('Netto', "enthaltene Umsatzsteuer 19\u{00A0}%");
});

/** @return array<string, mixed> a net quote line and a free position under a gross studio, no price mode stated */
function mixedUnitPayload(): array
{
    $quote = priceQuote([[1, 100_000]]);
    $quote->update(['status' => QuoteStatus::Accepted, 'accepted_at' => now()]);
    grossStudio();

    return ['case_id' => $quote->case->public_id, 'issued_on' => '2026-08-20', 'service_on' => '2026-08-20', 'due_on' => '2026-09-30', 'items' => [
        ['title' => 'Paket', 'quantity' => 1, 'unit_price' => 100_000, 'quote_item_id' => $quote->items()->first()->public_id],
        ['title' => 'Album', 'quantity' => 1, 'unit_price' => 11_900],
    ]];
}

it('refuses a quote line beside a free position in another unit', function (string $via) {
    $payload = mixedUnitPayload();

    if ($via === 'web') {
        $this->actingAs($this->staff, 'staff')->post('/rechnungen', $payload)->assertSessionHasErrors('prices_include_vat');
    } else {
        $token = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
        useSurface(Surface::API);

        if ($via === 'rest') {
            $this->withHeader('Authorization', 'Bearer '.$token)->withHeader('Idempotency-Key', 'mixed')
                ->postJson('/api/invoices', $payload)->assertJsonValidationErrors('prices_include_vat');
        } else {
            request()->headers->set('Authorization', 'Bearer '.$token);
            $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_invoice_from_items'));
            CrmServer::tool($tool, $payload)->assertHasErrors()->assertSee(__('payments.priceModesMixed'));
        }
    }

    expect(Invoice::query()->count())->toBe(0);
})->with(['web', 'rest', 'mcp']);

it('gives a rate-only invoice the price mode of its quote', function () {
    $quote = priceQuote([[1, 100_000]]);
    $quote->update(['status' => QuoteStatus::Accepted, 'accepted_at' => now()]);
    $plan = app(CreatePaymentPlan::class)($quote->case, 119_000, ['2026-09-01']);
    grossStudio();
    $payload = ['case_id' => $quote->case->public_id, 'issued_on' => '2026-08-20', 'service_on' => '2026-08-20', 'due_on' => '2026-09-30', 'prices_include_vat' => true,
        'items' => [['title' => 'Rate', 'installment_id' => $plan->installments()->first()->public_id]]];

    $this->actingAs($this->staff, 'staff')->post('/rechnungen', $payload)->assertSessionHasNoErrors();

    expect(Invoice::query()->sole()->prices_include_vat)->toBeFalse();
});

it('looks the tax rates up once however many catalog prices it hands out', function () {
    $queries = function (int $count): int {
        CatalogItem::query()->delete();
        CatalogItem::factory()->count($count)->create(['unit_price' => 1_000]);
        Once::flush();
        StudioSettings::current();
        DB::flushQueryLog();
        DB::enableQueryLog();
        CatalogItemData::collect(CatalogItem::query()->get());
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($queries(12))->toBe($queries(1));
});

it('lists the invoices whatever has happened to a draft since it was saved', function (bool $billsLine, Closure $happens) {
    $project = ClientCase::factory()->create();
    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Accepted, 'prices_include_vat' => true]);
    $item = QuoteItem::factory()->for($quote)->create(['unit_price' => 5_000]);
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post('/rechnungen/entwuerfe', [
        'case_id' => $project->public_id,
        'prices_include_vat' => true,
        'items' => [
            ['title' => 'frei', 'quantity' => 1, 'unit_price' => 5_000],
            ...($billsLine ? [['title' => 'Angebot', 'quantity' => 1, 'unit_price' => 5_000, 'quote_item_id' => $item->public_id]] : []),
        ],
    ])->assertSessionHasNoErrors();
    $happens($item);

    $this->get('/rechnungen')->assertOk()->assertInertia(fn (Assert $page) => $page->where('drafts.0.amount', $billsLine ? 10_000 : 5_000));
})->with([
    'the studio switched its price mode' => [false, fn () => app(UpdateStudioSetting::class)('prices_include_vat', false, null)],
    'the quote line is gone' => [true, fn (QuoteItem $item) => $item->delete()],
]);

<?php

use App\Crm\Models\ClientCase;
use App\Enums\StaffRole;
use App\Payments\Models\Invoice;
use App\Payments\Support\InvoiceFigures;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// AURIC-444: die freie Rechnung bietet die Positionen je Angebot an.

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

/** @return array{ClientCase, Quote, Quote} A 1.000 € mit 19 %, B 500 € mit 7 % */
function auric444fQuotes(): array
{
    $project = bookedContactProject();
    $a = auric444cQuote($project, 100_000, 1900, 'Reportage');
    test()->travel(1)->minutes();

    return [$project, $a, auric444cQuote($project, 50_000, 700, 'Album')];
}

function auric444fProps(): array
{
    return test()->actingAs(staffMember(StaffRole::Admin), 'staff')->get('/rechnungen/neu')->assertOk()->viewData('page')['props'];
}

/** @param  list<Quote>  $quotes  whose offered lines the invoice takes */
function auric444fIssue(ClientCase $project, array $quotes): Invoice
{
    $ids = array_column($quotes, 'public_id');
    $lines = collect(auric444fProps()['quoteLines'][$project->public_id])->filter(fn (array $line) => in_array($line['quoteId'], $ids, true));

    test()->actingAs(staffMember(StaffRole::Admin), 'staff')->post('/rechnungen', [
        'case_id' => $project->public_id,
        'contact_id' => $project->primaryContact()->public_id,
        'due_on' => '2026-12-01',
        'items' => $lines->map(fn (array $line) => [
            'title' => $line['title'],
            'quantity' => $line['quantity'],
            'unit_price' => $line['unitPrice'],
            'tax_category' => $line['taxCategory'],
            'quote_item_id' => $line['id'],
        ])->values()->all(),
    ])->assertSessionHasNoErrors()->assertRedirect();

    return Invoice::query()->latest('id')->firstOrFail();
}

it('offers the open lines of every accepted quote', function () {
    [$project, $a, $b] = auric444fQuotes();
    $props = auric444fProps();

    expect(array_map(fn (array $line) => [$line['title'], $line['quoteId'], $line['vatRate']], $props['quoteLines'][$project->public_id]))
        ->toBe([['Reportage', $a->public_id, 1900], ['Album', $b->public_id, 700]])
        ->and($props['quoteOffers'][$project->public_id])->toBe([
            ['id' => $a->public_id, 'number' => $a->number, 'gross' => 119_000, 'notice' => null, 'gap' => null],
            ['id' => $b->public_id, 'number' => $b->number, 'gross' => 53_500, 'notice' => null, 'gap' => null],
        ]);
});

it('offers nothing per quote for a single accepted one', function () {
    $project = bookedContactProject();
    $quote = auric444cQuote($project, 100_000);
    $props = auric444fProps();

    expect($props['quoteOffers'])->toBe([])
        ->and($props['quoteLines'][$project->public_id][0]['quoteId'])->toBe($quote->public_id);
});

it('taxes and counts each line with its own quote', function (array $take, array $rates, int $gross, array $left) {
    [$project, $a, $b] = auric444fQuotes();

    $invoice = auric444fIssue($project, array_map(fn (string $key) => ['a' => $a, 'b' => $b][$key], $take));
    $figures = InvoiceFigures::forInvoice($invoice);
    $props = auric444fProps();

    expect(collect($figures->rates)->pluck('vat', 'rate')->all())->toEqual($rates)
        ->and($figures->gross)->toBe($gross)
        ->and(array_column($props['quoteLines'][$project->public_id] ?? [], 'title'))->toBe($left)
        ->and($props['quoteOffers'])->toBe([]);
})->with([
    'only A' => [['a'], [1900 => 19_000], 119_000, ['Album']],
    'only B' => [['b'], [700 => 3_500], 53_500, ['Reportage']],
    'both' => [['a', 'b'], [1900 => 19_000, 700 => 3_500], 172_500, []],
]);

<?php

use App\Crm\Models\ClientCase;
use App\Enums\StaffRole;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Http\Controllers\InvoiceController;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceDraft;
use App\Payments\Support\InvoiceFigures;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Actions\UpdateQuote;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// AURIC-409: Positionen aus dem angenommenen Angebot in eine neue Rechnung.

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

/**
 * @param  array<string, mixed>  $attributes
 * @param  ?list<string>  $chosen  titles of the switchable lines the client keeps
 */
function auric409Accepted(array $attributes, ?int $hours = null, ?array $chosen = null): Quote
{
    $project = bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id]);

    app(UpdateQuote::class)($quote, $attributes);
    app(MarkQuoteSent::class)($quote->fresh(), 'email');
    $selected = $chosen === null ? null : $quote->items()->whereIn('title', $chosen)->pluck('public_id')->all();

    return app(AcceptQuote::class)($quote->fresh(), $project->primaryContact(), '127.0.0.1', hours: $hours, selectedItemIds: $selected)
        ->fresh(['items', 'case']);
}

/** 6 h zu 200 €, Anfahrt fest, Album gewählt, Fotobuch abgewählt. */
function auric409Choice(): Quote
{
    return auric409Accepted([
        'pricing_mode' => 'choice',
        'hourly_rate' => 20_000,
        'min_hours' => 4,
        'max_hours' => 10,
        'hours' => 4,
        'time_title' => 'Begleitung',
        'items' => [
            ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 5_000],
            ['title' => 'Album', 'quantity' => 1, 'unit_price' => 40_000, 'selectable' => true, 'selected' => false],
            ['title' => 'Fotobuch', 'quantity' => 1, 'unit_price' => 25_000, 'selectable' => true, 'selected' => true],
        ],
    ], hours: 6, chosen: ['Album']);
}

/** @return list<array<string, mixed>> */
function auric409OfferedLines($test, ClientCase $project): array
{
    return $test->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get('/rechnungen/neu')
        ->assertOk()
        ->viewData('page')['props']['quoteLines'][$project->public_id] ?? [];
}

/**
 * Die angebotenen Zeilen, so wie die Maske sie übernimmt, als Rechnung gestellt.
 *
 * @param  list<array<string, mixed>>  $lines
 */
function auric409IssueFromLines($test, ClientCase $project, array $lines): Invoice
{
    $test->actingAs(staffMember(StaffRole::Admin), 'staff')->post('/rechnungen', [
        'case_id' => $project->public_id,
        'contact_id' => $project->primaryContact()->public_id,
        'due_on' => '2026-12-01',
        'items' => array_map(fn (array $line) => [
            'title' => $line['title'],
            'description' => $line['description'],
            'quantity' => $line['quantity'],
            'unit_price' => $line['unitPrice'],
            'discount_type' => $line['discountType'] ?? null,
            'discount_value' => $line['discountValue'] ?? null,
            'vat_rate' => $line['vatRate'],
            'quote_item_id' => $line['id'],
            'time_quote_id' => $line['timeQuoteId'] ?? null,
        ], $lines),
    ])->assertSessionHasNoErrors()->assertRedirect();

    return Invoice::query()->latest('id')->firstOrFail();
}

$positions = [
    ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000],
    ['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000],
];

dataset('auric409 discounts', [
    'Rabatt auf einer Position' => [['items' => [[...$positions[0], 'discount_type' => 'percentage', 'discount_value' => 1000], $positions[1]]], 140_000],
    'Angebotsrabatt 10 %' => [['items' => $positions, 'discount_type' => 'percentage', 'discount_value' => 1000], 135_000],
    'Angebotsrabatt 100 €' => [['items' => $positions, 'discount_type' => 'amount', 'discount_value' => 10_000], 140_000],
    'Positions- und Angebotsrabatt' => [['items' => [[...$positions[0], 'discount_type' => 'percentage', 'discount_value' => 1000], $positions[1]], 'discount_type' => 'percentage', 'discount_value' => 500], 133_000],
    'verborgener Rabatt' => [['items' => $positions, 'discount_type' => 'percentage', 'discount_value' => 1000, 'discount_hidden' => true], 135_000],
]);

it('bills the net of the quote when every offered line is taken', function (array $attributes, int $net) {
    $quote = auric409Accepted(['pricing_mode' => 'classic', ...$attributes]);
    expect((int) $quote->net)->toBe($net);

    $invoice = auric409IssueFromLines($this, $quote->case, auric409OfferedLines($this, $quote->case));

    expect(InvoiceFigures::forInvoice($invoice->fresh())->net)->toBe($net);
})->with('auric409 discounts');

it('offers the time of a choice quote and leaves the switched-off line out', function () {
    $quote = auric409Choice();
    $lines = auric409OfferedLines($this, $quote->case);

    expect(collect($lines)->pluck('title')->all())->not->toContain('Fotobuch')
        ->and(collect($lines)->sum(fn (array $line) => $line['quantity'] * $line['unitPrice']))->toBe(6 * 20_000 + 5_000 + 40_000)
        ->and((int) $quote->net)->toBe(6 * 20_000 + 5_000 + 40_000);
});

/** Fotobuch abgewählt, Anfahrt schon auf einer Rechnung. */
function auric409Refused(): array
{
    $quote = auric409Choice();
    $project = $quote->case;
    $anfahrt = $quote->items->firstWhere('title', 'Anfahrt');

    app(IssueInvoice::class)->positions(
        $project->primaryContact(),
        $project,
        InvoiceController::positions(['case_id' => $project->public_id, 'items' => [
            ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 5_000, 'quote_item_id' => $anfahrt->public_id],
        ]], strict: true),
        '2026-12-01',
    );

    return [$project, [
        'abgewählt' => $quote->items->firstWhere('title', 'Fotobuch'),
        'schon berechnet' => $anfahrt,
    ]];
}

function auric409Body(ClientCase $project, $line): array
{
    return [
        'case_id' => $project->public_id,
        'contact_id' => $project->primaryContact()->public_id,
        'due_on' => '2026-12-01',
        'items' => [['title' => $line->title, 'quantity' => 1, 'unit_price' => (int) $line->unit_price, 'quote_item_id' => $line->public_id]],
    ];
}

it('refuses a switched-off or billed line when a draft is saved in the studio', function (string $case) {
    [$project, $lines] = auric409Refused();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->postJson('/rechnungen/entwuerfe', auric409Body($project, $lines[$case]))
        ->assertStatus(422);

    expect(InvoiceDraft::count())->toBe(0);
})->with(['abgewählt', 'schon berechnet']);

it('refuses a switched-off or billed line when a draft is changed in the studio', function (string $case) {
    [$project, $lines] = auric409Refused();
    $draft = InvoiceDraft::create(['payload' => ['items' => [['title' => 'Vorher']]], 'case_id' => $project->id]);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->putJson("/rechnungen/entwuerfe/{$draft->public_id}", auric409Body($project, $lines[$case]))
        ->assertStatus(422);

    expect($draft->fresh()->payload)->toBe(['items' => [['title' => 'Vorher']]]);
})->with(['abgewählt', 'schon berechnet']);

it('refuses a switched-off or billed line when the invoice is issued in the studio', function (string $case) {
    [$project, $lines] = auric409Refused();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->postJson('/rechnungen', auric409Body($project, $lines[$case]))
        ->assertStatus(422);

    expect(Invoice::count())->toBe(1);
})->with(['abgewählt', 'schon berechnet']);

<?php

use App\Crm\Models\ClientCase;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Numbering\Models\NumberCounter;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Enums\CancellationKind;
use App\Payments\Http\Controllers\InvoiceController;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceDraft;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Actions\UpdateQuote;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

// AURIC-409: der Zeitpreis eines Stundensatz-Angebots auf der Rechnung.

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

/** @param  array<string, mixed>  $attributes */
function auric409bAccepted(array $attributes = [], int $hours = 6, ?ClientCase $project = null): Quote
{
    $project ??= bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id]);

    app(UpdateQuote::class)($quote, [
        'pricing_mode' => 'choice',
        'hourly_rate' => 20_000,
        'min_hours' => 1,
        'max_hours' => 10,
        'hours' => $hours,
        'time_title' => 'Begleitung',
        'items' => [['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000]],
        ...$attributes,
    ]);
    app(MarkQuoteSent::class)($quote->fresh(), 'email');

    return app(AcceptQuote::class)($quote->fresh(), $project->primaryContact(), '127.0.0.1', hours: $hours)->fresh(['items', 'case']);
}

function auric409bProps($test): array
{
    return $test->actingAs(staffMember(StaffRole::Admin), 'staff')->get('/rechnungen/neu')->assertOk()->viewData('page')['props'];
}

/** @return list<array<string, mixed>> */
function auric409bLines($test, Quote $quote): array
{
    return collect(auric409bProps($test)['quoteLines'][$quote->case->public_id] ?? [])->values()->all();
}

function auric409bTimeLine($test, Quote $quote): ?array
{
    return collect(auric409bLines($test, $quote))->firstWhere('timeQuoteId', $quote->public_id);
}

/** @param  list<array<string, mixed>>  $lines */
function auric409bBody(Quote $quote, array $lines): array
{
    return [
        'case_id' => $quote->case->public_id,
        'contact_id' => $quote->case->primaryContact()->public_id,
        'due_on' => '2026-12-01',
        'items' => array_map(fn (array $line) => [
            'title' => $line['title'],
            'quantity' => $line['quantity'],
            'unit_price' => $line['unitPrice'],
            'discount_type' => $line['discountType'],
            'discount_value' => $line['discountValue'],
            'tax_category' => $line['taxCategory'],
            'quote_item_id' => $line['id'],
            'time_quote_id' => $line['timeQuoteId'],
        ], $lines),
    ];
}

/** @param  list<array<string, mixed>>  $lines */
function auric409bIssue($test, Quote $quote, array $lines): Invoice
{
    $test->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post('/rechnungen', auric409bBody($quote, $lines))
        ->assertSessionHasNoErrors()->assertRedirect();

    return Invoice::query()->latest('id')->firstOrFail();
}

/** Die erste Rate eines Plans über das Angebot, gestellt. */
function auric409bIssuedRate(Quote $quote): Invoice
{
    $plan = app(CreatePaymentPlan::class)($quote->case, 100_000, ['2026-09-01', '2026-10-01']);

    return app(IssueInvoice::class)($plan->installments()->first());
}

/** Ein zweites, älteres angenommenes Angebot im Projekt. */
function auric409bOlder(Quote $quote): Quote
{
    return Quote::factory()->create(['case_id' => $quote->case_id, 'status' => QuoteStatus::Accepted, 'accepted_at' => now()->subDay(), ...Quote::computeVat(0)]);
}

it('offers the time as a line of its own at its place', function () {
    $quote = auric409bAccepted(['time_sort_order' => 1]);
    $lines = auric409bLines($this, $quote);

    expect(array_column($lines, 'title'))->toBe(['Album', 'Begleitung'])
        ->and($lines[1])->toMatchArray([
            'id' => null,
            'timeQuoteId' => $quote->public_id,
            'quantity' => 6,
            'unitPrice' => 20_000,
            'vatRate' => 1900,
        ]);
});

it('withdraws the time once billed and offers it again after a Storno', function () {
    $quote = auric409bAccepted();
    $invoice = auric409bIssue($this, $quote, [auric409bTimeLine($this, $quote)]);

    expect(auric409bTimeLine($this, $quote))->toBeNull();

    app(CancelInvoice::class)($invoice, CancellationKind::Correction, 'Tippfehler');

    expect(auric409bTimeLine($this, $quote))->not->toBeNull();
});

it('withdraws the time once a rate of the quote is issued', function () {
    $quote = auric409bAccepted();
    auric409bIssuedRate($quote);

    expect(auric409bTimeLine($this, $quote))->toBeNull()
        ->and(auric409bProps($this)['quoteNotices'])->toBe([$quote->case->public_id => 'rateIssued']);
});

it('keeps the time when the issued rate belongs to another quote', function () {
    $quote = auric409bAccepted();
    $other = auric409bOlder($quote);
    auric409bIssuedRate($quote)->installments()->first()->update(['quote_id' => $other->id]);

    expect(auric409bTimeLine($this, $quote))->not->toBeNull()
        ->and(auric409bProps($this)['quoteNotices'])->toBe([]);
});

it('counts a rate without a quote and says so when it could be another', function (bool $second, string $notice) {
    $quote = auric409bAccepted();

    if ($second) {
        auric409bOlder($quote);
    }

    auric409bIssuedRate($quote)->installments()->first()->update(['quote_id' => null]);

    expect(auric409bTimeLine($this, $quote))->toBeNull()
        ->and(auric409bProps($this)['quoteNotices'])->toBe([$quote->case->public_id => $notice]);
})->with([[false, 'rateIssued'], [true, 'rateUnknown']]);

it('is not blocked by a draft holding the time', function () {
    $quote = auric409bAccepted();
    $line = auric409bTimeLine($this, $quote);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post('/rechnungen/entwuerfe', auric409bBody($quote, [$line]))
        ->assertSessionHasNoErrors();

    expect(auric409bTimeLine($this, $quote))->not->toBeNull();

    $draft = InvoiceDraft::query()->firstOrFail();
    $payload = fn () => $this->get("/rechnungen/entwuerfe/{$draft->public_id}")->viewData('page')['props']['draft']['payload']['items'][0]['time_quote_id'];

    expect($payload())->toBe($quote->public_id);

    $this->put("/rechnungen/entwuerfe/{$draft->public_id}", auric409bBody($quote, [$line]))->assertSessionHasNoErrors();

    expect($payload())->toBe($quote->public_id);
});

it('refuses billed time in the studio and over the API', function () {
    $quote = auric409bAccepted();
    $body = auric409bBody($quote, [auric409bTimeLine($this, $quote)]);
    $this->post('/rechnungen', $body)->assertSessionHasNoErrors();

    $this->postJson('/rechnungen', $body)
        ->assertStatus(422)
        ->assertJsonPath('errors', ['items.0.time_quote_id' => ['Der Zeitpreis ist schon berechnet.']]);

    useSurface(Surface::API);

    $this->withHeaders([
        'Authorization' => 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()),
        'Idempotency-Key' => 'billed-time',
    ])->postJson('/api/invoices', $body)
        ->assertStatus(422)
        ->assertJsonPath('errors', ['items.0.time_quote_id' => ['Der Zeitpreis ist schon berechnet.']]);

    expect(Invoice::count())->toBe(1);
});

it('refuses a position naming a line and the time at once', function () {
    $quote = auric409bAccepted();
    $body = auric409bBody($quote, [auric409bTimeLine($this, $quote)]);
    $body['items'][0]['quote_item_id'] = $quote->items->first()->public_id;

    useSurface(Surface::API);

    $this->withHeaders([
        'Authorization' => 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()),
        'Idempotency-Key' => 'both',
    ])->postJson('/api/invoices', $body)->assertStatus(422)->assertJsonValidationErrors('items.0.time_quote_id');
});

it('refuses a second issue of the time before drawing a number', function () {
    $quote = auric409bAccepted();
    $positions = InvoiceController::positions(auric409bBody($quote, [auric409bTimeLine($this, $quote)]), strict: true);
    $issue = fn () => app(IssueInvoice::class)->positions($quote->case->primaryContact(), $quote->case, $positions, '2026-12-01');
    $issue();
    $counter = NumberCounter::query()->max('counter');

    expect($issue)->toThrow(ValidationException::class, 'Der Zeitpreis ist schon berechnet.')
        ->and(NumberCounter::query()->max('counter'))->toBe($counter)
        ->and(Invoice::count())->toBe(1);
});

it('shares a quote discount between the time and the lines', function () {
    $quote = auric409bAccepted(['discount_type' => 'percentage', 'discount_value' => 1000]);
    $lines = collect(auric409bLines($this, $quote))->keyBy('title');

    expect($lines['Begleitung'])->toMatchArray(['quantity' => 6, 'unitPrice' => 20_000, 'discountType' => 'amount', 'discountValue' => 12_000])
        ->and($lines['Album'])->toMatchArray(['discountType' => 'amount', 'discountValue' => 5_000]);

    $invoice = auric409bIssue($this, $quote, $lines->values()->all());

    expect(InvoiceFigures::forInvoice($invoice->fresh())->net)->toBe(153_000);
});

it('adds parts billed one after another up to the net of the quote', function () {
    $quote = auric409bAccepted([
        'hourly_rate' => 18_750,
        'discount_type' => 'percentage',
        'discount_value' => 700,
        'items' => [
            ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 4_990],
            ['title' => 'Album', 'quantity' => 1, 'unit_price' => 33_333],
        ],
    ], hours: 3);

    $first = auric409bIssue($this, $quote, [auric409bTimeLine($this, $quote)]);
    $second = auric409bIssue($this, $quote, auric409bLines($this, $quote));
    $net = fn (Invoice $invoice) => InvoiceFigures::forInvoice($invoice->fresh())->net;

    expect($net($first) + $net($second))->toBe((int) $quote->net);
});

it('leaves no list price behind a hidden discount', function () {
    $quote = auric409bAccepted([
        'discount_type' => 'percentage',
        'discount_value' => 1000,
        'discount_hidden' => true,
        'items' => [['title' => 'Abzüge', 'quantity' => 3, 'unit_price' => 10_000]],
    ]);
    $lines = auric409bLines($this, $quote);
    $prints = collect($lines)->firstWhere('timeQuoteId', null);

    expect($prints)->toMatchArray(['title' => '3 × Abzüge', 'quantity' => 1, 'unitPrice' => 27_000, 'discountType' => null, 'discountValue' => null])
        ->and(array_column($lines, 'unitPrice'))->not->toContain(10_000);

    $invoice = auric409bIssue($this, $quote, $lines)->fresh();
    $printed = app(InvoiceMergeData::class)->forInvoice($invoice)['invoice']['lines'];

    expect(array_column($printed, 'discount'))->toBe(['', ''])
        ->and(array_column($printed, 'title'))->not->toContain('Rabatt');
});

it('names both totals for a quote taxed before the fix until something is billed', function () {
    $quote = auric409bAccepted(['items' => [['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000, 'tax_category' => 'reduced']]]);

    expect(auric409bProps($this)['quoteGap'])->toBe([]);

    DB::table('quotes')->where('id', $quote->id)->update(['vat_amount' => 11_900, 'vat_covers_time' => false]);

    expect(auric409bProps($this)['quoteGap'])->toBe([$quote->case->public_id => ['quote' => 181_900, 'invoice' => 196_300]]);

    $lines = auric409bLines($this, $quote);
    $invoice = auric409bIssue($this, $quote, [$lines[0]]);

    expect(auric409bProps($this)['quoteGap'])->toBe([]);

    $rest = auric409bIssue($this, $quote, auric409bLines($this, $quote));
    $vat = fn (Invoice $invoice) => InvoiceFigures::forInvoice($invoice->fresh())->vat;

    expect($vat($invoice) + $vat($rest))->toBe(26_300);
});

it('bills an hourly quote without VAT under § 19', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    $quote = auric409bAccepted();

    $figures = InvoiceFigures::forInvoice(auric409bIssue($this, $quote, auric409bLines($this, $quote))->fresh());

    expect($figures->vat)->toBe(0)
        ->and($figures->net)->toBe((int) $quote->net);
});

it('answers 403 before it looks at the lines of a hidden project', function () {
    $quote = auric409bAccepted();
    $body = auric409bBody($quote, [auric409bTimeLine($this, $quote)]);
    $this->post('/rechnungen', $body)->assertSessionHasNoErrors();

    $outsider = staffMember(StaffRole::Contributor);
    $outsider->givePermissionTo(Capability::ManageContracts->value);

    $this->actingAs($outsider, 'staff')->postJson('/rechnungen/entwuerfe', $body)->assertForbidden();
});

<?php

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
use App\Payments\Models\PaymentInstallment;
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

// AURIC-444: eine Rate und der Zeitpreis desselben Angebots auf einer Rechnung.

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    $project = bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id]);
    app(UpdateQuote::class)($quote, [
        'pricing_mode' => 'choice',
        'hourly_rate' => 20_000,
        'min_hours' => 1,
        'max_hours' => 10,
        'hours' => 6,
        'time_title' => 'Begleitung',
        'items' => [['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000]],
    ]);
    app(MarkQuoteSent::class)($quote->fresh(), 'email');
    $this->quote = app(AcceptQuote::class)($quote->fresh(), $project->primaryContact(), '127.0.0.1', hours: 6)->fresh(['items', 'case']);
    $this->rate = app(CreatePaymentPlan::class)($project, 100_000, ['2026-09-01', '2026-10-01'])->installments()->first();
});

/** Ordnet die erste Rate zu: dem Angebot selbst, keinem oder einem zweiten. */
function auric444aAssign(PaymentInstallment $rate, Quote $quote, string $owner): void
{
    $other = Quote::factory()->create(['case_id' => $quote->case_id, 'status' => QuoteStatus::Accepted, 'accepted_at' => now()->subDay(), ...Quote::computeVat(0)]);

    $rate->plan->installments()->update(['quote_id' => ['own' => $quote->id, 'none' => null, 'other' => $other->id][$owner]]);
}

function auric444aBody(Quote $quote, PaymentInstallment $rate): array
{
    return [
        'case_id' => $quote->case->public_id,
        'contact_id' => $quote->case->primaryContact()->public_id,
        'due_on' => '2026-12-01',
        'items' => [
            ['title' => 'Anzahlung', 'installment_id' => $rate->public_id],
            ['title' => 'Begleitung', 'quantity' => 6, 'unit_price' => 20_000, 'time_quote_id' => $quote->public_id],
        ],
    ];
}

function auric444aApi($test): void
{
    useSurface(Surface::API);
    $test->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()))
        ->withHeader('Idempotency-Key', 'auric444a');
}

function auric444aRefusal(): array
{
    return ['items.1.time_quote_id' => [AURIC444A_BESIDE_RATE]];
}

const AURIC444A_BILLED = 'Der Zeitpreis ist schon berechnet.';
const AURIC444A_TWICE = 'Der Zeitpreis steht schon auf dieser Rechnung.';
const AURIC444A_BESIDE_RATE = 'Rate und Zeitpreis gehen nicht zusammen auf eine Rechnung. Die Zeit kann in der Rate schon enthalten sein.';

const AURIC444A_AFTER_RATE = 'Eine Rate ist schon gestellt. Die Zeit kann darin schon enthalten sein.';

dataset('auric444a blocking rates', ['own', 'none']);

it('refuses rate and time on one invoice in the studio', function (string $owner, string $path) {
    auric444aAssign($this->rate, $this->quote, $owner);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->postJson($path, auric444aBody($this->quote, $this->rate))
        ->assertStatus(422)
        ->assertJsonPath('errors', auric444aRefusal());

    expect(Invoice::count())->toBe(0)->and(InvoiceDraft::count())->toBe(0);
})->with('auric444a blocking rates')->with(['/rechnungen', '/rechnungen/entwuerfe']);

it('refuses rate and time when a studio draft is changed', function (string $owner) {
    auric444aAssign($this->rate, $this->quote, $owner);
    $draft = InvoiceDraft::create(['payload' => ['items' => [['title' => 'Vorher']]], 'case_id' => $this->quote->case_id]);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->putJson("/rechnungen/entwuerfe/{$draft->public_id}", auric444aBody($this->quote, $this->rate))
        ->assertStatus(422)
        ->assertJsonPath('errors', auric444aRefusal());
})->with('auric444a blocking rates');

it('refuses rate and time over the API', function (string $owner, string $path) {
    auric444aAssign($this->rate, $this->quote, $owner);
    auric444aApi($this);

    $this->postJson($path, auric444aBody($this->quote, $this->rate))
        ->assertStatus(422)
        ->assertJsonPath('errors', auric444aRefusal());

    expect(Invoice::count())->toBe(0)->and(InvoiceDraft::count())->toBe(0);
})->with('auric444a blocking rates')->with(['/api/invoices', '/api/invoice-drafts']);

it('names why the time is refused', function (?string $earlier, array $lines, array $errors, string $path) {
    $body = auric444aBody($this->quote, $this->rate);
    [$rate, $time] = $body['items'];
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');

    if ($earlier !== null) {
        $this->post('/rechnungen', [...$body, 'items' => [$time]])->assertSessionHasNoErrors();

        if ($earlier === 'cancelled') {
            app(CancelInvoice::class)(Invoice::sole(), CancellationKind::Void, 'Test');
        }
    }

    $invoices = Invoice::count();
    $body['items'] = array_map(fn (string $line) => $line === 'rate' ? $rate : $time, $lines);

    if (str_starts_with($path, '/api/')) {
        auric444aApi($this);
    }

    $this->postJson($path, $body)->assertStatus(422)->assertJsonPath('errors', $errors);

    expect(Invoice::count())->toBe($invoices)->and(InvoiceDraft::count())->toBe(0);
})->with([
    'billed' => ['issued', ['time'], ['items.0.time_quote_id' => [AURIC444A_BILLED]]],
    'twice' => [null, ['time', 'time'], ['items.1.time_quote_id' => [AURIC444A_TWICE]]],
    'billed and twice' => ['issued', ['time', 'time'], ['items.0.time_quote_id' => [AURIC444A_BILLED], 'items.1.time_quote_id' => [AURIC444A_BILLED]]],
    'billed and beside a rate' => ['issued', ['rate', 'time'], ['items.1.time_quote_id' => [AURIC444A_BILLED]]],
    'twice and beside a rate' => [null, ['rate', 'time', 'time'], ['items.1.time_quote_id' => [AURIC444A_BESIDE_RATE], 'items.2.time_quote_id' => [AURIC444A_TWICE]]],
    'twice after a Storno' => ['cancelled', ['time', 'time'], ['items.1.time_quote_id' => [AURIC444A_TWICE]]],
    'beside a rate after a Storno' => ['cancelled', ['rate', 'time'], ['items.1.time_quote_id' => [AURIC444A_BESIDE_RATE]]],
])->with(['/rechnungen', '/rechnungen/entwuerfe', '/api/invoices', '/api/invoice-drafts']);

it('names why the time is refused after a rate was issued', function (bool $secondQuote, bool $timeBilled, array $lines, array $errors, string $path) {
    if ($secondQuote) {
        $this->rate->plan->installments()->update(['quote_id' => null]);
    }

    if ($timeBilled) {
        $this->actingAs(staffMember(StaffRole::Admin), 'staff')
            ->post('/rechnungen', [...auric444aBody($this->quote, $this->rate), 'items' => [auric444aBody($this->quote, $this->rate)['items'][1]]])
            ->assertSessionHasNoErrors();
    }

    app(IssueInvoice::class)($this->rate->fresh());

    if ($secondQuote) {
        Quote::factory()->create(['case_id' => $this->quote->case_id, 'status' => QuoteStatus::Accepted, 'accepted_at' => now()->subDay(), ...Quote::computeVat(0)]);
    }
    $invoices = Invoice::count();
    $open = $this->rate->plan->installments()->whereNull('invoice_id')->firstOrFail();
    [$rate, $time] = auric444aBody($this->quote, $open)['items'];
    $body = [...auric444aBody($this->quote, $open), 'items' => array_map(fn (string $line) => $line === 'rate' ? $rate : $time, $lines)];

    str_starts_with($path, '/api/')
        ? auric444aApi($this)
        : $this->actingAs(staffMember(StaffRole::Admin), 'staff');

    $this->postJson($path, $body)->assertStatus(422)->assertJsonPath('errors', $errors);

    expect(Invoice::count())->toBe($invoices)->and(InvoiceDraft::count())->toBe(0);
})->with([
    'another open rate without a quote, two accepted quotes' => [true, false, ['rate', 'time'], ['items.1.time_quote_id' => [AURIC444A_BESIDE_RATE]]],
    'another open rate of the only quote' => [false, false, ['rate', 'time'], ['items.1.time_quote_id' => [AURIC444A_BESIDE_RATE]]],
    'twice' => [false, false, ['time', 'time'], ['items.0.time_quote_id' => [AURIC444A_AFTER_RATE], 'items.1.time_quote_id' => [AURIC444A_TWICE]]],
    'alone' => [false, false, ['time'], ['items.0.time_quote_id' => [AURIC444A_AFTER_RATE]]],
    'time billed and a rate issued' => [false, true, ['time'], ['items.0.time_quote_id' => [AURIC444A_BILLED]]],
])->with(['/rechnungen', '/rechnungen/entwuerfe', '/api/invoices', '/api/invoice-drafts']);

it('takes the time beside a rate of another quote in the studio', function () {
    auric444aAssign($this->rate, $this->quote, 'other');

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post('/rechnungen', auric444aBody($this->quote, $this->rate))
        ->assertSessionHasNoErrors()->assertRedirect();

    expect(Invoice::count())->toBe(1);
});

it('takes the time beside a rate of another quote over the API', function () {
    auric444aAssign($this->rate, $this->quote, 'other');
    auric444aApi($this);

    $this->postJson('/api/invoices', auric444aBody($this->quote, $this->rate))->assertCreated();
});

it('refuses rate and time in the issue itself before drawing a number', function () {
    $positions = InvoiceController::positions(auric444aBody($this->quote, $this->rate), strict: true);
    $counter = NumberCounter::query()->max('counter');

    expect(fn () => app(IssueInvoice::class)->positions($this->quote->case->primaryContact(), $this->quote->case, $positions, '2026-12-01'))
        ->toThrow(ValidationException::class, AURIC444A_BESIDE_RATE)
        ->and(NumberCounter::query()->max('counter'))->toBe($counter)
        ->and(Invoice::count())->toBe(0);
});

it('locks project, quotes, lines and rates in that order when one rate is issued', function () {
    $locked = [];
    DB::listen(function ($query) use (&$locked) {
        if (str_ends_with($query->sql, 'for update') && preg_match('/from "(client_cases|cases|quotes|quote_items|payment_installments)"/', $query->sql, $table)) {
            $locked[] = $table[1];
        }
    });

    app(IssueInvoice::class)($this->rate);

    expect($locked)->toBe([$this->quote->case->getTable(), 'quotes', 'quote_items', 'payment_installments']);
});

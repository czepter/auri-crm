<?php

use App\Crm\Models\Contact;
use App\Documents\Support\DocumentMergeData;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Support\InvoiceMergeData;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('documents');
    Bus::fake();

    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

/**
 * AURIC-329: 6 h at 187,50 €, a fixed Anfahrt, an Album the client keeps and
 * a Fotobuch the client switches off, accepted through AcceptQuote.
 *
 * @param  array<string, mixed>  $discount
 * @return array{0: Quote, 1: list<array<string, string>>, 2: array<string, mixed>}
 */
function acceptedHourlyFinalInvoice(string $vatMode, array $discount = [], int $timeSortOrder = 0): array
{
    app(UpdateStudioSetting::class)('vat_mode', $vatMode, null);

    $project = bookedContactProject();
    $quote = Quote::factory()->create([
        'case_id' => $project->id,
        'status' => QuoteStatus::Draft,
        'pricing_mode' => 'choice',
        'hourly_rate' => 18_750,
        'min_hours' => 4,
        'max_hours' => 10,
        'hours' => 4,
        'time_title' => 'Begleitung',
        'time_sort_order' => $timeSortOrder,
        ...$discount,
    ]);
    $quote->items()->createMany([
        ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 4_990, 'sort_order' => 0],
        ['title' => 'Album', 'quantity' => 1, 'unit_price' => 33_333, 'sort_order' => 1, 'selectable' => true, 'selected' => false],
        ['title' => 'Fotobuch', 'quantity' => 2, 'unit_price' => 12_500, 'sort_order' => 2, 'selectable' => true, 'selected' => true],
    ]);
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Sent, 'sent_at' => now()])->save();

    $album = $quote->items()->where('title', 'Album')->value('public_id');
    $quote = app(AcceptQuote::class)($quote->fresh(), Contact::factory()->create(), null, hours: 6, selectedItemIds: [$album]);

    $plan = app(CreatePaymentPlan::class)($project, $quote->gross(), ['2026-09-01']);
    $invoice = app(IssueInvoice::class)($plan->installments()->sole());
    $data = app(InvoiceMergeData::class)->forInvoice($invoice->fresh())['invoice'];

    return [$quote, $data['lines'], $data];
}

function centsOf(string $money): int
{
    return (str_starts_with($money, '−') ? -1 : 1) * (int) preg_replace('/\D/', '', $money);
}

dataset('vat modes', ['19 % USt.' => 'standard', '§ 19' => 'small_business']);

it('lists the hours, the fixed and the chosen lines and leaves the switched-off one out', function (string $vatMode) {
    [$quote, $lines] = acceptedHourlyFinalInvoice($vatMode);

    expect(array_column($lines, 'title'))->toBe(['Begleitung', 'Anfahrt', 'Album'])
        ->and(array_sum(array_map(fn (array $line) => centsOf($line['total']), $lines)))->toBe((int) $quote->net)
        ->and((int) $quote->net)->toBe(6 * 18_750 + 4_990 + 33_333);
})->with('vat modes');

it('places the hours where the quote puts them', function () {
    [, $lines] = acceptedHourlyFinalInvoice('standard', timeSortOrder: 2);

    expect(array_column($lines, 'title'))->toBe(['Anfahrt', 'Album', 'Begleitung']);
});

it('adds up to the net with a visible discount', function (string $vatMode) {
    [$quote, $lines, $data] = acceptedHourlyFinalInvoice($vatMode, ['discount_type' => 'percentage', 'discount_value' => 700]);

    expect(array_column($lines, 'title'))->toBe(['Begleitung', 'Anfahrt', 'Album', 'Rabatt'])
        ->and($lines[1]['unitPrice'])->toBe(DocumentMergeData::money(4_990))
        ->and(array_sum(array_map(fn (array $line) => centsOf($line['total']), $lines)))->toBe((int) $quote->net)
        ->and(centsOf($data['totalNet']))->toBe((int) $quote->net);
})->with('vat modes');

it('states a hidden discount as its own Rabatt line', function (string $vatMode) {
    [$quote, $lines, $data] = acceptedHourlyFinalInvoice($vatMode, ['discount_type' => 'percentage', 'discount_value' => 700, 'discount_hidden' => true]);

    expect(array_column($lines, 'title'))->toBe(['Begleitung', 'Anfahrt', 'Album', 'Rabatt'])
        ->and($lines[0]['unitPrice'])->toBe(DocumentMergeData::money(18_750))
        ->and(centsOf($lines[3]['total']))->toBe(-(int) $quote->discount_amount)
        ->and(array_sum(array_map(fn (array $line) => centsOf($line['total']), $lines)))->toBe((int) $quote->net)
        ->and(centsOf($data['totalNet']))->toBe((int) $quote->net);
})->with('vat modes');

it('gives every position its tax rate', function (string $vatMode, string $rate) {
    [, $lines] = acceptedHourlyFinalInvoice($vatMode, ['discount_type' => 'percentage', 'discount_value' => 700]);

    expect(array_column(array_slice($lines, 0, 3), 'vatRate'))->toBe([$rate, $rate, $rate])
        ->and($lines[3]['vatRate'])->toBe('');
})->with([
    '19 % USt.' => ['standard', '19 %'],
    '§ 19' => ['small_business', '0 %'],
]);

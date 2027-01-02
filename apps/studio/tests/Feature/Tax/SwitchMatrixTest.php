<?php

use App\Enums\StaffRole;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\UpdatePaymentPlan;
use App\Payments\Models\Invoice;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Actions\UpdateQuote;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Tax\Support\TaxCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('zero_rate_note', 'Steuerfrei nach Vorgabe.', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('prices_include_vat', true, null);
    app(UpdateStudioSetting::class)('vat_note', 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.', null);
});

function matrixCents(string $money): int
{
    return (int) preg_replace('/[^\d-]/u', '', str_replace('−', '-', $money));
}

/** @param  iterable<array{rate: int, net: int, vat: int}>  $lines @return array<int, array{0: int, 1: int}> rate => [gross, vat] */
function matrixByRate(iterable $lines): array
{
    $sums = [];

    foreach ($lines as $line) {
        $sums[$line['rate']] ??= [0, 0];
        $sums[$line['rate']][0] += $line['net'] + $line['vat'];
        $sums[$line['rate']][1] += $line['vat'];
    }

    krsort($sums);

    return array_filter($sums, fn (array $sum) => $sum !== [0, 0]);
}

/** "19 %" as 1900. */
function matrixRate(string $printed): int
{
    return (int) round((float) str_replace(',', '.', $printed) * 100);
}

/** @param  array<int, int>  $gross  rate => gross */
function matrixExpected(array $gross): array
{
    krsort($gross);
    $sums = [];

    foreach ($gross as $rate => $cents) {
        $sums[$rate] = [$cents, (new TaxCalculator)->vatFromGross($cents, $rate)];
    }

    return $sums;
}

/** Books one position of the quote on a free invoice and returns the editor's line. */
function matrixFreeInvoice(mixed $test, mixed $project, ?string $category = null): array
{
    $lines = $test->get('/rechnungen/neu')->viewData('page')['props']['quoteLines'][$project->public_id];
    $line = $category === null ? $lines[0] : collect($lines)->firstWhere('taxCategory', $category);
    $test->post('/rechnungen', [
        'case_id' => $project->public_id,
        'contact_id' => $project->primaryContact()->public_id,
        'due_on' => '2026-12-01',
        'items' => [[
            'title' => $line['title'], 'quantity' => $line['quantity'], 'unit_price' => $line['unitPrice'],
            'discount_type' => $line['discountType'], 'discount_value' => $line['discountValue'],
            'tax_category' => $line['taxCategory'], 'quote_item_id' => $line['id'], 'time_quote_id' => $line['timeQuoteId'],
        ]],
    ])->assertSessionHasNoErrors()->assertRedirect();

    return $line;
}

dataset('switched quotes', function () {
    foreach ([['standard'], ['reduced'], ['standard', 'reduced'], ['standard', 'reduced', 'zero']] as $categories) {
        foreach ([false, true] as $discount) {
            foreach ([false, true] as $time) {
                foreach (['after', 'deposit', 'free', 'free before'] as $billing) {
                    // A free invoice over the only position leaves no rate to issue.
                    if (str_starts_with($billing, 'free') && count($categories) === 1 && ! $time) {
                        continue;
                    }

                    yield implode('+', $categories).($discount ? ' discount' : '').($time ? ' time' : '').' '.$billing => [$categories, $discount, $time, $billing];
                }
            }
        }
    }
});

it('taxes every invoice of a § 19 quote after the switch by category', function (array $categories, bool $discount, bool $time, string $billing) {
    $prices = ['standard' => 60_000, 'reduced' => 30_000, 'zero' => 10_000];
    $rates = ['standard' => 1900, 'reduced' => 700, 'zero' => 0];
    $project = bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id]);

    app(UpdateQuote::class)($quote, [
        ...($time ? ['pricing_mode' => 'choice', 'hourly_rate' => 20_000, 'min_hours' => 4, 'max_hours' => 10, 'hours' => 4, 'time_title' => 'Begleitung'] : []),
        ...($discount ? ['discount_type' => 'percentage', 'discount_value' => 1000] : []),
        'items' => array_map(fn (string $category) => ['title' => $category, 'quantity' => 1, 'unit_price' => $prices[$category], 'tax_category' => $category], $categories),
    ]);
    app(MarkQuoteSent::class)($quote->fresh(), 'email');
    app(AcceptQuote::class)($quote->fresh(), $project->primaryContact(), '127.0.0.1', hours: $time ? 4 : null);

    $share = fn (int $cents) => $discount ? intdiv($cents * 9, 10) : $cents;
    $whole = [];
    foreach ($categories as $category) {
        $whole[$rates[$category]] = $share($prices[$category]);
    }
    if ($time) {
        $whole[1900] = ($whole[1900] ?? 0) + $share(80_000);
    }
    $total = array_sum($whole);
    expect($quote->fresh()->gross())->toBe($total);

    $admin = staffMember(StaffRole::Admin);
    $switch = fn () => $this->actingAs($admin, 'staff')
        ->patch('/einstellungen/ust', ['vat_mode' => 'standard', 'vat_rate' => 1900, 'vat_valid_from' => '2026-01-01'])
        ->assertSessionHasNoErrors();
    $remaining = $whole;

    if (str_starts_with($billing, 'free')) {
        if ($billing === 'free') {
            $switch();
        }
        $line = matrixFreeInvoice($this->actingAs($admin, 'staff'), $project);
        $remaining[$rates[$line['taxCategory']]] -= $share($line['timeQuoteId'] === null ? $prices[$line['taxCategory']] : 80_000);
        $remaining = array_filter($remaining);
    }

    $open = array_sum($remaining);
    $first = intdiv($open * 3, 10);
    $amounts = [$first, $first, $open - 2 * $first];
    $plan = app(CreatePaymentPlan::class)($project, $open, ['2026-09-01', '2026-10-01', '2026-11-01']);
    $plan = app(UpdatePaymentPlan::class)($plan->fresh(), $open, $plan->installments()->get()->values()->map(fn ($row, int $index) => [
        'public_id' => $row->public_id, 'amount' => $amounts[$index], 'due_on' => $row->due_on->toDateString(),
    ])->all());

    $invoices = [];
    foreach ($plan->installments()->orderBy('sort_order')->get() as $index => $rate) {
        if ($billing === 'deposit' && $index === 0) {
            $invoices[] = app(IssueInvoice::class)($rate);

            continue;
        }

        if ($index === ['after' => 0, 'deposit' => 1, 'free before' => 0, 'free' => -1][$billing]) {
            $switch();
        }

        $preview = $this->actingAs($admin, 'staff')->postJson('/rechnungen/vorschau', [
            'case_id' => $project->public_id, 'format' => 'figures', 'items' => [['installment_id' => $rate->public_id]],
        ])->assertOk()->json('figures');
        $invoice = app(IssueInvoice::class)($rate->fresh());
        $figures = InvoiceFigures::forInvoice($invoice->fresh(['items.installment', 'installments.plan.case', 'case']));

        expect($preview['vatLines'])->toEqual($figures->rates)
            ->and($figures->net + $figures->vat - $figures->offset)->toBe($amounts[$index])
            ->and($figures->gross)->toBe($amounts[$index]);
        $invoices[] = $invoice;
    }

    $invoices = collect($invoices)->map(fn (Invoice $invoice) => $invoice->fresh(['items.installment', 'installments.plan.case', 'case', 'contact', 'creditNotes']));
    $billed = $billing === 'deposit' ? $invoices->slice(1) : $invoices;

    // A § 19 deposit carries no VAT, so the documents after it state the whole.
    expect(matrixByRate($billed->flatMap(fn (Invoice $invoice) => InvoiceFigures::forInvoice($invoice)->rates)))->toBe(matrixExpected($remaining));

    $final = app(InvoiceMergeData::class)->forInvoice($invoices->last())['invoice'];
    $block = array_column($final['vatLines'], 'rate');
    $lineRates = array_values(array_unique(array_filter(array_column($final['lines'], 'vatRate'))));
    sort($block);
    sort($lineRates);

    expect($lineRates)->toBe($block)
        ->and(matrixCents($final['totalGross']))->toBe($open)
        ->and(matrixCents($final['totalVat']))->toBe(array_sum(array_column(matrixExpected($remaining), 1)))
        ->and(matrixCents($final['totalNet']) + matrixCents($final['totalVat']))->toBe($open);
})->with('switched quotes');

it('keeps the category of a reduced rate that changed with the switch', function () {
    [$first, $second] = taxedPlan(['standard' => 60_000, 'reduced' => 40_000], [55_000, 45_000]);
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch('/einstellungen/ust', ['vat_mode' => 'standard', 'vat_rate' => 1900, 'vat_rate_reduced' => 800, 'vat_valid_from' => '2026-01-01'])
        ->assertSessionHasNoErrors();

    $invoices = [app(IssueInvoice::class)($first->fresh()), app(IssueInvoice::class)($second->fresh())];

    expect(matrixByRate(collect($invoices)->flatMap(fn (Invoice $invoice) => InvoiceFigures::forInvoice($invoice->fresh(['items.installment', 'installments.plan.case', 'case']))->rates)))
        ->toBe(matrixExpected([1900 => 60_000, 800 => 40_000]));
});

it('adds up to the cent after a free invoice over the reduced position', function (array $discount, array $prices, bool $before) {
    $project = bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id]);
    app(UpdateQuote::class)($quote, [
        ...$discount,
        'items' => array_map(fn (array $item) => ['title' => $item[0], 'quantity' => $item[2], 'unit_price' => $item[1], 'tax_category' => $item[0]], $prices),
    ]);
    app(MarkQuoteSent::class)($quote->fresh(), 'email');
    app(AcceptQuote::class)($quote->fresh(), $project->primaryContact(), '127.0.0.1');
    $total = $quote->fresh()->gross();

    $admin = staffMember(StaffRole::Admin);
    $switch = fn () => $this->actingAs($admin, 'staff')
        ->patch('/einstellungen/ust', ['vat_mode' => 'standard', 'vat_rate' => 1900, 'vat_valid_from' => '2026-01-01'])
        ->assertSessionHasNoErrors();
    if (! $before) {
        $switch();
    }
    matrixFreeInvoice($this->actingAs($admin, 'staff'), $project, 'reduced');
    if ($before) {
        $switch();
    }

    $free = Invoice::query()->latest('id')->firstOrFail()->fresh(['items.installment', 'installments.plan.case', 'case']);
    $open = $total - InvoiceFigures::forInvoice($free)->gross;
    $first = intdiv($open * 3, 10);
    $plan = app(CreatePaymentPlan::class)($project, $open, ['2026-09-01', '2026-10-01']);
    $plan = app(UpdatePaymentPlan::class)($plan->fresh(), $open, $plan->installments()->get()->values()->map(fn ($row, int $index) => [
        'public_id' => $row->public_id, 'amount' => [$first, $open - $first][$index], 'due_on' => $row->due_on->toDateString(),
    ])->all());
    $invoices = $plan->installments()->orderBy('sort_order')->get()->map(fn ($rate) => app(IssueInvoice::class)($rate->fresh()));

    $last = $invoices->last()->fresh(['items.installment', 'installments.plan.case', 'case', 'contact', 'creditNotes']);
    $final = app(InvoiceMergeData::class)->forInvoice($last)['invoice'];

    expect(array_sum(array_map(fn (array $line) => matrixCents($line['total']), $final['lines'])))->toBe($open)
        ->and(matrixCents($final['totalGross']))->toBe($open)
        ->and(matrixCents($final['totalNet']) + matrixCents($final['totalVat']))->toBe($open);

    $billed = matrixByRate($invoices->flatMap(fn (Invoice $invoice) => InvoiceFigures::forInvoice($invoice->fresh(['items.installment', 'installments.plan.case', 'case']))->rates));
    $block = matrixByRate(collect($final['vatLines'])->map(fn (array $line) => ['rate' => matrixRate($line['rate']), 'net' => matrixCents($line['net']), 'vat' => matrixCents($line['vat'])]));
    $lineGross = [];
    foreach ($final['lines'] as $line) {
        $rate = matrixRate($line['vatRate']);
        $lineGross[$rate] = ($lineGross[$rate] ?? 0) + matrixCents($line['total']);
    }
    krsort($lineGross);

    expect(array_map(fn (array $sum) => $sum[0], $billed))->toBe($lineGross)
        ->and($billed)->toBe(matrixExpected($lineGross))
        ->and(matrixCents($final['totalVat']))->toBe(array_sum(array_column($billed, 1)))
        ->and($block)->toBe(matrixByRate(InvoiceFigures::forInvoice($last)->rates));
})->with([
    'percentage' => [['discount_type' => 'percentage', 'discount_value' => 1300], [['standard', 137_731, 1], ['reduced', 41_117, 1], ['zero', 9_999, 1]]],
    'amount' => [['discount_type' => 'amount', 'discount_value' => 7_777], [['standard', 137_731, 1], ['reduced', 41_117, 1], ['zero', 9_999, 1]]],
    'hidden' => [['discount_type' => 'amount', 'discount_value' => 7_777, 'discount_hidden' => true], [['standard', 33_333, 3], ['reduced', 11_111, 2], ['zero', 5_557, 1]]],
    'odd prices' => [['discount_type' => 'percentage', 'discount_value' => 333], [['standard', 100_001, 1], ['reduced', 99_999, 1], ['reduced', 1_003, 7]]],
])->with(['free after' => [false], 'free before' => [true]]);

it('taxes by category after the reduced rate was corrected for the same day', function (bool $underSmallBusiness, bool $depositFirst) {
    $admin = staffMember(StaffRole::Admin);
    $save = fn (int $reduced) => $this->actingAs($admin, 'staff')
        ->patch('/einstellungen/ust', ['vat_mode' => 'standard', 'vat_rate' => 1900, 'vat_rate_reduced' => $reduced, 'vat_valid_from' => '2026-01-01'])
        ->assertSessionHasNoErrors();
    if (! $underSmallBusiness) {
        $save(800);
    }
    // 714 € regular and 432 € reduced, both prices with VAT in them.
    [$first, $second] = $underSmallBusiness
        ? taxedPlan(['standard' => 71_400, 'reduced' => 43_200], [40_000, 74_600])
        : (function () {
            $project = bookedContactProject();
            $quote = Quote::factory()->create(['case_id' => $project->id]);
            app(UpdateQuote::class)($quote, ['items' => [
                ['title' => 'standard', 'quantity' => 1, 'unit_price' => 71_400, 'tax_category' => 'standard'],
                ['title' => 'reduced', 'quantity' => 1, 'unit_price' => 43_200, 'tax_category' => 'reduced'],
            ]]);
            app(MarkQuoteSent::class)($quote->fresh(), 'email');
            app(AcceptQuote::class)($quote->fresh(), $project->primaryContact(), '127.0.0.1');
            expect($quote->fresh()->gross())->toBe(114_600);
            $plan = app(CreatePaymentPlan::class)($project, 114_600, ['2026-09-01', '2026-10-01']);
            $plan = app(UpdatePaymentPlan::class)($plan->fresh(), 114_600, $plan->installments()->get()->values()->map(fn ($row, int $index) => [
                'public_id' => $row->public_id, 'amount' => [40_000, 74_600][$index], 'due_on' => $row->due_on->toDateString(),
            ])->all());

            return $plan->installments()->orderBy('sort_order')->get()->all();
        })();
    if ($underSmallBusiness) {
        $save(800);
    }

    $invoices = [];
    if ($depositFirst) {
        $invoices[] = app(IssueInvoice::class)($first->fresh());
    }
    $save(900);
    if (! $depositFirst) {
        $invoices[] = app(IssueInvoice::class)($first->fresh());
    }
    $invoices[] = app(IssueInvoice::class)($second->fresh());

    $invoices = collect($invoices)->map(fn (Invoice $invoice) => $invoice->fresh(['items.installment', 'installments.plan.case', 'case']));
    $lines = $invoices->flatMap(fn (Invoice $invoice) => InvoiceFigures::forInvoice($invoice)->rates);
    $stored = $invoices->flatMap(fn (Invoice $invoice) => $invoice->items->flatMap(fn ($item) => $item->tax_lines));
    $sums = $stored->groupBy('category')->map(fn ($group) => $group->sum('net') + $group->sum('vat'));

    expect(matrixByRate($lines)[1900])->toBe(matrixExpected([1900 => 71_400])[1900])
        ->and($sums->sortKeys()->all())->toBe(['reduced' => 43_200, 'standard' => 71_400])
        // 9 % of the whole reduced share, whatever a deposit already carried at 8 %.
        ->and($lines->sum('vat'))->toBe(11_400 + (new TaxCalculator)->vatFromGross(43_200, 900));
})->with(['taxed quote' => [false], '§ 19 quote' => [true]])->with(['all after' => [false], 'deposit before' => [true]]);

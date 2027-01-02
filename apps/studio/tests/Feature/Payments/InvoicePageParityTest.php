<?php

use App\Documents\Support\DocumentMergeData;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Actions\UpdatePaymentPlan;
use App\Payments\Models\Invoice;
use App\Payments\Support\InvoiceDocument;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::store('redis')->flush();
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

/**
 * @param  list<array{title: string, unit_price: int, vat_rate?: ?int}>  $items
 * @param  list<int>  $amounts
 * @return array{0: Invoice, 1: Invoice}
 */
function finalInvoicePair(array $items, array $amounts, int $deviation = 0): array
{
    $project = bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft]);

    foreach ($items as $index => $item) {
        $quote->items()->create(['quantity' => 1, 'sort_order' => $index, ...$item]);
    }

    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $plan = app(CreatePaymentPlan::class)($project, array_sum($amounts), array_fill(0, count($amounts), '2026-09-01'));
    $rows = $plan->installments()->orderBy('sort_order')->get();
    $plan = app(UpdatePaymentPlan::class)($plan->fresh(), array_sum($amounts), $rows->map(fn ($row, int $i) => [
        'public_id' => $row->public_id,
        'amount' => $amounts[$i],
        'due_on' => $row->due_on->toDateString(),
    ])->all());

    [$depositRate, $finalRate] = $plan->installments()->orderBy('sort_order')->get()->all();
    $deposit = app(IssueInvoice::class)($depositRate)->fresh();

    if ($deviation !== 0) {
        $plan = app(UpdatePaymentPlan::class)($plan->fresh(), array_sum($amounts) + $deviation, [
            ['public_id' => $depositRate->public_id, 'amount' => $amounts[0], 'due_on' => $depositRate->due_on->toDateString()],
            ['public_id' => $finalRate->public_id, 'amount' => $amounts[1] + $deviation, 'due_on' => $finalRate->due_on->toDateString()],
        ]);
        $finalRate = $plan->installments()->orderBy('sort_order')->get()[1];
    }

    $final = app(IssueInvoice::class)($finalRate->fresh())->fresh(['items.installment', 'installments', 'contact', 'case']);

    return [$deposit, $final];
}

it('matches PDF rendered lines and amounts in InvoiceDocument::page() for a normal final invoice', function () {
    [$deposit, $final] = finalInvoicePair(
        [['title' => 'Hochzeitsreportage', 'unit_price' => 100_000]],
        [35_700, 83_300],
    );

    $merge = app(InvoiceMergeData::class)->forInvoice($final);
    $page = InvoiceDocument::forInvoice($final, $merge)->page();
    $pdfHtml = app(RenderInvoicePdf::class)->forInvoice($final);
    $depositFigures = InvoiceFigures::forInvoice($deposit);

    expect($page['smallBusiness'])->toBeFalse()
        ->and($page['showVatRates'])->toBeFalse()
        ->and($page['deviation'])->toBe('')
        ->and($page['totalGross'])->toBe(DocumentMergeData::money(119_000))
        ->and($page['depositsVat'])->toBe('−'.DocumentMergeData::money($depositFigures->vat))
        ->and($page['gross'])->toBe(DocumentMergeData::money(83_300))
        ->and($page['deposits'][0])->toMatchArray([
            'number' => $deposit->number,
            'net' => DocumentMergeData::money($depositFigures->net),
            'vat' => DocumentMergeData::money($depositFigures->vat),
            'gross' => DocumentMergeData::money($depositFigures->gross),
        ]);

    expect($pdfHtml)
        ->toContain('Hochzeitsreportage')
        ->toContain($page['totalGross'])
        ->toContain($page['deposits'][0]['net'])
        ->toContain($page['deposits'][0]['vat'])
        ->toContain('davon USt')
        ->toContain($page['depositsVat'])
        ->toContain('Restbetrag')
        ->toContain($page['gross']);
});

it('matches PDF rendered lines and amounts for a deviating final invoice', function () {
    [, $final] = finalInvoicePair(
        [['title' => 'Hochzeitsreportage', 'unit_price' => 100_000]],
        [35_700, 83_300],
        deviation: 10_000,
    );

    $merge = app(InvoiceMergeData::class)->forInvoice($final);
    $page = InvoiceDocument::forInvoice($final, $merge)->page();
    $pdfHtml = app(RenderInvoicePdf::class)->forInvoice($final);

    expect($page['deviation'])->toBe('+'.DocumentMergeData::money(10_000))
        ->and($page['gross'])->toBe(DocumentMergeData::money(93_300))
        ->and($page['depositsVat'])->toBe('−'.DocumentMergeData::money(5_700));

    expect($pdfHtml)
        ->toContain('Abweichung vom Angebot')
        ->toContain($page['deviation'])
        ->toContain('davon USt')
        ->toContain($page['depositsVat'])
        ->toContain('Restbetrag')
        ->toContain($page['gross']);
});

it('matches PDF rendered lines and amounts for mixed VAT (19 % and 7 %) final invoice', function () {
    [$deposit, $final] = finalInvoicePair(
        [
            ['title' => 'Reportage', 'unit_price' => 120_000, 'vat_rate' => null],
            ['title' => 'Fotobuch', 'unit_price' => 50_000, 'vat_rate' => 700],
        ],
        [58_890, 137_410],
    );

    $merge = app(InvoiceMergeData::class)->forInvoice($final);
    $page = InvoiceDocument::forInvoice($final, $merge)->page();
    $pdfHtml = app(RenderInvoicePdf::class)->forInvoice($final);
    $depositVat = InvoiceFigures::forInvoice($deposit)->vat;

    expect($page['smallBusiness'])->toBeFalse()
        ->and($page['showVatRates'])->toBeTrue()
        ->and(array_column($page['lines'], 'vatRate'))->toBe(['19 %', '7 %'])
        ->and($page['depositsVat'])->toBe('−'.DocumentMergeData::money($depositVat))
        ->and($page['gross'])->toBe(DocumentMergeData::money(137_410));

    expect($pdfHtml)
        ->toContain('19 %')
        ->toContain('7 %')
        ->toContain('davon USt')
        ->toContain($page['depositsVat'])
        ->toContain('Restbetrag')
        ->toContain($page['gross']);
});

it('matches PDF rendered lines and amounts for a § 19 small_business final invoice', function () {
    $note = 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.';
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', $note, null);

    [, $final] = finalInvoicePair(
        [['title' => 'Hochzeitsreportage', 'unit_price' => 100_000]],
        [30_000, 70_000],
    );

    $merge = app(InvoiceMergeData::class)->forInvoice($final);
    $page = InvoiceDocument::forInvoice($final, $merge)->page();
    $pdfHtml = app(RenderInvoicePdf::class)->forInvoice($final);

    expect($page['smallBusiness'])->toBeTrue()
        ->and($page['showVatRates'])->toBeFalse()
        ->and($page['depositsVat'])->toBeNull()
        ->and($page['gross'])->toBe(DocumentMergeData::money(70_000))
        ->and($page['vatNote'])->toBe($note)
        ->and($page['summaryRows'])->toBe([['Gesamtbetrag', DocumentMergeData::money(70_000), true]]);

    expect($pdfHtml)
        ->toContain('Restbetrag')
        ->toContain($page['gross'])
        ->toContain($note)
        ->not->toContain('davon USt')
        ->not->toContain('· netto')
        ->not->toContain('<td>Netto</td>')
        ->not->toContain("Umsatzsteuer 19\u{00A0}%");
});

it('computes depositsVat and flags safely from legacy snapshots missing smallBusiness and vatAmount', function () {
    [, $final] = finalInvoicePair(
        [['title' => 'Hochzeitsreportage', 'unit_price' => 100_000]],
        [35_700, 83_300],
    );

    $legacy = app(InvoiceMergeData::class)->forInvoice($final);
    unset($legacy['invoice']['smallBusiness'], $legacy['invoice']['deposits'][0]['vatAmount']);

    $page = InvoiceDocument::forInvoice($final, $legacy)->page();

    expect($page['smallBusiness'])->toBeFalse()
        ->and($page['depositsVat'])->toBe('−'.DocumentMergeData::money(5_700))
        ->and($page['gross'])->toBe(DocumentMergeData::money(83_300))
        ->and($page['showVatRates'])->toBeFalse();

    $legacy['invoice']['deposits'][0]['vat'] = '−57,00 €';
    expect(InvoiceDocument::forInvoice($final, $legacy)->depositsVat())->toBe(DocumentMergeData::money(5_700));
});

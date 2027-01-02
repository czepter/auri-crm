<?php

use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Actions\RenderQuotePdf;
use App\Quotes\Actions\UpdateQuote;
use App\Quotes\Data\QuoteData;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// AURIC-409: 6 h zu 200 € tragen den Satz des Studios (19 %), das Album seinen eigenen (7 %).

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

function auric409HourlyQuote(?int $albumRate = 700, string $vatMode = 'standard'): Quote
{
    app(UpdateStudioSetting::class)('vat_mode', $vatMode, null);

    $project = bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id]);

    app(UpdateQuote::class)($quote, [
        'pricing_mode' => 'choice',
        'hourly_rate' => 20_000,
        'min_hours' => 4,
        'max_hours' => 10,
        'hours' => 6,
        'items' => [['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000, 'tax_category' => $albumRate === 700 ? 'reduced' : 'standard']],
    ]);
    app(MarkQuoteSent::class)($quote->fresh(), 'email');

    return $quote->fresh(['items', 'case']);
}

function auric409AcceptHourly(Quote $quote): Quote
{
    return app(AcceptQuote::class)($quote, $quote->case->primaryContact(), '127.0.0.1', hours: 6)->fresh(['items', 'case']);
}

$mixed = [
    ['rate' => 1900, 'net' => 120_000, 'vat' => 22_800],
    ['rate' => 700, 'net' => 50_000, 'vat' => 3_500],
];

it('freezes the VAT of the hours at the studio rate when sent', function () {
    $quote = auric409HourlyQuote();

    expect((int) $quote->net)->toBe(170_000)
        ->and((int) $quote->vat_amount)->toBe(26_300);
});

it('keeps the VAT of the hours at the studio rate on acceptance', function () use ($mixed) {
    $quote = auric409AcceptHourly(auric409HourlyQuote());

    expect((int) $quote->net)->toBe(170_000)
        ->and((int) $quote->vat_amount)->toBe(26_300)
        ->and($quote->vatLines())->toBe($mixed)
        ->and($quote->gross())->toBe(196_300);
});

it('shows the hours at the studio rate in the portal', function () use ($mixed) {
    $quote = auric409HourlyQuote();
    $sent = QuoteData::forPortal($quote);
    $accepted = auric409AcceptHourly($quote);

    expect($sent->vatLines)->toBe($mixed)
        ->and($sent->vatAmount)->toBe(26_300)
        ->and(QuoteData::forPortal($accepted)->vatLines)->toBe($mixed)
        ->and(QuoteData::fromModel($accepted)->vatLines)->toBe($mixed);
});

it('prints the hours at the studio rate in the PDF', function () {
    $quote = auric409HourlyQuote();
    $sent = app(RenderQuotePdf::class)->html($quote);
    $accepted = app(RenderQuotePdf::class)->html(auric409AcceptHourly($quote));

    // 4 h: 800 € + 152 € USt. + 500 € + 35 €; 10 h: 2.000 € + 380 € + 500 € + 35 €.
    expect($sent)->toContain("1.487,00\u{00a0}€ – 2.915,00\u{00a0}€")
        ->and($accepted)->toContain("228,00\u{00a0}€")
        ->and($accepted)->toContain("35,00\u{00a0}€")
        ->and($accepted)->toContain("1.963,00\u{00a0}€")
        ->and($accepted)->not->toContain("119,00\u{00a0}€");
});

it('splits the Anzahlung and the Endrechnung over both rates', function () {
    $quote = auric409AcceptHourly(auric409HourlyQuote());
    $plan = app(CreatePaymentPlan::class)($quote->case, 196_300, ['2026-09-01', '2026-10-01']);
    [$deposit, $rest] = $plan->installments()->orderBy('sort_order')->get()->all();
    $deposit->update(['amount' => 98_150]);
    $rest->update(['amount' => 98_150]);

    // 1.428 € bei 19 % und 535 € bei 7 % brutto, je zur Hälfte.
    $half = [
        ['rate' => 1900, 'net' => 60_000, 'vat' => 11_400],
        ['rate' => 700, 'net' => 25_000, 'vat' => 1_750],
    ];
    $first = app(IssueInvoice::class)($deposit->fresh());
    $final = app(IssueInvoice::class)($rest->fresh());

    expect(InvoiceFigures::forInvoice($first->fresh())->rates)->toBe($half)
        ->and(InvoiceFigures::forInvoice($final->fresh())->rates)->toBe($half)
        ->and(app(InvoiceMergeData::class)->forInvoice($final->fresh())['invoice']['totalVat'])->toBe("263,00\u{00a0}€");
});

it('taxes hours and a line without its own rate at the studio rate', function () {
    $quote = auric409AcceptHourly(auric409HourlyQuote(albumRate: null));

    expect((int) $quote->vat_amount)->toBe(32_300)
        ->and($quote->vatLines())->toBe([['rate' => 1900, 'net' => 170_000, 'vat' => 32_300]]);
});

it('adds no VAT to hours under § 19', function () {
    $quote = auric409AcceptHourly(auric409HourlyQuote(vatMode: 'small_business'));

    expect((int) $quote->vat_amount)->toBe(0)
        ->and($quote->vatLines())->toBe([])
        ->and($quote->gross())->toBe(170_000);
});

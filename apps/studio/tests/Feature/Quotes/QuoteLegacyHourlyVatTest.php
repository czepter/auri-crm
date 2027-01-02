<?php

use App\Documents\Support\DocumentMergeData;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Support\InvoiceFigures;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Actions\RenderQuotePdf;
use App\Quotes\Actions\ReviseQuote;
use App\Quotes\Actions\UpdateQuote;
use App\Quotes\Data\QuoteData;
use App\Quotes\Models\Quote;
use App\Quotes\Notifications\QuoteAcceptanceConfirmation;
use App\Quotes\Notifications\QuoteSent;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// AURIC-409: ein vor dem Update gesendetes Angebot behält seine Steuer.

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
});

function auric409LegacySentQuote(bool $legacy = true): Quote
{
    $project = bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id]);

    app(UpdateQuote::class)($quote, [
        'pricing_mode' => 'choice',
        'hourly_rate' => 20_000,
        'min_hours' => 4,
        'max_hours' => 10,
        'hours' => 6,
        'items' => [['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000, 'tax_category' => 'reduced']],
    ]);
    app(MarkQuoteSent::class)($quote->fresh(), 'email');

    if ($legacy) {
        DB::table('quotes')->where('id', $quote->id)->update(['vat_amount' => 11_900, 'vat_covers_time' => false]);
    }

    return $quote->fresh(['items', 'case']);
}

function auric409LegacyAccept(Quote $quote): Quote
{
    return app(AcceptQuote::class)($quote, $quote->case->primaryContact(), '127.0.0.1', hours: 6)->fresh(['items', 'case']);
}

function auric409LegacyMailText(object $notification, Quote $quote): string
{
    return implode("\n", $notification->toMail($quote->case->primaryContact())->introLines);
}

it('keeps the old VAT when a quote sent before the update is accepted', function () {
    $quote = auric409LegacyAccept(auric409LegacySentQuote());
    $pdf = app(RenderQuotePdf::class)->html($quote);

    expect((int) $quote->vat_amount)->toBe(11_900)
        ->and($quote->gross())->toBe(181_900)
        ->and($quote->vatLines())->toBe([['rate' => 700, 'net' => 170_000, 'vat' => 11_900]])
        ->and(QuoteData::forPortal($quote)->vatCoversTime)->toBeFalse()
        ->and($pdf)->toContain('USt. 7 %', DocumentMergeData::money(11_900), DocumentMergeData::money(181_900))
        ->not->toContain(DocumentMergeData::money(22_800));
});

it('keeps the old split on the rates of such a quote', function () {
    $quote = auric409LegacyAccept(auric409LegacySentQuote());
    $plan = app(CreatePaymentPlan::class)($quote->case, 181_900, ['2026-09-01', '2026-10-01']);

    foreach ($plan->installments()->orderBy('sort_order')->get() as $installment) {
        $rates = InvoiceFigures::forInvoice(app(IssueInvoice::class)($installment)->fresh())->rates;

        expect($rates)->toHaveCount(1)
            ->and($rates[0]['net'] + $rates[0]['vat'])->toBe(90_950);
    }
});

it('taxes the hours anew on a revision of such a quote', function () {
    $revision = app(ReviseQuote::class)(auric409LegacySentQuote())->fresh(['items', 'case']);
    $mixed = [
        ['rate' => 1900, 'net' => 120_000, 'vat' => 22_800],
        ['rate' => 700, 'net' => 50_000, 'vat' => 3_500],
    ];

    expect($revision->status->value)->toBe('draft')
        ->and($revision->vatLines() ?: QuoteData::fromModel($revision)->vatLines)->toBe($mixed);

    app(MarkQuoteSent::class)($revision, 'email');

    expect((int) $revision->fresh()->vat_amount)->toBe(26_300)
        ->and($revision->fresh()->vat_covers_time)->toBeTrue();
});

it('names each rate in the quote mail', function () {
    $quote = auric409LegacySentQuote(legacy: false);

    expect(auric409LegacyMailText(new QuoteSent($quote), $quote))->toContain(
        'USt. 19 %: '.DocumentMergeData::money(22_800),
        'USt. 7 %: '.DocumentMergeData::money(3_500),
    );
});

it('names the old VAT in the mail of a quote sent before the update', function () {
    $quote = auric409LegacySentQuote();

    expect(auric409LegacyMailText(new QuoteSent($quote), $quote))
        ->toContain('USt. 7 %: '.DocumentMergeData::money(11_900))
        ->not->toContain('USt. 19 %');
});

it('confirms the acceptance with the total of the quote', function (bool $legacy, int $total) {
    mailDefault('quote_accepted', null, 'Summe {{ quote.total }}');
    $quote = auric409LegacyAccept(auric409LegacySentQuote($legacy));

    expect(auric409LegacyMailText(new QuoteAcceptanceConfirmation($quote), $quote))
        ->toContain(DocumentMergeData::money($total));
})->with([
    'sent after the update' => [false, 196_300],
    'sent before the update' => [true, 181_900],
]);

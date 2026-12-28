<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Support\DocumentMergeData;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Actions\RenderQuotePdf;
use App\Quotes\Actions\UpdateQuote;
use App\Quotes\Data\QuoteData;
use App\Quotes\Enums\DiscountType;
use App\Quotes\Enums\QuoteLayout;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Quotes\Notifications\QuoteSent;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::store('redis')->flush();
    Notification::fake();
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

function discountedQuoteCase(): ClientCase
{
    $case = ClientCase::factory()->create(['portal_visible' => true]);
    $case->attachContact(Contact::factory()->create(['email' => 'kunde@example.test']), CaseContactRole::Primary);

    return $case;
}

function renderMailLines(Quote $quote): string
{
    $mail = (new QuoteSent($quote->fresh(['items', 'case', 'recipientContact'])))
        ->toMail($quote->case->primaryContact());

    return implode("\n", [...$mail->introLines, ...$mail->outroLines]);
}

function euroText(int $cents): string
{
    return DocumentMergeData::money($cents);
}

/**
 * @param  list<array<string, mixed>>  $items
 * @param  array<string, mixed>  $attributes
 */
function sentDiscountedQuote(array $items, array $attributes = []): Quote
{
    $case = discountedQuoteCase();
    $quote = Quote::factory()->for($case, 'case')->create($attributes);

    foreach ($items as $index => $item) {
        QuoteItem::factory()->for($quote)->create(['sort_order' => $index, ...$item]);
    }

    $quote->recalculateTotal();
    app(MarkQuoteSent::class)($quote->fresh(), 'self');

    return $quote->fresh(['items', 'case', 'paymentStages', 'recipientContact']);
}

it('shows identical totals across studio, portal, all 6 pdf layouts and mail for item discount alone (new and legacy frozen rows)', function (bool $legacyFrozenTotal) {
    $quote = sentDiscountedQuote([
        ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'discount_type' => DiscountType::Percentage, 'discount_value' => 1000],
        ['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000],
    ]);

    expect($quote->total)->toBe(140_000)
        ->and($quote->net)->toBe(140_000)
        ->and($quote->vat_amount)->toBe(26_600)
        ->and($quote->gross())->toBe(166_600);

    if ($legacyFrozenTotal) {
        DB::table('quotes')->where('id', $quote->id)->update(['total' => 150_000]);
        $quote = $quote->fresh(['items', 'case', 'paymentStages', 'recipientContact']);
    }

    expect($quote->subtotal())->toBe(140_000);

    foreach ([QuoteData::fromModel($quote), QuoteData::forPortal($quote)] as $data) {
        expect($data->total)->toBe(140_000)
            ->and($data->discountAmount)->toBe(0)
            ->and($data->net)->toBe(140_000)
            ->and($data->vatAmount)->toBe(26_600)
            ->and(array_map(fn ($item) => $item->netTotal, $data->items))->toBe([90_000, 50_000]);
    }

    $pdf = app(RenderQuotePdf::class);
    foreach (QuoteLayout::cases() as $layout) {
        $html = $pdf->html($quote, $layout);

        expect($html)
            ->toContain(euroText(90_000))
            ->toContain(euroText(50_000))
            ->toContain(euroText(140_000))
            ->toContain(euroText(26_600))
            ->toContain(euroText(166_600))
            ->not->toContain(euroText(150_000));
    }

    $mail = renderMailLines($quote);
    expect($mail)
        ->toContain('Netto: '.euroText(140_000))
        ->toContain('USt. 19 %: '.euroText(26_600))
        ->toContain('Gesamtbetrag: '.euroText(166_600))
        ->not->toContain(euroText(150_000))
        ->not->toContain('Zwischensumme');
})->with(['new quote' => false, 'legacy frozen total' => true]);

it('shows identical totals for combined item and quote discounts (new and legacy frozen rows)', function (bool $legacyFrozenTotal) {
    $quote = sentDiscountedQuote(
        [
            ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'discount_type' => DiscountType::Percentage, 'discount_value' => 1000],
            ['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000],
        ],
        ['discount_type' => DiscountType::Percentage, 'discount_value' => 500],
    );

    if ($legacyFrozenTotal) {
        DB::table('quotes')->where('id', $quote->id)->update(['total' => 150_000]);
        $quote = $quote->fresh(['items', 'case', 'paymentStages', 'recipientContact']);
    }

    expect($quote->subtotal())->toBe(140_000)
        ->and($quote->discount_amount)->toBe(7_000)
        ->and($quote->net)->toBe(133_000)
        ->and($quote->vat_amount)->toBe(25_270)
        ->and($quote->gross())->toBe(158_270);

    foreach ([QuoteData::fromModel($quote), QuoteData::forPortal($quote)] as $data) {
        expect($data->total)->toBe(140_000)
            ->and($data->discountAmount)->toBe(7_000)
            ->and($data->net)->toBe(133_000)
            ->and($data->vatAmount)->toBe(25_270);
    }

    $pdf = app(RenderQuotePdf::class);
    foreach (QuoteLayout::cases() as $layout) {
        $html = $pdf->html($quote, $layout);

        expect($html)
            ->toContain(euroText(140_000))
            ->toContain('−'.euroText(7_000))
            ->toContain(euroText(133_000))
            ->toContain(euroText(25_270))
            ->toContain(euroText(158_270))
            ->not->toContain(euroText(150_000));
    }

    $mail = renderMailLines($quote);
    expect($mail)
        ->toContain('Zwischensumme: '.euroText(140_000))
        ->toContain('Rabatt: −'.euroText(7_000))
        ->toContain('Netto: '.euroText(133_000))
        ->toContain('USt. 19 %: '.euroText(25_270))
        ->toContain('Gesamtbetrag: '.euroText(158_270))
        ->not->toContain(euroText(150_000));
})->with(['new quote' => false, 'legacy frozen total' => true]);

it('keeps a hidden discount hidden across portal, all 6 pdf layouts and mail', function () {
    $quote = sentDiscountedQuote(
        [
            ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'discount_type' => DiscountType::Percentage, 'discount_value' => 1000],
            ['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000],
        ],
        ['discount_type' => DiscountType::Percentage, 'discount_value' => 500, 'discount_hidden' => true],
    );

    $portal = QuoteData::forPortal($quote);
    expect($portal->total)->toBe(133_000)
        ->and($portal->discountAmount)->toBe(0)
        ->and($portal->net)->toBe(133_000)
        ->and($portal->vatAmount)->toBe(25_270)
        ->and(array_sum(array_map(fn ($item) => $item->netTotal, $portal->items)))->toBe(133_000);

    $pdf = app(RenderQuotePdf::class);
    foreach (QuoteLayout::cases() as $layout) {
        $html = $pdf->html($quote, $layout);

        expect($html)
            ->toContain(euroText(133_000))
            ->toContain(euroText(25_270))
            ->toContain(euroText(158_270))
            ->not->toContain('Rabatt')
            ->not->toContain(euroText(140_000))
            ->not->toContain(euroText(150_000));
    }

    $mail = renderMailLines($quote);
    expect($mail)
        ->toContain('Netto: '.euroText(133_000))
        ->toContain('USt. 19 %: '.euroText(25_270))
        ->toContain('Gesamtbetrag: '.euroText(158_270))
        ->not->toContain('Rabatt')
        ->not->toContain('Zwischensumme');
});

it('shows identical mixed-VAT totals (19 % and 7 %) with item discounts', function () {
    $quote = sentDiscountedQuote([
        ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'discount_type' => DiscountType::Percentage, 'discount_value' => 1000, 'vat_rate' => 1900],
        ['title' => 'Fotobuch', 'quantity' => 1, 'unit_price' => 50_000, 'vat_rate' => 700],
    ]);

    expect($quote->subtotal())->toBe(140_000)
        ->and($quote->net)->toBe(140_000)
        ->and($quote->vat_amount)->toBe(20_600)
        ->and($quote->gross())->toBe(160_600);

    foreach ([QuoteData::fromModel($quote), QuoteData::forPortal($quote)] as $data) {
        expect($data->total)->toBe(140_000)
            ->and($data->net)->toBe(140_000)
            ->and($data->vatAmount)->toBe(20_600)
            ->and($data->vatLines)->toBe([
                ['rate' => 1900, 'net' => 90_000, 'vat' => 17_100],
                ['rate' => 700, 'net' => 50_000, 'vat' => 3_500],
            ]);
    }

    $pdf = app(RenderQuotePdf::class);
    foreach (QuoteLayout::cases() as $layout) {
        $html = $pdf->html($quote, $layout);

        expect($html)
            ->toContain(euroText(140_000))
            ->toContain('USt. 19 %')
            ->toContain(euroText(17_100))
            ->toContain('USt. 7 %')
            ->toContain(euroText(3_500))
            ->toContain(euroText(160_600))
            ->not->toContain(euroText(150_000));
    }

    $mail = renderMailLines($quote);
    expect($mail)
        ->toContain('Netto: '.euroText(140_000))
        ->toContain('USt. 19 %: '.euroText(17_100))
        ->toContain('USt. 7 %: '.euroText(3_500))
        ->toContain('Gesamtbetrag: '.euroText(160_600));
});

it('shows discounted net as total without VAT lines under § 19 small_business', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.', null);

    $quote = sentDiscountedQuote([
        ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'discount_type' => DiscountType::Percentage, 'discount_value' => 1000],
        ['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000],
    ]);

    foreach ([QuoteData::fromModel($quote), QuoteData::forPortal($quote)] as $data) {
        expect($data->total)->toBe(140_000)
            ->and($data->net)->toBe(140_000)
            ->and($data->vatAmount)->toBe(0)
            ->and($data->vatLines)->toBe([]);
    }

    $pdf = app(RenderQuotePdf::class);
    foreach (QuoteLayout::cases() as $layout) {
        $html = $pdf->html($quote, $layout);

        expect($html)
            ->toContain('Gesamtbetrag')
            ->toContain(euroText(140_000))
            ->not->toContain('USt.')
            ->not->toContain(euroText(150_000));
    }

    $mail = renderMailLines($quote);
    expect($mail)
        ->toContain('Gesamtbetrag: '.euroText(140_000))
        ->not->toContain('USt.')
        ->not->toContain('Netto:');
});

it('uses subtotal on accepted slider quotes in RenderQuotePdf even with a legacy frozen total', function () {
    staffMember();
    $case = discountedQuoteCase();
    $quote = Quote::factory()->slider()->create(['case_id' => $case->id]);

    app(UpdateQuote::class)($quote, [
        'pricing_mode' => 'choice',
        'hourly_rate' => 25_000,
        'min_hours' => 4,
        'max_hours' => 10,
        'hours' => 4,
        'discount_type' => 'percentage',
        'discount_value' => 1000,
        'items' => [
            ['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000, 'discount_type' => 'percentage', 'discount_value' => 2000],
        ],
    ]);
    app(MarkQuoteSent::class)($quote->fresh(), 'self');
    $accepted = app(AcceptQuote::class)($quote->fresh(['items', 'case']), $case->primaryContact(), '127.0.0.1', hours: 4, selectedItemIds: []);

    // 4h * 250 = 1000 + 400 (500 - 20%) = 1400; 10% quote discount = 140; net = 1260.
    DB::table('quotes')->where('id', $accepted->id)->update(['total' => 150_000]);
    $html = app(RenderQuotePdf::class)->html($accepted->fresh(['items', 'case', 'paymentStages']));

    expect($html)
        ->toContain('Zwischensumme')
        ->toContain(euroText(140_000))
        ->toContain('−'.euroText(14_000))
        ->toContain(euroText(126_000))
        ->not->toContain(euroText(150_000));
});

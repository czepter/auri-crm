<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Actions\UpdateQuote;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

// AURIC-317: nach der Annahme liest der Kunde dieselben Preise wie davor.
function discountedChoiceQuote(bool $timed, bool $hidden): Quote
{
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    $factory = $timed ? Quote::factory()->slider() : Quote::factory();
    $quote = $factory->create(['case_id' => $project->id]);

    app(UpdateQuote::class)($quote, [
        'pricing_mode' => 'choice',
        ...$timed ? ['hourly_rate' => 12_345, 'min_hours' => 4, 'max_hours' => 10, 'hours' => 5] : [],
        'discount_type' => 'percentage',
        'discount_value' => 700,
        'discount_hidden' => $hidden,
        'items' => [
            ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 33_333],
            ['title' => 'Anfahrt', 'quantity' => 1, 'unit_price' => 6_665],
            ['title' => 'Album', 'quantity' => 1, 'unit_price' => 9_995, 'selectable' => true],
            ['title' => 'Abzug', 'quantity' => 1, 'unit_price' => 7_777, 'selectable' => true, 'selected' => true],
        ],
    ]);
    app(MarkQuoteSent::class)($quote->fresh(), 'email');

    return $quote->fresh(['items', 'case']);
}

function sharedQuoteProps(Quote $quote): array
{
    useSurface(Surface::PORTAL);

    return test()->get("/angebot/{$quote->share_token}/teilen")->viewData('page')['props']['quote'];
}

function acceptWithAlbum(Quote $quote, bool $timed): Quote
{
    return app(AcceptQuote::class)($quote, $quote->case->primaryContact(), '127.0.0.1', hours: $timed ? 6 : null, selectedItemIds: [$quote->items->firstWhere('title', 'Album')->public_id]);
}

beforeEach(function () {
    Notification::fake();
    staffMember();
    app(UpdateStudioSetting::class)('vat_mode', 'standard');
    app(UpdateStudioSetting::class)('vat_rate', 1900);
});

it('keeps the prices read before the acceptance and sends no list price after it', function (bool $timed) {
    $quote = discountedChoiceQuote($timed, hidden: true);
    $before = sharedQuoteProps($quote);
    $accepted = acceptWithAlbum($quote, $timed);
    $after = sharedQuoteProps($accepted);

    // QuoteSlider's price() over the raw props, with the choice the client is about to accept.
    $list = array_column($before['items'], 'netTotal', 'title');
    $time = $timed ? 6 * $before['hourlyRate'] : 0;
    $subtotal = $time + $list['Reportage'] + $list['Anfahrt'] + $list['Album'];
    $price = fn (int $amount) => (int) round($amount * $accepted->net / $subtotal);
    $seen = array_column($after['items'], 'netTotal', 'title');

    // The charged lines of a quote without a rate may be a cent off: they have to add up to the net.
    foreach ($list as $title => $amount) {
        expect($seen[$title])->toEqualWithDelta($price($amount), $timed || $title === 'Abzug' ? 0 : 1);
    }

    expect($after['net'])->toBe($accepted->net)
        ->and($after['vatAmount'])->toBe($accepted->vat_amount)
        ->and($after['discountType'])->toBeNull()
        ->and($after['discountValue'])->toBeNull()
        ->and($after['discountAmount'])->toBe(0)
        ->and($after['total'])->toBe($accepted->net)
        ->and($after['timeAmount'])->toBe($timed ? $price($time) : null)
        ->and($after['hourlyRate'])->toBe($timed ? $price(12_345) : null)
        ->and(json_encode($after))->not->toMatch('/\b(33333|6665|9995|7777|12345|'.$subtotal.')\b/');
})->with(['ohne Stundensatz' => false, 'mit Stundensatz' => true]);

it('leaves a visible discount as it was', function (bool $timed) {
    $quote = discountedChoiceQuote($timed, hidden: false);
    $before = sharedQuoteProps($quote);
    $after = sharedQuoteProps(acceptWithAlbum($quote, $timed));

    expect(array_column($after['items'], 'netTotal'))->toBe([33_333, 6_665, 9_995, 7_777])
        ->and(array_column($before['items'], 'netTotal'))->toBe([33_333, 6_665, 9_995, 7_777])
        ->and($after['discountValue'])->toBe(700)
        ->and($after['hourlyRate'])->toBe($timed ? 12_345 : null)
        ->and($after['timeAmount'])->toBeNull();
})->with(['ohne Stundensatz' => false, 'mit Stundensatz' => true]);

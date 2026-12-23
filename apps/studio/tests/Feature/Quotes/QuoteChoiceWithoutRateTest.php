<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Actions\RenderQuotePdf;
use App\Quotes\Actions\UpdateQuote;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function choiceQuoteWithoutRate(): Quote
{
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    $quote = Quote::factory()->create(['case_id' => $project->id, 'recipient_contact_id' => $contact->id]);

    app(UpdateQuote::class)($quote, [
        'pricing_mode' => 'choice',
        'discount_type' => 'percentage',
        'discount_value' => 1000,
        'items' => [
            ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000],
            ['title' => 'Album', 'quantity' => 1, 'unit_price' => 40_000, 'selectable' => true, 'selected' => true],
            ['title' => 'Analog', 'quantity' => 1, 'unit_price' => 25_000, 'selectable' => true],
        ],
    ]);
    app(MarkQuoteSent::class)($quote->fresh(), 'email');

    return $quote->fresh(['items', 'case']);
}

beforeEach(function () {
    Notification::fake();
    staffMember();
    app(UpdateStudioSetting::class)('vat_mode', 'standard');
    app(UpdateStudioSetting::class)('vat_rate', 1900);
});

it('writes the chosen blocks and their amounts on acceptance', function () {
    $quote = choiceQuoteWithoutRate();
    $analog = $quote->items->firstWhere('title', 'Analog');

    $accepted = app(AcceptQuote::class)($quote, $quote->case->primaryContact(), '127.0.0.1', selectedItemIds: [$analog->public_id]);

    // 1.000 € + 250 € Analog, 10 % runter, 19 % drauf.
    expect($accepted->hours)->toBeNull()
        ->and($accepted->total)->toBe(125_000)
        ->and($accepted->discount_amount)->toBe(12_500)
        ->and($accepted->net)->toBe(112_500)
        ->and($accepted->vat_amount)->toBe(21_375)
        ->and($analog->fresh()->selected)->toBeTrue()
        ->and($quote->items->firstWhere('title', 'Album')->fresh()->selected)->toBeFalse();
});

it('refuses a line the studio never made switchable', function () {
    $quote = choiceQuoteWithoutRate();
    $fixed = $quote->items->firstWhere('title', 'Reportage');

    app(AcceptQuote::class)($quote, $quote->case->primaryContact(), '127.0.0.1', selectedItemIds: [$fixed->public_id]);
})->throws(ValidationException::class);

it('stores the choice made through the share link', function () {
    $quote = choiceQuoteWithoutRate();
    $analog = $quote->items->firstWhere('title', 'Analog');
    useSurface(Surface::PORTAL);
    Cache::store('redis')->flush();
    StudioSettings::query()->update(['portal_accept_quotes_enabled' => true]);

    $this->post("/angebot/{$quote->share_token}/teilen/annehmen", [
        'signature' => 'Anna Beispiel',
        'hours' => null,
        'items' => [$analog->public_id],
    ])->assertSessionHasNoErrors();

    expect($analog->fresh()->selected)->toBeTrue()
        ->and($quote->items->firstWhere('title', 'Album')->fresh()->selected)->toBeFalse()
        ->and($quote->fresh()->net)->toBe(112_500);
});

it('prints optional blocks and no hours', function () {
    $html = app(RenderQuotePdf::class)->html(choiceQuoteWithoutRate()->fresh(['items', 'case', 'paymentStages']));

    expect($html)->toContain('Optional: Analog')
        ->and($html)->not->toContain('Stunden')
        ->and($html)->not->toContain('je Stunde');
});

it('names the missing stage label and item title without field paths', function () {
    [$user, $project] = studioWithProject();
    $quote = Quote::factory()->for($project, 'case')->create();

    $this->actingAs($user, 'staff')->patch("/angebote/{$quote->public_id}", [
        'items' => [['title' => '', 'quantity' => 1]],
        'stages' => [['percent' => 30, 'label' => 'Anzahlung'], ['percent' => 70, 'label' => '']],
    ])->assertSessionHasErrors(['stages.1.label' => 'Gib der 2. Zahlung eine Bezeichnung, zum Beispiel ‚Restzahlung‘.']);

    expect(session('errors')->first('items.0.title'))
        ->toContain('Bezeichnung der 1. Position')
        ->not->toContain('items.');
});

it('gives every quote rule a German field name', function () {
    $fields = array_keys(UpdateQuote::rules());

    expect(array_diff($fields, array_keys(__('validation.attributes', locale: 'de'))))->toBe([]);
});

it('offers only the booked blocks when an invoice is written', function () {
    $quote = choiceQuoteWithoutRate();
    $analog = $quote->items->firstWhere('title', 'Analog');
    app(AcceptQuote::class)($quote, $quote->case->primaryContact(), '127.0.0.1', selectedItemIds: [$analog->public_id]);

    $lines = $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get('/rechnungen/neu')
        ->assertOk()
        ->viewData('page')['props']['quoteLines'][$quote->case->public_id];

    expect(collect($lines)->pluck('title')->all())->toBe(['Reportage', 'Analog']);
});

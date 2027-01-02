<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Models\User;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Data\QuoteData;
use App\Quotes\Enums\PricingMode;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Quotes\Support\QuoteFigures;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

beforeEach(function () {
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
    $this->staff = User::factory()->create(['role' => StaffRole::Admin]);
});

function figuresItem(array $attributes): array
{
    return ['title' => 'P', 'quantity' => 1, 'unit_price' => 100_000, 'tax_category' => 'standard', ...$attributes];
}

it('calculates an unsaved draft like the sent quote', function () {
    $items = [
        figuresItem(['discount_type' => 'percentage', 'discount_value' => 1000]),
        figuresItem(['quantity' => 2, 'unit_price' => 25_000, 'tax_category' => 'reduced']),
    ];

    $figures = $this->actingAs($this->staff)->postJson('/angebote/berechnen', ['items' => $items, 'discount_type' => 'percentage', 'discount_value' => 500])
        ->assertOk()->json('figures');

    expect($figures['subtotal'])->toBe(140_000)
        ->and($figures['discountAmount'])->toBe(7_000)
        ->and($figures['net'])->toBe(133_000)
        ->and($figures['vatLines'])->toBe([['rate' => 1900, 'net' => 85_500, 'vat' => 16_245], ['rate' => 700, 'net' => 47_500, 'vat' => 3_325]])
        ->and($figures['gross'])->toBe(152_570)
        ->and($figures['lines'])->toBe([90_000, 50_000]);

    $quote = Quote::factory()->create(['case_id' => ClientCase::factory()->create()->id, 'status' => QuoteStatus::Draft, 'discount_type' => 'percentage', 'discount_value' => 500]);
    $quote->items()->create(['title' => 'A', 'quantity' => 1, 'unit_price' => 100_000, 'discount_type' => 'percentage', 'discount_value' => 1000, 'sort_order' => 0]);
    $quote->items()->create(['title' => 'B', 'quantity' => 2, 'unit_price' => 25_000, 'vat_rate' => 700, 'sort_order' => 1]);
    $quote->recalculateTotal();
    $sent = app(MarkQuoteSent::class)($quote->fresh(), 'email')->fresh();

    expect(QuoteData::fromModel($sent)->figures->gross)->toBe($sent->gross())->toBe(152_570)
        ->and(QuoteData::fromModel($sent)->figures->vatLines)->toBe($figures['vatLines']);
});

it('taxes the hours at the studio rate beside a line of its own rate', function () {
    $figures = $this->actingAs($this->staff)->postJson('/angebote/berechnen', [
        'pricing_mode' => 'choice', 'hourly_rate' => 20_000, 'min_hours' => 4, 'max_hours' => 10, 'hours' => 6,
        'items' => [figuresItem(['unit_price' => 50_000, 'tax_category' => 'reduced'])],
    ])->assertOk()->json('figures');

    expect($figures['net'])->toBe(170_000)
        ->and($figures['vatLines'])->toBe([['rate' => 1900, 'net' => 120_000, 'vat' => 22_800], ['rate' => 700, 'net' => 50_000, 'vat' => 3_500]])
        ->and($figures['gross'])->toBe(196_300)
        ->and($figures['timeAmount'])->toBe(120_000)
        ->and($figures['span'])->toBe(['min' => 130_000, 'preselected' => 170_000, 'max' => 250_000]);
});

it('folds a hidden discount into the amounts the client reads', function () {
    $response = $this->actingAs($this->staff)->postJson('/angebote/berechnen', [
        'discount_type' => 'percentage', 'discount_value' => 500, 'discount_hidden' => true,
        'items' => [figuresItem(['discount_type' => 'percentage', 'discount_value' => 1000]), figuresItem(['quantity' => 2, 'unit_price' => 25_000])],
    ])->assertOk();

    expect($response->json('quote.discountAmount'))->toBe(0)
        ->and(array_sum(array_column($response->json('quote.items'), 'netTotal')))->toBe(133_000)
        ->and($response->json('quote.figures.gross'))->toBe(158_270);
});

it('adds nothing under § 19 and splits the stages on the server', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);

    $figures = $this->actingAs($this->staff)->postJson('/angebote/berechnen', [
        'items' => [figuresItem([])],
        'stages' => [['percent' => 30, 'label' => 'Anzahlung'], ['percent' => 70, 'label' => 'Rest']],
    ])->assertOk()->json('figures');

    expect($figures['vatLines'])->toBe([])
        ->and($figures['gross'])->toBe(100_000)
        ->and($figures['stages'])->toBe([['label' => 'Anzahlung', 'amount' => 30_000], ['label' => 'Rest', 'amount' => 70_000]]);
});

it('sums the gross a group of positions adds', function () {
    $figures = $this->actingAs($this->staff)->postJson('/angebote/berechnen', [
        'items' => [figuresItem(['group' => 'q1']), figuresItem(['unit_price' => 10_000, 'tax_category' => 'reduced', 'group' => 'q1']), figuresItem(['unit_price' => 1_000])],
    ])->assertOk()->json('figures');

    expect($figures['groups'])->toBe(['q1' => 129_700]);
});

it('calculates the client choice behind the share link and for the signed-in client', function () {
    useSurface(Surface::PORTAL);
    StudioSettings::query()->update(['portal_accept_quotes_enabled' => true]);
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft, 'pricing_mode' => PricingMode::Choice, 'recipient_contact_id' => $contact->id]);
    $quote->items()->create(['title' => 'Basis', 'quantity' => 1, 'unit_price' => 100_000, 'sort_order' => 0]);
    $album = $quote->items()->create(['title' => 'Album', 'quantity' => 1, 'unit_price' => 20_000, 'sort_order' => 1, 'selectable' => true]);
    $quote->recalculateTotal();
    $quote = app(MarkQuoteSent::class)($quote->fresh(), 'email')->fresh();
    StudioSettings::forgetCurrent();

    $query = '?items='.$album->public_id;
    $this->getJson("/angebot/{$quote->share_token}/teilen/berechnen{$query}")
        ->assertOk()->assertJsonPath('gross', 142_800);
    $this->actingAs($contact, 'portal')->getJson("/projekte/{$project->public_id}/angebot/berechnen")
        ->assertOk()->assertJsonPath('gross', 119_000);
});

it('keeps the rate printed on an imported document and splits its gross', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);

    $response = $this->actingAs($this->staff)->postJson('/angebote/berechnen', [
        'paper_rate' => 1600, 'paper_gross' => 11_600,
        'items' => [figuresItem(['unit_price' => 10_000])],
    ])->assertOk();

    expect($response->json('figures.gross'))->toBe(11_600)
        ->and($response->json('grossVat'))->toBe(1_600);
});

it('prices included lines, line discounts and the chosen optional line', function () {
    $ask = fn (array $body) => $this->actingAs($this->staff)->postJson('/angebote/berechnen', $body)->assertOk();

    $included = $ask(['items' => [figuresItem(['unit_price' => null])]]);
    expect($included->json('quote.items.0.isIncluded'))->toBeTrue()->and($included->json('figures.lines'))->toBe([0]);

    $discounted = $ask(['items' => [figuresItem(['quantity' => 2, 'unit_price' => 69_000, 'discount_type' => 'percentage', 'discount_value' => 1000])]]);
    expect($discounted->json('figures.lines'))->toBe([124_200])
        ->and($discounted->json('figures.vatAmount'))->toBe(23_598)
        ->and($discounted->json('quote.hourlyRate'))->toBeNull();

    $choice = fn (bool $selected) => $ask(['pricing_mode' => 'choice', 'hourly_rate' => 25_000, 'hours' => 5, 'items' => [figuresItem(['unit_price' => 124_200, 'selectable' => true, 'selected' => $selected])]])->json('figures.subtotal');
    expect($choice(false))->toBe(125_000)->and($choice(true))->toBe(249_200);

    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', 'Kleinunternehmer nach § 19 UStG', null);
    $small = $ask(['items' => [figuresItem([])]]);
    expect($small->json('quote.vatAmount'))->toBe(0)->and($small->json('quote.vatNote'))->toBe('Kleinunternehmer nach § 19 UStG');
});

it('shows the same totals for item discount, quote discount, hidden discount and mixed rates', function () {
    $rows = [figuresItem(['discount_type' => 'percentage', 'discount_value' => 1000]), figuresItem(['unit_price' => 50_000])];
    $ask = fn (array $body) => $this->actingAs($this->staff)->postJson('/angebote/berechnen', ['items' => $rows, ...$body])->assertOk()->json('figures');

    expect($ask([]))->toMatchArray(['net' => 140_000, 'vatAmount' => 26_600, 'gross' => 166_600])
        ->and($ask(['discount_type' => 'percentage', 'discount_value' => 500]))->toMatchArray(['discountAmount' => 7_000, 'net' => 133_000, 'vatAmount' => 25_270, 'gross' => 158_270]);

    $rows[1]['tax_category'] = 'reduced';
    expect($ask(['items' => $rows])['vatLines'])->toBe([['rate' => 1900, 'net' => 90_000, 'vat' => 17_100], ['rate' => 700, 'net' => 50_000, 'vat' => 3_500]]);
});

it('keeps the tax of an hourly quote accepted before hours were taxed', function () {
    $quote = Quote::factory()->slider()->make([
        'status' => QuoteStatus::Accepted, 'hourly_rate' => 20_000, 'hours' => 6, 'min_hours' => 4, 'max_hours' => 10,
        'vat_mode' => 'standard', 'vat_rate' => 1900, 'vat_covers_time' => false, 'discount_type' => null, 'discount_value' => null,
    ]);
    $item = new QuoteItem(['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000, 'vat_rate' => 700]);
    $item->discount_amount = 0;
    $quote->setRelation('items', collect([$item]))->setRelation('paymentStages', collect());
    $figures = fn () => QuoteFigures::of($quote, ['vat_mode' => 'standard', 'vat_rate' => 1900])->gross;

    expect($figures())->toBe(181_900);
    $quote->vat_covers_time = true;
    expect($figures())->toBe(196_300);
});

it('refuses the calculation for a role that writes neither quotes, packages nor contracts', function () {
    $this->actingAs(staffMember(StaffRole::Reader), 'staff')
        ->postJson('/angebote/berechnen', ['items' => []])->assertForbidden();
});

it('bounds the calculated positions and asks for a rate once', function () {
    $row = ['title' => 'A', 'quantity' => 1, 'unit_price' => 100, 'tax_category' => 'reduced'];
    $queries = function (int $items) use ($row): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($this->staff)->postJson('/angebote/berechnen', ['items' => array_fill(0, $items, $row)])->assertOk();

        return count(DB::getQueryLog());
    };

    $queries(1);
    expect($queries(40))->toBe($queries(1));

    $this->actingAs($this->staff)->postJson('/angebote/berechnen', ['items' => array_fill(0, 501, $row)])
        ->assertJsonValidationErrors('items');
});

it('throttles the portal calculation routes', function (string $route) {
    useSurface(Surface::PORTAL);

    expect(Route::getRoutes()->getByName($route)->gatherMiddleware())->toContain('throttle:120,1');
})->with(['portal.quote.share.calculate', 'portal.link.quote.calculate', 'portal.quote.calculate']);

it('never hands the client a hidden discount', function (bool $selectable) {
    $quote = Quote::factory()->create(['status' => QuoteStatus::Draft, 'discount_type' => 'percentage', 'discount_value' => 2000, 'discount_hidden' => true]);
    $quote->items()->create(['title' => 'Paket', 'quantity' => 1, 'unit_price' => 100_000]);
    $quote->items()->create(['title' => 'Album', 'quantity' => 1, 'unit_price' => 10_000, 'selectable' => $selectable, 'selected' => true]);
    $quote->recalculateTotal();
    app(MarkQuoteSent::class)($quote->fresh(), 'email');
    $quote = $quote->fresh(['items', 'paymentStages']);
    useSurface(Surface::PORTAL);

    $calculated = $this->getJson("/angebot/{$quote->share_token}/teilen/berechnen")->assertOk()->json();
    $page = QuoteData::forPortal($quote)->toArray();

    foreach ([$calculated, $page['figures']] as $figures) {
        expect($figures)->subtotal->toBe(88_000)->discountAmount->toBe(0)
            ->and($figures['lines'])->toBe([80_000, 8_000]);
    }

    expect($page)->discountAmount->toBe(0)->discountValue->toBeNull()
        ->and(array_column($page['items'], 'unitPrice'))->toBe([80_000, 8_000]);
})->with(['fixed' => false, 'with a choice' => true]);

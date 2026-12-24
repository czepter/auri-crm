<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadStage;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Enums\Capability;
use App\Integration\Models\ApiToken;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Actions\RenderQuotePdf;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

// AURIC-332: 590 € fest, 1.900 € vorausgewählt, 250 € wählbar; mit Stundensatz 4 h × 250 € dazu.
function preselectedChoiceQuote(ClientCase $case, bool $timed): Quote
{
    $quote = ($timed ? Quote::factory()->slider() : Quote::factory())->create(['case_id' => $case->id, 'pricing_mode' => 'choice', 'recipient_contact_id' => $case->primaryContact()->id]);

    $quote->items()->createMany([
        ['title' => 'Standesamt', 'quantity' => 1, 'unit_price' => 59_000, 'sort_order' => 0],
        ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 190_000, 'sort_order' => 1, 'selectable' => true, 'selected' => true],
        ['title' => 'Analog', 'quantity' => 1, 'unit_price' => 25_000, 'sort_order' => 2, 'selectable' => true],
    ]);
    $quote->paymentStages()->createMany([
        ['percent' => 30, 'label' => 'Anzahlung', 'sort_order' => 0],
        ['percent' => 70, 'label' => 'Restzahlung', 'sort_order' => 1],
    ]);
    $quote->recalculateTotal();
    app(MarkQuoteSent::class)($quote->fresh(), 'email');

    return $quote->fresh(['items', 'case', 'paymentStages']);
}

function preselectedGross(bool $timed, string $mode): int
{
    $net = 249_000 + ($timed ? 100_000 : 0);

    return $mode === 'standard' ? $net + (int) round($net * 0.19) : $net;
}

function pdfGesamtCents(Quote $quote): int
{
    preg_match('#<td>Gesamt</td><td align="right">([^<]+)</td>#', app(RenderQuotePdf::class)->html($quote->fresh(['items', 'case', 'paymentStages'])), $total);

    return (int) preg_replace('/\D/', '', $total[1]);
}

beforeEach(function () {
    Notification::fake();
    staffMember();
    app(UpdateStudioSetting::class)('vat_rate', 1900);

    $this->case = ClientCase::factory()->create(['portal_visible' => true]);
    $this->case->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    Lead::factory()->for($this->case, 'case')->atStage(LeadStage::QuoteSent)->create();
    Shoot::factory()->for($this->case, 'case')->create();
    $this->admin = User::factory()->withMfa()->create();
});

it('keeps the preselection when the studio accepts', function (string $via, bool $timed, string $mode) {
    app(UpdateStudioSetting::class)('vat_mode', $mode);
    $quote = preselectedChoiceQuote($this->case, $timed);
    $http = $this->actingAs($this->admin, 'staff');

    $shown = $http->get("/anfragen/{$this->case->public_id}")->viewData('page')['props']['header']['openQuotes'][0]['gross'];

    ($via === 'markAccepted'
        ? $http->post("/angebote/{$quote->public_id}/angenommen")
        : $http->post("/auftraege/{$this->case->public_id}/buchung", ['quote' => $quote->public_id])
    )->assertSessionHasNoErrors();

    $accepted = $quote->fresh(['items']);
    expect($accepted->status)->toBe(QuoteStatus::Accepted)
        ->and($accepted->gross())->toBe(preselectedGross($timed, $mode))
        ->and($shown)->toBe($accepted->gross())
        ->and(pdfGesamtCents($accepted))->toBe($accepted->gross())
        ->and(PaymentPlan::sole()->total)->toBe($accepted->gross())
        ->and($accepted->items->pluck('selected', 'title')->only(['Reportage', 'Analog'])->all())->toBe(['Reportage' => true, 'Analog' => false]);
})->with(['markAccepted', 'booking'])->with([
    'ohne Stundensatz' => false,
    'mit Stundensatz' => true,
])->with(['small_business', 'standard']);

it('restores the state before the studio acceptance', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'standard');
    $quote = preselectedChoiceQuote($this->case, true);
    $before = [...$quote->only(AcceptQuote::CONFIGURED), 'selected' => $quote->items->pluck('selected', 'title')->all()];
    $http = $this->actingAs($this->admin, 'staff');

    $http->post("/angebote/{$quote->public_id}/angenommen")->assertSessionHasNoErrors();
    $http->delete("/angebote/{$quote->public_id}/angenommen")->assertSessionHasNoErrors();

    $restored = $quote->fresh(['items']);
    expect($restored->status)->toBe(QuoteStatus::Sent)
        ->and([...$restored->only(AcceptQuote::CONFIGURED), 'selected' => $restored->items->pluck('selected', 'title')->all()])->toBe($before);
});

it('keeps what the client switched off on the share link', function (array $payload) {
    app(UpdateStudioSetting::class)('vat_mode', 'small_business');
    $quote = preselectedChoiceQuote($this->case, false);
    useSurface(Surface::PORTAL);
    Cache::store('redis')->flush();
    StudioSettings::query()->update(['portal_accept_quotes_enabled' => true]);

    $this->post("/angebot/{$quote->share_token}/teilen/annehmen", ['signature' => 'Anna Beispiel', ...$payload])->assertSessionHasNoErrors();

    $accepted = $quote->fresh(['items']);
    expect($accepted->gross())->toBe(59_000)
        ->and($accepted->items->where('selectable', true)->pluck('selected')->unique()->all())->toBe([false]);
})->with([
    'alles abgewählt' => [['items' => []]],
    'ohne Feld' => [[]],
]);

it('takes the preselection over the API unless items are given', function (?array $items, int $net) {
    app(UpdateStudioSetting::class)('vat_mode', 'small_business');
    $quote = preselectedChoiceQuote($this->case, false);
    useSurface(Surface::API);

    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageQuotes)->create()))
        ->withHeader('Idempotency-Key', 'accept-'.count($items ?? [-1]))
        ->postJson("/api/quotes/{$quote->public_id}/accept", $items === null ? [] : ['items' => $items])
        ->assertOk();

    expect($quote->fresh()->net)->toBe($net);
})->with([
    'ohne Angabe' => [null, 249_000],
    'leere Liste' => [[], 59_000],
]);

<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Actions\RenderQuotePdf;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

// AURIC-311: Gesamt im PDF ist, was der Kunde zahlt, und der Zahlplan teilt genau das.
function grossChoiceQuote(bool $timed): Quote
{
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    $factory = $timed ? Quote::factory()->slider() : Quote::factory();
    $quote = $factory->create(['case_id' => $project->id, 'pricing_mode' => 'choice']);

    $quote->items()->createMany([
        ['title' => 'Standesamt', 'quantity' => 1, 'unit_price' => 59_000, 'sort_order' => 0],
        ['title' => 'Album', 'quantity' => 1, 'unit_price' => 25_000, 'sort_order' => 1, 'selectable' => true],
    ]);
    $quote->paymentStages()->createMany([
        ['percent' => 30, 'label' => 'Anzahlung', 'sort_order' => 0],
        ['percent' => 70, 'label' => 'Restzahlung', 'sort_order' => 1],
    ]);
    $quote->recalculateTotal();
    app(MarkQuoteSent::class)($quote->fresh(), 'email');

    return $quote->fresh(['items', 'case', 'paymentStages']);
}

function cents(string $money): int
{
    return (int) preg_replace('/\D/', '', $money);
}

beforeEach(function () {
    Notification::fake();
    staffMember();
});

it('prints the gross total the payment plan adds up to', function (bool $timed, string $mode) {
    app(UpdateStudioSetting::class)('vat_mode', $mode);
    app(UpdateStudioSetting::class)('vat_rate', 1900);
    $quote = grossChoiceQuote($timed);
    $album = $quote->items->firstWhere('title', 'Album');

    $accepted = app(AcceptQuote::class)($quote, $quote->case->primaryContact(), '127.0.0.1', hours: $timed ? 6 : null, selectedItemIds: [$album->public_id]);
    $html = app(RenderQuotePdf::class)->html($accepted->fresh(['items', 'case', 'paymentStages']));

    preg_match('#<td>Gesamt</td><td align="right">([^<]+)</td>#', $html, $total);
    preg_match_all('#<td>(?:Anzahlung|Restzahlung)</td><td align="right">([^<]+)</td>#', $html, $stages);
    $net = ($timed ? 6 * $quote->hourly_rate : 0) + 84_000;

    expect(cents($total[1]))->toBe($accepted->gross())
        ->and(array_sum(array_map(cents(...), $stages[1])))->toBe($accepted->gross())
        ->and($accepted->gross())->toBe($mode === 'standard' ? $net + (int) round($net * 0.19) : $net)
        ->and(str_contains($html, '<td>USt. 19 %</td>'))->toBe($mode === 'standard');
})->with([
    'ohne Stundensatz' => false,
    'mit Stundensatz' => true,
])->with(['standard', 'small_business']);

it('prints the range before the acceptance as gross', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'standard');
    app(UpdateStudioSetting::class)('vat_rate', 1900);

    $html = app(RenderQuotePdf::class)->html(grossChoiceQuote(false));

    expect($html)->toContain('Spanne inkl. 19 % USt.')
        ->and($html)->toMatch('#702,10.{1,8}–.{1,8}999,60#u');
});

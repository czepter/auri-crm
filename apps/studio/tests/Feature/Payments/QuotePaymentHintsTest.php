<?php

use App\Crm\Models\ClientCase;
use App\Enums\StaffRole;
use App\Payments\Actions\AddQuoteInstallments;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\SettlePaymentPlan;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// AURIC-444: Hinweise bei den Zahlungen und wann ein Angebot erledigt ist.

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

/**
 * A 1.190,00 € mit zwei Raten, B 535,00 € in zwei Positionen ohne Raten.
 * Unklar: A's Raten tragen kein Angebot.
 *
 * @return array{ClientCase, Quote, Quote, PaymentPlan}
 */
function auric444hPlan(bool $unclear = false, bool $paid = false, array $b = []): array
{
    $project = bookedContactProject();
    $a = auric444cQuote($project, 100_000);
    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01', '2026-10-01']);

    if ($unclear) {
        $plan->installments()->update(['quote_id' => null]);
    }

    if ($paid) {
        foreach ($plan->installments()->orderBy('sort_order')->get() as $rate) {
            app(IssueInvoice::class)($rate);
            app(MarkInstallmentPaid::class)($rate->fresh(), SettledVia::Transfer, '2026-08-20', null);
        }
    }

    return [$project, $a, auric444cQuote($project, [30_000, 20_000], 700, ...$b), $plan->fresh()];
}

function auric444hData(PaymentPlan $plan): array
{
    return PaymentPlanData::fromModel($plan->fresh(), hints: true)->toArray();
}

/** @return list<?string> the quote each hint names, null for the unclear one */
function auric444hHints(PaymentPlan $plan): array
{
    return array_column(auric444hData($plan)['hints'], 'quoteId');
}

/** @param  list<int>|null  $take  indexes of the quote's positions, all without */
function auric444hBody(Quote $quote, ?array $take = null, bool $link = true, bool $time = false): array
{
    $items = $quote->items()->orderBy('sort_order')->get()->values()
        ->filter(fn ($item, int $index) => $take === null || in_array($index, $take, true))
        ->map(fn ($item) => [
            'title' => $item->title,
            'quantity' => 1,
            'unit_price' => $item->unit_price,
            'tax_category' => $item->taxCategory()->value,
            ...$link ? ['quote_item_id' => $item->public_id] : [],
        ])->values()->all();

    if ($time) {
        $items[] = ['title' => 'Stunden', 'quantity' => $quote->hours, 'unit_price' => $quote->hourly_rate, 'tax_category' => 'standard', 'time_quote_id' => $quote->public_id];
    }

    return [
        'case_id' => $quote->case->public_id,
        'contact_id' => $quote->case->primaryContact()->public_id,
        'due_on' => '2026-12-01',
        'items' => $items,
    ];
}

function auric444hPost(string $url, array $body = [])
{
    return test()->actingAs(staffMember(StaffRole::Admin), 'staff')->post($url, $body)->assertSessionHasNoErrors()->assertRedirect();
}

function auric444hInvoice(array $body): Invoice
{
    auric444hPost('/rechnungen', $body);

    return Invoice::query()->latest('id')->firstOrFail();
}

it('names the second quote that has no rates', function () {
    [, , $b, $plan] = auric444hPlan();
    $data = auric444hData($plan);

    expect($data['hints'])->toBe([['quoteId' => $b->public_id, 'number' => $b->number, 'amount' => 53_500, 'timeByHand' => false]])
        ->and($data['offers'])->toBe([['id' => $b->public_id, 'number' => $b->number, 'gross' => 53_500, 'invoiced' => false, 'billed' => 0, 'open' => 53_500]]);
});

it('says nothing for one accepted quote, with or without quote_id', function () {
    $project = bookedContactProject();
    auric444cQuote($project, 100_000);
    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01']);

    expect(auric444hHints($plan))->toBe([]);

    $plan->installments()->update(['quote_id' => null]);

    expect(auric444hHints($plan))->toBe([])->and(auric444hData($plan)['offers'])->toBe([]);
});

it('drops the hint after Nicht nötig and keeps the offer', function () {
    [$project, , $b, $plan] = auric444hPlan();

    auric444hPost("/auftraege/{$project->public_id}/angebote/{$b->public_id}/nicht-noetig");

    expect(auric444hHints($plan))->toBe([])
        ->and(array_column(auric444hData($plan)['offers'], 'id'))->toBe([$b->public_id]);
});

it('flags a quote whose positions are partly billed', function () {
    [, , $b, $plan] = auric444hPlan();

    auric444hInvoice(auric444hBody($b, [0]));

    expect(auric444hData($plan)['offers'][0]['invoiced'])->toBeTrue()
        ->and(auric444hHints($plan))->toBe([$b->public_id]);
});

it('asks without a number when the rates could mean several quotes', function () {
    [$project, $a, $b, $plan] = auric444hPlan(unclear: true);

    expect(auric444hData($plan)['hints'])->toBe([['quoteId' => null, 'number' => null, 'amount' => null, 'timeByHand' => false]])
        ->and(array_column(auric444hData($plan)['offers'], 'id'))->toBe([$a->public_id, $b->public_id]);

    auric444hPost("/auftraege/{$project->public_id}/angebote/{$b->public_id}/raten");
    $rates = auric444hData($plan)['installments'];

    expect(array_column($rates, 'unclear'))->toBe([true, true, false])
        ->and(array_column($rates, 'quoteNumber'))->toBe([null, null, $b->number])
        ->and(PaymentInstallment::query()->whereNull('quote_id')->count())->toBe(2)
        ->and(auric444hHints($plan))->toBe([]);

    auric444cQuote($project, 10_000);

    expect(auric444hHints($plan))->toBe([null]);
});

it('hides the unclear hint once every quote is waived, until another is accepted', function () {
    [$project, , , $plan] = auric444hPlan(unclear: true);

    auric444hPost("/auftraege/{$project->public_id}/zahlungen/nicht-noetig");

    expect(auric444hHints($plan))->toBe([]);

    auric444cQuote($project, 10_000);

    expect(auric444hHints($plan))->toBe([null]);
});

dataset('auric444 open plans', ['running, clear' => [false, false], 'running, unclear' => [true, false], 'paid, clear' => [false, true], 'paid, unclear' => [true, true]]);

it('adds rates beside an open or paid plan without touching what is there', function (bool $unclear, bool $paid) {
    [$project, , $b, $plan] = auric444hPlan($unclear, $paid);
    $snapshot = fn () => [
        PaymentInstallment::query()->where('quote_id', '!=', $b->id)->orWhereNull('quote_id')->orderBy('id')->get()->map->getAttributes()->all(),
        Invoice::query()->orderBy('id')->get()->map->getAttributes()->all(),
    ];
    $before = $snapshot();

    expect(auric444hHints($plan))->toBe([$unclear ? null : $b->public_id]);

    app(AddQuoteInstallments::class)($project, $b, null);

    expect($snapshot())->toBe($before)->and(auric444hHints($plan))->toBe([]);
})->with('auric444 open plans');

it('is done with a quote only once all of it is billed', function (bool $unclear, bool $paid) {
    [, , $b, $plan] = auric444hPlan($unclear, $paid);
    $expected = [$unclear ? null : $b->public_id];

    auric444hPost('/rechnungen/entwuerfe', auric444hBody($b));
    expect(auric444hHints($plan))->toBe($expected);

    auric444hInvoice(auric444hBody($b, [0]));
    expect(auric444hHints($plan))->toBe($expected);

    $rest = auric444hInvoice(auric444hBody($b, [1]));
    expect(auric444hHints($plan))->toBe([]);

    app(CancelInvoice::class)($rest, CancellationKind::Void, 'Leistung entfallen');
    expect(auric444hHints($plan))->toBe($expected);
})->with('auric444 open plans');

it('stays quiet after a storno once Nicht nötig was chosen', function () {
    [$project, , $b, $plan] = auric444hPlan();
    $invoice = auric444hInvoice(auric444hBody($b));
    auric444hPost("/auftraege/{$project->public_id}/angebote/{$b->public_id}/nicht-noetig");

    app(CancelInvoice::class)($invoice, CancellationKind::Void, 'Leistung entfallen');

    expect(auric444hHints($plan))->toBe([]);
});

it('does not count a line written by hand', function () {
    [, , $b, $plan] = auric444hPlan();

    auric444hInvoice(auric444hBody($b, link: false));

    expect(auric444hHints($plan))->toBe([$b->public_id]);
});

it('waits for the time of an hourly quote', function () {
    [, , $b, $plan] = auric444hPlan(b: ['attributes' => ['hourly_rate' => 10_000, 'min_hours' => 2, 'max_hours' => 2, 'hours' => 2, 'pricing_mode' => 'choice']]);

    auric444hInvoice(auric444hBody($b));
    expect(auric444hHints($plan))->toBe([$b->public_id]);

    auric444hInvoice(auric444hBody($b, [], time: true));
    expect(auric444hHints($plan))->toBe([]);
});

it('only offers Nicht nötig on a settled plan', function () {
    [$project, , $b, $plan] = auric444hPlan();
    $plan->update(['settled_at' => now()]);

    expect(auric444hHints($plan))->toBe([$b->public_id])
        ->and(auric444hData($plan)['offers'])->toBe([]);

    $invoice = auric444hInvoice(auric444hBody($b));
    expect(auric444hHints($plan))->toBe([]);

    app(CancelInvoice::class)($invoice, CancellationKind::Void, 'Leistung entfallen');
    auric444hPost("/auftraege/{$project->public_id}/angebote/{$b->public_id}/nicht-noetig");
    expect(auric444hHints($plan))->toBe([]);
});

it('names only the later quote once settling dropped the rates of the first', function (bool $invoiced) {
    $project = bookedContactProject();
    auric444cQuote($project, 100_000);
    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01', '2026-10-01']);

    if ($invoiced) {
        $plan->installments()->get()->each(fn (PaymentInstallment $rate) => app(IssueInvoice::class)($rate));
    }

    app(SettlePaymentPlan::class)($plan->fresh());
    $b = auric444cQuote($project, 50_000);

    expect(auric444hHints($plan))->toBe([$b->public_id]);
})->with(['rates deleted' => false, 'rates voided' => true]);

it('keeps asking for a quote that had no rates of its own when the plan was settled', function () {
    [$project, , $b, $plan] = auric444hPlan();

    app(SettlePaymentPlan::class)($plan);
    $c = auric444cQuote($project, 10_000);

    expect(auric444hHints($plan))->toBe([$b->public_id, $c->public_id]);
});

it('asks on a settled unclear plan until at most one quote is open', function () {
    [, , $b, $plan] = auric444hPlan(unclear: true);
    $plan->update(['settled_at' => now()]);

    expect(auric444hData($plan)['hints'])->toBe([['quoteId' => null, 'number' => null, 'amount' => null, 'timeByHand' => false]])
        ->and(auric444hData($plan)['offers'])->toBe([]);

    auric444hInvoice(auric444hBody($b));

    expect(auric444hHints($plan))->toBe([]);
});

it('mentions the time only where a quote has an hourly rate', function () {
    [, , , $plan] = auric444hPlan(unclear: true, b: ['attributes' => ['hourly_rate' => 10_000, 'min_hours' => 2, 'max_hours' => 2, 'hours' => 2, 'pricing_mode' => 'choice']]);
    $plan->update(['settled_at' => now()]);

    expect(auric444hData($plan)['hints'][0]['timeByHand'])->toBeTrue();
});

it('sends the hints to the project and the offer to the quote', function () {
    [$project, , $b] = auric444hPlan();
    $admin = $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $props = fn (string $url) => $admin->get($url)->assertOk()->viewData('page')['props'];

    expect(array_column($props("/auftraege/{$project->public_id}")['header']['paymentPlan']['hints'], 'quoteId'))->toBe([$b->public_id])
        ->and($props("/angebote/{$b->public_id}")['rateOffer']['id'])->toBe($b->public_id);
});

it('lets the quote page ask which quote gets rates while unclear', function () {
    [, $a, $b] = auric444hPlan(unclear: true);
    $b->update(['payments_waived_at' => now()]);
    $a->update(['payments_waived_at' => now()]);

    $props = $this->actingAs(staffMember(StaffRole::Admin), 'staff')->get("/angebote/{$b->public_id}")->assertOk()->viewData('page')['props'];

    expect(array_column($props['rateChoice']['offers'], 'id'))->toBe([$a->public_id, $b->public_id])
        ->and($props['rateChoice']['installments'])->not->toBeEmpty();
});

it('adds straight from the quote page while the rates are clear', function () {
    [, , $b] = auric444hPlan();

    $props = $this->actingAs(staffMember(StaffRole::Admin), 'staff')->get("/angebote/{$b->public_id}")->assertOk()->viewData('page')['props'];

    expect($props['rateChoice'])->toBeNull()->and($props['rateOffer']['id'])->toBe($b->public_id);
});

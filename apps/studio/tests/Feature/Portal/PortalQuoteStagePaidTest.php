<?php

use App\Crm\Models\ClientCase;
use App\Payments\Actions\AddQuoteInstallments;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\PaymentInstallment;
use App\Portal\Screens\ReadQuoteAcceptance;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// AURIC-444, Kriterium 16: der Zahlstand einer Angebotsseite kommt nur aus den Raten dieses Angebots.

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

/** A 1.190,00 € in zwei Raten, beide berechnet und bezahlt. */
function auric444pPaidPlan(): array
{
    $project = bookedContactProject();
    $project->forceFill(['portal_visible' => true])->save();
    $a = auric444cQuote($project, 100_000, attributes: ['sent_at' => now()]);
    app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01', '2026-10-01']);
    auric444pPay($a);

    return [$project, $a];
}

function auric444pPay(Quote $quote): void
{
    foreach (PaymentInstallment::query()->where('quote_id', $quote->id)->orderBy('sort_order')->get() as $rate) {
        app(IssueInvoice::class)($rate);
        app(MarkInstallmentPaid::class)($rate->fresh(), SettledVia::Transfer, '2026-08-20', null);
    }
}

/** B 535,00 €, „Bei der Zusage 100 %“, nach A angenommen. */
function auric444pSecond(ClientCase $project): Quote
{
    test()->travel(1)->minutes();

    return auric444cQuote($project, 50_000, 700, attributes: ['sent_at' => now()], stages: [100]);
}

function auric444pStagePaid(ClientCase $project, Quote $shown): array
{
    useSurface(Surface::PORTAL);

    $props = test()->actingAs($project->primaryContact(), 'portal')
        ->get("/projekte/{$project->public_id}/angebot")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['quote']['id'])->toBe($shown->public_id);

    return $props['stagePaid'];
}

it('does not show a second quote without rates as paid', function () {
    [$project] = auric444pPaidPlan();
    $b = auric444pSecond($project);

    expect(auric444pStagePaid($project, $b))->toBe([]);
});

it('shows a quote only the state of its own rates', function (bool $paid) {
    [$project] = auric444pPaidPlan();
    $b = auric444pSecond($project);
    app(AddQuoteInstallments::class)($project, $b, null);

    if ($paid) {
        auric444pPay($b);
    }

    expect(auric444pStagePaid($project, $b))->toBe([$paid]);
})->with(['open' => false, 'paid' => true]);

it('shows no state while the rates could mean several quotes', function () {
    [$project] = auric444pPaidPlan();
    PaymentInstallment::query()->update(['quote_id' => null]);
    $b = auric444pSecond($project);

    expect(auric444pStagePaid($project, $b))->toBe([]);
});

it('keeps the state for one accepted quote and rates without quote_id', function () {
    [$project, $a] = auric444pPaidPlan();
    PaymentInstallment::query()->update(['quote_id' => null]);

    expect(auric444pStagePaid($project, $a))->toBe([true, true]);
});

// AURIC-444, Kriterium 16: der Bestätigungsblock.

function auric444pBlock(ClientCase $project, Quote $quote): array
{
    return array_intersect_key(
        app(ReadQuoteAcceptance::class)($quote->fresh(), $project->primaryContact()),
        ['openInvoices' => true, 'installments' => true],
    );
}

/** A 1.190,00 € in zwei Raten, die erste berechnet und offen. */
function auric444pOpenPlan(): array
{
    $project = bookedContactProject();
    $a = auric444cQuote($project, 100_000);
    app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01', '2026-10-01']);
    app(IssueInvoice::class)(PaymentInstallment::query()->orderBy('sort_order')->first());

    return [$project, $a];
}

it('keeps another quote\'s open invoice off the confirmation block', function () {
    [$project] = auric444pOpenPlan();
    $b = auric444pSecond($project);

    expect(auric444pBlock($project, $b))->toBe(['installments' => false, 'openInvoices' => 0]);
});

it('counts the open invoice of the quote itself', function () {
    [$project, $a] = auric444pOpenPlan();
    $b = auric444pSecond($project);
    app(AddQuoteInstallments::class)($project, $b, null);

    expect(auric444pBlock($project, $a))->toBe(['installments' => true, 'openInvoices' => 1])
        ->and(auric444pBlock($project, $b))->toBe(['installments' => false, 'openInvoices' => 0]);
});

it('counts no invoice while the rates could mean several quotes', function () {
    [$project, $a] = auric444pOpenPlan();
    PaymentInstallment::query()->update(['quote_id' => null]);
    $b = auric444pSecond($project);

    expect(auric444pBlock($project, $a))->toBe(['installments' => false, 'openInvoices' => null])
        ->and(auric444pBlock($project, $b))->toBe(['installments' => false, 'openInvoices' => null]);
});

it('counts every rate while only one quote is accepted', function () {
    [$project, $a] = auric444pOpenPlan();
    PaymentInstallment::query()->update(['quote_id' => null]);

    expect(auric444pBlock($project, $a))->toBe(['installments' => true, 'openInvoices' => 1]);
});

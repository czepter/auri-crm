<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadStage;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Enums\StaffRole;
use App\Payments\Actions\AddQuoteInstallments;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Data\PortalPaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\QuoteLines;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuotePaymentStage;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

// AURIC-444: Raten für ein weiteres Angebot, „Nicht nötig“ und Widerruf.

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('payment_term_days', 14, null);
});

/** @return array{ClientCase, Quote, Quote, PaymentPlan} A 1.190,00 € mit Raten, B 535,00 € ohne */
function auric444aPlan(array $b = []): array
{
    $project = bookedContactProject();
    $a = auric444cQuote($project, 100_000);
    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01', '2026-10-01']);

    return [$project, $a, auric444cQuote($project, 50_000, 700, ...$b), $plan];
}

function auric444aPost(string $url)
{
    return test()->actingAs(staffMember(StaffRole::Admin), 'staff')->from('/')->post($url);
}

function auric444aRates(Quote $quote): array
{
    return PaymentInstallment::query()->where('quote_id', $quote->id)->orderBy('sort_order')->get()
        ->map(fn (PaymentInstallment $rate) => [(int) $rate->amount, $rate->due_on->toDateString()])->all();
}

it('adds the rates of the second quote and raises the plan total', function () {
    [$project, , $b, $plan] = auric444aPlan();

    auric444aPost("/auftraege/{$project->public_id}/angebote/{$b->public_id}/raten")->assertSessionHasNoErrors()->assertRedirect('/');

    expect(auric444aRates($b))->toBe([[53_500, '2026-09-03']])
        ->and($plan->fresh()->total)->toBe(172_500)
        ->and((int) $plan->installments()->sum('amount'))->toBe(172_500);
});

it('splits the second quote by its own stages', function () {
    [$project, , $b] = auric444aPlan(['stages' => [30, 70]]);

    auric444aPost("/auftraege/{$project->public_id}/angebote/{$b->public_id}/raten")->assertSessionHasNoErrors();

    expect(array_column(auric444aRates($b), 0))->toBe([16_100, 37_400]);
});

it('keeps the labels of the rates already there', function () {
    [$project, , $b, $plan] = auric444aPlan();

    app(AddQuoteInstallments::class)($project, $b, null);

    expect(array_column(PaymentPlanData::fromModel($plan->fresh())->toArray()['installments'], 'label'))
        ->toBe(['Anzahlung', 'Restbetrag', 'Anzahlung']);
});

it('adds the rates only once', function () {
    [$project, , $b, $plan] = auric444aPlan();
    $url = "/auftraege/{$project->public_id}/angebote/{$b->public_id}/raten";

    auric444aPost($url)->assertSessionHasNoErrors();
    auric444aPost($url)->assertSessionHasErrors(['quote' => 'Für dieses Angebot gibt es schon Raten.']);

    expect($plan->installments()->count())->toBe(3)->and($plan->fresh()->total)->toBe(172_500);
});

it('counts rates without a quote as those of the only accepted one', function () {
    $project = bookedContactProject();
    $a = auric444cQuote($project, 100_000);
    app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01'])->installments()->update(['quote_id' => null]);

    expect(fn () => app(AddQuoteInstallments::class)($project, $a, null))
        ->toThrow(ValidationException::class, 'Für dieses Angebot gibt es schon Raten.');
});

it('adds nothing to a settled plan', function () {
    [$project, , $b, $plan] = auric444aPlan();
    $plan->update(['settled_at' => now()]);

    auric444aPost("/auftraege/{$project->public_id}/angebote/{$b->public_id}/raten")
        ->assertSessionHasErrors(['quote' => 'Der Zahlungsplan ist abgeschlossen.']);

    expect($plan->installments()->count())->toBe(2);
});

it('waives one quote and still lets its rates be added', function () {
    [$project, $a, $b] = auric444aPlan();

    auric444aPost("/auftraege/{$project->public_id}/angebote/{$b->public_id}/nicht-noetig")->assertSessionHasNoErrors()->assertRedirect('/');

    expect($b->fresh()->payments_waived_at)->not->toBeNull()
        ->and($a->fresh()->payments_waived_at)->toBeNull();

    auric444aPost("/auftraege/{$project->public_id}/angebote/{$b->public_id}/raten")->assertSessionHasNoErrors();

    expect(auric444aRates($b))->toHaveCount(1);
});

it('waives every accepted quote of the project', function () {
    [$project, $a, $b] = auric444aPlan();

    auric444aPost("/auftraege/{$project->public_id}/zahlungen/nicht-noetig")->assertSessionHasNoErrors()->assertRedirect('/');

    expect([$a->fresh()->payments_waived_at, $b->fresh()->payments_waived_at])->each->not->toBeNull();
});

it('adds no rates for a quote of another project', function () {
    [, , $b] = auric444aPlan();
    $other = ClientCase::factory()->booked()->create();

    auric444aPost("/auftraege/{$other->public_id}/angebote/{$b->public_id}/raten")->assertNotFound();
});

/** B bekommt die Zusage übers Studio, dann seine Raten. */
function auric444aStudioAccepted(): array
{
    $project = bookedContactProject();
    $a = auric444cQuote($project, 100_000);
    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01', '2026-10-01']);
    $b = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Sent, 'number' => 'AN-9', 'net' => 50_000, 'total' => 50_000]);
    test()->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/angebote/{$b->public_id}/angenommen")->assertSessionHasNoErrors();

    app(AddQuoteInstallments::class)($project, $b->fresh(), null);

    return [$project, $a, $b->fresh(), $plan];
}

function auric444aRevoke(Quote $quote)
{
    return test()->actingAs(staffMember(StaffRole::Admin), 'staff')->from('/')->delete("/angebote/{$quote->public_id}/angenommen");
}

it('removes only the revoked quote\'s rates', function () {
    [, $a, $b, $plan] = auric444aStudioAccepted();
    app(IssueInvoice::class)($plan->installments()->orderBy('sort_order')->first());
    $before = PaymentInstallment::query()->where('quote_id', $a->id)->orderBy('id')->get()->toArray();
    $b->update(['payments_waived_at' => now()]);

    auric444aRevoke($b)->assertSessionHasNoErrors();

    expect($b->fresh()->status)->toBe(QuoteStatus::Sent)
        ->and($b->fresh()->payments_waived_at)->toBeNull()
        ->and(auric444aRates($b))->toBe([])
        ->and($plan->fresh()->total)->toBe(119_000)
        ->and(PaymentInstallment::query()->where('quote_id', $a->id)->orderBy('id')->get()->toArray())->toBe($before);
});

it('keeps the acceptance once one of its own rates is billed', function () {
    [, , $b, $plan] = auric444aStudioAccepted();
    app(IssueInvoice::class)($plan->installments()->where('quote_id', $b->id)->first());

    auric444aRevoke($b)->assertSessionHasErrors(['quote' => __('quotes.revoke.invoiced')]);

    expect($b->fresh()->status)->toBe(QuoteStatus::Accepted)->and($plan->installments()->count())->toBe(3);
});

it('forgets a waiver when the only quote is revoked', function () {
    $project = bookedContactProject();
    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Sent, 'number' => 'AN-9', 'net' => 50_000, 'total' => 50_000]);
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/angebote/{$quote->public_id}/angenommen");
    $quote->fresh()->update(['payments_waived_at' => now()]);

    auric444aRevoke($quote)->assertSessionHasNoErrors()->assertRedirect('/');

    expect($quote->fresh()->payments_waived_at)->toBeNull();
});

/** Plan aus der Buchung von A, seine Raten ohne quote_id, B ebenfalls angenommen. */
function auric444aUnclear(): array
{
    $project = ClientCase::factory()->create();
    $project->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    Lead::factory()->for($project, 'case')->atStage(LeadStage::QuoteSent)->create();
    $a = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Sent, 'number' => 'AN-8', 'net' => 100_000, 'total' => 100_000]);
    QuotePaymentStage::factory()->for($a)->create(['percent' => 100, 'minimum' => 0, 'sort_order' => 0]);
    test()->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/auftraege/{$project->public_id}/buchung", ['quote' => $a->public_id])->assertSessionHasNoErrors();
    $b = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Sent, 'number' => 'AN-9', 'net' => 50_000, 'total' => 50_000]);
    test()->post("/angebote/{$b->public_id}/angenommen")->assertSessionHasNoErrors();
    DB::table('payment_installments')->update(['quote_id' => null]);

    return [$project, $a->fresh(), $b->fresh(), $project->paymentPlan()->firstOrFail()];
}

function auric444aSnapshot(): array
{
    return [PaymentInstallment::query()->orderBy('id')->get()->toArray(), PaymentPlan::query()->get()->toArray()];
}

function auric444aRefused(Quote $quote, string $reason): void
{
    $before = auric444aSnapshot();

    auric444aRevoke($quote)->assertSessionHasErrors(['quote' => __("quotes.revoke.{$reason}")]);

    expect($quote->fresh()->status)->toBe(QuoteStatus::Accepted)->and(auric444aSnapshot())->toBe($before);
}

it('keeps the acceptance once a rate without a quote is billed', function () {
    $project = ClientCase::factory()->create();
    $project->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    Lead::factory()->for($project, 'case')->atStage(LeadStage::QuoteSent)->create();
    $a = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Sent, 'number' => 'AN-8', 'net' => 100_000, 'total' => 100_000]);
    QuotePaymentStage::factory()->for($a)->create(['percent' => 100, 'minimum' => 0, 'sort_order' => 0]);
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/auftraege/{$project->public_id}/buchung", ['quote' => $a->public_id])->assertSessionHasNoErrors();
    DB::table('payment_installments')->update(['quote_id' => null]);
    app(IssueInvoice::class)($project->paymentPlan()->firstOrFail()->installments()->first());
    $b = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Sent, 'number' => 'AN-9', 'net' => 50_000, 'total' => 50_000]);
    $this->post("/angebote/{$b->public_id}/angenommen")->assertSessionHasNoErrors();

    auric444aRefused($a->fresh(), 'invoiced');
});

it('removes the untouched booking plan of rates without a quote', function () {
    [, $a, $b] = auric444aUnclear();

    auric444aRevoke($a)->assertSessionHasNoErrors();

    expect(PaymentPlan::query()->count())->toBe(0)
        ->and(PaymentInstallment::query()->count())->toBe(0)
        ->and($b->fresh()->status)->toBe(QuoteStatus::Accepted);
});

it('leaves rates without a quote that the revoked quote did not create', function () {
    [, $a, $b] = auric444aUnclear();
    auric444aRefused($b, 'planForeign');
});

it('removes only the rates without a quote beside another quote\'s own', function () {
    [$project, $a, $b, $plan] = auric444aUnclear();
    app(AddQuoteInstallments::class)($project, $b, null);
    $total = (int) $b->gross();

    auric444aRevoke($a)->assertSessionHasNoErrors();

    expect($plan->installments()->pluck('quote_id')->unique()->all())->toBe([$b->id])
        ->and($plan->fresh()->total)->toBe($total);
});

it('plans only the open amount across multiple free invoices, mixed VAT rates and §19, matching Portal and PDF', function (string $vatMode) {
    app(UpdateStudioSetting::class)('zero_rate_note', 'Steuerfrei nach Vorgabe.', null);
    app(UpdateStudioSetting::class)('vat_mode', $vatMode, null);
    $project = bookedContactProject();
    $a = auric444cQuote($project, 100_000, $vatMode === 'small_business' ? 0 : 1900);
    $plan = app(CreatePaymentPlan::class)($project, $a->gross(), ['2026-09-01']);

    // Quote B with 3 items: 100 EUR (19%), 200 EUR (7%), 300 EUR (19%)
    $b = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft, 'number' => 'AN-770']);
    $item1 = $b->items()->create(['title' => 'Pos 1', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => $vatMode === 'small_business' ? 0 : 1900, 'sort_order' => 0]);
    $item2 = $b->items()->create(['title' => 'Pos 2', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => $vatMode === 'small_business' ? 0 : 700, 'sort_order' => 1]);
    $item3 = $b->items()->create(['title' => 'Pos 3', 'quantity' => 1, 'unit_price' => 30_000, 'vat_rate' => $vatMode === 'small_business' ? 0 : 1900, 'sort_order' => 2]);
    $b->recalculateTotal();
    $b->refresh()->snapshotVat();
    $b->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $gross1 = $vatMode === 'small_business' ? 10_000 : 11_900;
    $gross2 = $vatMode === 'small_business' ? 20_000 : 21_400;
    $gross3 = $vatMode === 'small_business' ? 30_000 : 35_700;

    // Two separate free invoices bill Pos 1 and Pos 2.
    foreach ([$item1, $item2] as $item) {
        $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post('/rechnungen', [
            'case_id' => $project->public_id,
            'contact_id' => $project->primaryContact()->public_id,
            'due_on' => '2026-12-01',
            'items' => [[
                'title' => $item->title,
                'quantity' => 1,
                'unit_price' => $item->unit_price,
                'tax_category' => $item->taxCategory()->value,
                'quote_item_id' => $item->public_id,
            ]],
        ])->assertSessionHasNoErrors();
    }

    $data = PaymentPlanData::fromModel($plan->fresh(), hints: true)->toArray();
    expect($data['offers'])->toHaveCount(1)
        ->and($data['offers'][0]['billed'])->toBe($gross1 + $gross2)
        ->and($data['offers'][0]['open'])->toBe($gross3)
        ->and($data['hints'][0]['amount'])->toBe($gross3);

    auric444aPost("/auftraege/{$project->public_id}/angebote/{$b->public_id}/raten")->assertSessionHasNoErrors();

    expect(auric444aRates($b))->toBe([[$gross3, '2026-09-03']])
        ->and($plan->fresh()->total)->toBe($a->gross() + $gross3);

    // Portal total equals Quote A + Quote B (no double counting of free invoices).
    $portal = PortalPaymentPlanData::forCase($project->fresh());
    expect($portal->total)->toBe($a->gross() + $gross1 + $gross2 + $gross3);

    // Quote A (without free invoices) can still be issued as Schlussrechnung and matches Portal & PDF.
    $rateA = PaymentInstallment::query()->where('payment_plan_id', $plan->id)->where('quote_id', $a->id)->sole();
    $invoiceA = app(IssueInvoice::class)($rateA)->fresh();
    $pdfA = app(RenderInvoicePdf::class)->forInvoice($invoiceA->fresh(['items.installment', 'installments', 'contact', 'case']));
    expect($invoiceA->amount())->toBe($a->gross())
        ->and($pdfA)->toContain($vatMode === 'small_business' ? '1.000,00' : '1.190,00');

    // Quote B's remaining-open rate renders only unbilled Pos 3 with its own VAT rate and matches Portal & PDF.
    $rateB = PaymentInstallment::query()->where('quote_id', $b->id)->sole();
    $invoiceB = app(IssueInvoice::class)($rateB)->fresh(['items.installment', 'installments', 'contact', 'case']);
    $pdfB = app(RenderInvoicePdf::class)->forInvoice($invoiceB);
    $figuresB = InvoiceFigures::forInvoice($invoiceB);

    expect($invoiceB->was_final)->toBeTrue()
        ->and($invoiceB->amount())->toBe($gross3)
        ->and($figuresB->net)->toBe(30_000)
        ->and($figuresB->vat)->toBe($vatMode === 'small_business' ? 0 : 5_700)
        ->and($figuresB->rates)->toBe([['rate' => $vatMode === 'small_business' ? 0 : 1900, 'net' => 30_000, 'vat' => $vatMode === 'small_business' ? 0 : 5_700]])
        ->and($pdfB)->toContain('Pos 3')
        ->and($pdfB)->not->toContain('Pos 1')
        ->and($pdfB)->not->toContain('Pos 2')
        ->and(PortalPaymentPlanData::forCase($project->fresh())->total)->toBe($a->gross() + $gross1 + $gross2 + $gross3);
})->with(['standard', 'small_business']);

it('excludes cancelled free invoices and credit notes from billed amount and creates no rate when nothing is open', function () {
    $project = bookedContactProject();
    $a = auric444cQuote($project, 100_000);
    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01']);
    $b = auric444cQuote($project, [30_000, 20_000], 700);
    [$item1, $item2] = $b->items()->orderBy('sort_order')->get()->all();

    $issueFree = function ($item) use ($project) {
        $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post('/rechnungen', [
            'case_id' => $project->public_id,
            'contact_id' => $project->primaryContact()->public_id,
            'due_on' => '2026-12-01',
            'items' => [[
                'title' => $item->title,
                'quantity' => 1,
                'unit_price' => $item->unit_price,
                'tax_category' => 'reduced',
                'quote_item_id' => $item->public_id,
            ]],
        ])->assertSessionHasNoErrors();

        return Invoice::query()->latest('id')->firstOrFail();
    };

    $inv1 = $issueFree($item1); // 321,00 €
    $inv2 = $issueFree($item2); // 214,00 €

    // Nothing open -> no offer, and direct POST creates no rate.
    expect(PaymentPlanData::fromModel($plan->fresh(), hints: true)->offers)->toBe([]);
    auric444aPost("/auftraege/{$project->public_id}/angebote/{$b->public_id}/raten")
        ->assertSessionHasErrors(['quote' => __('payments.quoteNothingOpen')]);
    expect(auric444aRates($b))->toBe([]);

    // Cancel inv2 (Storno) and partially credit inv1 by 100 € -> billed = 221,00 €, open = 314,00 €.
    app(CancelInvoice::class)($inv2, CancellationKind::Void, 'Entfällt');
    app(MarkInstallmentPaid::class)($inv1->installments()->sole(), SettledVia::Transfer, '2026-08-20', null);
    app(IssueCreditNote::class)($inv1->fresh(), 10_000, 'Nachlass');

    $offer = PaymentPlanData::fromModel($plan->fresh(), hints: true)->offers[0];
    expect($offer->billed)->toBe(22_100)
        ->and($offer->open)->toBe(31_400);

    auric444aPost("/auftraege/{$project->public_id}/angebote/{$b->public_id}/raten")->assertSessionHasNoErrors();
    expect(auric444aRates($b))->toBe([[31_400, '2026-09-03']]);
});

it('allocates a flat amount invoice discount proportionally across quote and non-quote positions in billedGross', function () {
    $project = bookedContactProject();
    $a = auric444cQuote($project, 100_000);
    app(CreatePaymentPlan::class)($project, $a->gross(), ['2026-09-01']);

    // Quote B has 2 items: Pos 1 (200 € net = 238 € gross), Pos 2 (300 € net = 357 € gross) -> 595 € gross.
    $b = auric444cQuote($project, [20_000, 30_000], 1900);
    [$item1] = $b->items()->orderBy('sort_order')->get()->all();

    // Free invoice mixes Quote B's Pos 1 (200 € net) with an extra item (800 € net) = 1.000 € net,
    // and applies a flat 100 € net discount -> Quote B's share of discount is 20 € (net 180 €, gross 214,20 €).
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post('/rechnungen', [
        'case_id' => $project->public_id,
        'contact_id' => $project->primaryContact()->public_id,
        'due_on' => '2026-12-01',
        'discount_type' => 'amount',
        'discount_value' => 10_000,
        'items' => [
            ['title' => $item1->title, 'quantity' => 1, 'unit_price' => 20_000, 'tax_category' => 'standard', 'quote_item_id' => $item1->public_id],
            ['title' => 'Zusatzleistung', 'quantity' => 1, 'unit_price' => 80_000, 'tax_category' => 'standard'],
        ],
    ])->assertSessionHasNoErrors();

    expect(QuoteLines::billedGross($b->fresh()))->toBe(21_420)
        ->and(QuoteLines::openGross($b->fresh()))->toBe(59_500 - 21_420);
});

it('detects § 19 VAT mode from free items on a mixed plan-and-free invoice even after studio switches to standard VAT', function () {
    $project = bookedContactProject();
    $a = auric444cQuote($project, 100_000, 1900);
    $plan = app(CreatePaymentPlan::class)($project, $a->gross(), ['2026-09-01', '2026-10-01']);
    $planRate = $plan->installments()->orderBy('sort_order')->firstOrFail();

    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);

    $b = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft, 'number' => 'AN-770-SB']);
    $item1 = $b->items()->create(['title' => 'Pos 1', 'quantity' => 1, 'unit_price' => 20_000, 'tax_category' => 'standard', 'sort_order' => 0]);
    $b->items()->create(['title' => 'Pos 2', 'quantity' => 1, 'unit_price' => 30_000, 'tax_category' => 'standard', 'sort_order' => 1]);
    $b->recalculateTotal();
    $b->refresh()->snapshotVat();
    $b->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    // Mixed invoice under § 19: Quote A plan rate + Quote B free item (200 € net, no VAT) + extra free item (100 €).
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post('/rechnungen', [
        'case_id' => $project->public_id,
        'contact_id' => $project->primaryContact()->public_id,
        'due_on' => '2026-12-01',
        'items' => [
            ['title' => 'Anzahlung', 'installment_id' => $planRate->public_id],
            ['title' => $item1->title, 'quantity' => 1, 'unit_price' => 20_000, 'tax_category' => 'standard', 'quote_item_id' => $item1->public_id],
            ['title' => 'Extra', 'quantity' => 1, 'unit_price' => 10_000, 'tax_category' => 'standard'],
        ],
    ])->assertSessionHasNoErrors();

    // Switch studio to standard VAT later: Quote B's § 19 billed share must stay 200,00 € (not 238,00 €).
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);

    expect(QuoteLines::billedGross($b->fresh()))->toBe(20_000)
        ->and(QuoteLines::openGross($b->fresh()))->toBe(30_000);
});

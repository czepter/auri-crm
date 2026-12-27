<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadStage;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Enums\StaffRole;
use App\Payments\Actions\AddQuoteInstallments;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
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
    [, $a, , $plan] = auric444aUnclear();
    app(IssueInvoice::class)($plan->installments()->first());

    auric444aRefused($a, 'invoiced');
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

<?php

use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\UpdatePaymentPlan;
use App\Payments\Enums\CancellationKind;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

// AURIC-409: jede Rate merkt sich ihr Angebot.

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);

    $project = bookedContactProject();
    $this->quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Accepted, 'accepted_at' => now(), ...Quote::computeVat(0)]);
    $this->plan = app(CreatePaymentPlan::class)($project, 100_000, ['2026-09-01', '2026-10-01']);
});

/** Bestehende Raten unverändert, eine dritte dazu. */
function auric409qExtend(PaymentPlan $plan): ?int
{
    $rows = $plan->installments()->get()
        ->map(fn ($row) => ['public_id' => $row->public_id, 'amount' => (int) $row->amount, 'due_on' => $row->due_on->toDateString()])
        ->all();

    app(UpdatePaymentPlan::class)($plan, $plan->total + 1_000, [...$rows, ['amount' => 1_000, 'due_on' => '2026-11-01']]);

    return $plan->installments()->get()->last()->quote_id;
}

it('gives every rate of a new plan the quote it came from', function () {
    expect($this->plan->installments()->pluck('quote_id')->all())->toBe([$this->quote->id, $this->quote->id]);
});

it('keeps the quote on the rate that replaces a corrected one', function () {
    $invoice = app(IssueInvoice::class)($this->plan->installments()->first());

    app(CancelInvoice::class)($invoice, CancellationKind::Correction, 'Tippfehler');

    $replacement = $this->plan->installments()->where('awaits_invoice', true)->sole();

    expect($replacement->quote_id)->toBe($this->quote->id);
});

it('hands an added rate the quote all rates share', function () {
    expect(auric409qExtend($this->plan))->toBe($this->quote->id);
});

it('leaves an added rate without a quote when the rates have none', function () {
    $this->plan->installments()->update(['quote_id' => null]);

    expect(auric409qExtend($this->plan))->toBeNull();
});

// AURIC-444: Auri would not know which quote a new rate of a mixed plan bills.
it('adds no rate when the rates differ', function () {
    $other = Quote::factory()->create(['case_id' => $this->quote->case_id]);
    $this->plan->installments()->first()->update(['quote_id' => $other->id]);
    $before = $this->plan->installments()->count();

    expect(fn () => auric409qExtend($this->plan))->toThrow(ValidationException::class)
        ->and($this->plan->installments()->count())->toBe($before);
});

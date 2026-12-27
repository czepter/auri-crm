<?php

use App\Numbering\Models\NumberCounter;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\UpdatePaymentPlan;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\Invoice;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

// Die Rate wurde geladen, bevor ein anderer Aufruf sie geändert hat.

beforeEach(function () {
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);

    $this->project = bookedContactProject();
    Quote::factory()->create(['case_id' => $this->project->id, 'status' => QuoteStatus::Accepted, 'accepted_at' => now(), ...Quote::computeVat(0)]);
    $this->plan = app(CreatePaymentPlan::class)($this->project, 100_000, ['2027-09-01', '2027-10-01']);
    $this->rate = $this->plan->installments()->first();
});

function staleIssue($test, string $entry, $stale): Invoice
{
    return $entry === 'invoke'
        ? app(IssueInvoice::class)($stale)
        : app(IssueInvoice::class)->positions($test->project->primaryContact(), $test->project, [['title' => PaymentPlanData::invoiceLineFor($stale), 'installment' => $stale]], null);
}

it('bills a rate once when a second call holds it from before', function (string $entry) {
    $stale = $this->rate->fresh();
    app(IssueInvoice::class)($this->rate->fresh());
    $counter = NumberCounter::query()->max('counter');

    expect(fn () => staleIssue($this, $entry, $stale))->toThrow(ValidationException::class, __('payments.alreadyInvoiced'))
        ->and(Invoice::count())->toBe(1)
        ->and(NumberCounter::query()->max('counter'))->toBe($counter);
})->with(['invoke', 'positions']);

it('refuses a rate cancelled since it was loaded', function (string $entry) {
    $stale = $this->rate->fresh();
    app(CancelInvoice::class)(app(IssueInvoice::class)($this->rate->fresh()), CancellationKind::Void, 'Test');
    $counter = NumberCounter::query()->max('counter');

    expect(fn () => staleIssue($this, $entry, $stale))->toThrow(ValidationException::class, __('payments.cancelledNotIssuable'))
        ->and(Invoice::count())->toBe(1)
        ->and(NumberCounter::query()->max('counter'))->toBe($counter);
})->with(['invoke', 'positions']);

it('refuses a rate removed since it was loaded', function (string $entry) {
    $stale = $this->rate->fresh();
    $kept = $this->plan->installments()->get()->last();
    app(UpdatePaymentPlan::class)($this->plan, 100_000, [['public_id' => $kept->public_id, 'amount' => 100_000, 'due_on' => '2027-10-01']]);
    $counter = NumberCounter::query()->max('counter');

    expect(fn () => staleIssue($this, $entry, $stale))->toThrow(ValidationException::class, __('payments.cancelledNotIssuable'))
        ->and(Invoice::count())->toBe(0)
        ->and(NumberCounter::query()->max('counter'))->toBe($counter);
})->with(['invoke', 'positions']);

it('keeps a rate paid that was paid since it was loaded', function (string $entry) {
    $stale = $this->rate->fresh();
    app(MarkInstallmentPaid::class)($this->rate->fresh(), SettledVia::Transfer, '2027-01-02', null);

    staleIssue($this, $entry, $stale);

    expect($this->rate->fresh()->status)->toBe(PaymentInstallmentStatus::Paid);
})->with(['invoke', 'positions']);

it('bills the amount the rate has now', function (string $entry) {
    $stale = $this->rate->fresh();
    [$first, $last] = $this->plan->installments()->get()->all();
    app(UpdatePaymentPlan::class)($this->plan, 100_000, [
        ['public_id' => $first->public_id, 'amount' => 70_000, 'due_on' => '2027-09-01'],
        ['public_id' => $last->public_id, 'amount' => 30_000, 'due_on' => '2027-10-01'],
    ]);

    expect(staleIssue($this, $entry, $stale)->load('installments')->amount())->toBe(70_000)
        ->and($this->rate->fresh()->amount)->toBe(70_000);
})->with(['invoke', 'positions']);

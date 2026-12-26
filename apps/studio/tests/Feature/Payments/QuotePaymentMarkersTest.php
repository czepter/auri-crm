<?php

use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// AURIC-444: die Merker an Angebot und Rechnung.

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

it('lets an accepted quote record that it needs no rates and nothing else', function () {
    $quote = Quote::factory()->create(['status' => QuoteStatus::Accepted, 'accepted_at' => now()]);

    $quote->update(['payments_waived_at' => now()]);

    expect($quote->fresh()->payments_waived_at?->toDateTimeString())->toBe('2026-08-20 10:00:00')
        ->and(fn () => $quote->update(['payments_waived_at' => null, 'net' => 1]))
        ->toThrow(RuntimeException::class, 'cannot modify [net]');
});

it('keeps whether an invoice was issued as the final one', function () {
    $project = bookedContactProject();
    Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Accepted, 'accepted_at' => now(), ...Quote::computeVat(0)]);
    [$deposit, $last] = app(CreatePaymentPlan::class)($project, 100_000, ['2026-09-01', '2026-10-01'])->installments()->get();

    expect(app(IssueInvoice::class)($deposit)->fresh()->was_final)->toBeFalse()
        ->and(app(IssueInvoice::class)($last->fresh())->fresh()->was_final)->toBeTrue();
});

it('marks an invoice without a rate as not final', function () {
    $project = bookedContactProject();
    $invoice = app(IssueInvoice::class)->positions($project->primaryContact(), $project, [['title' => 'Abzug', 'unit_price' => 5_000]], '2026-12-01');

    expect($invoice->fresh()->was_final)->toBeFalse();
});

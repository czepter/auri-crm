<?php

use App\Crm\Models\ClientCase;
use App\Models\AuditLog;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('expires own sent quotes past valid_until and leaves the rest', function () {
    $case = ClientCase::factory()->create();
    $make = fn (QuoteStatus $status, $validUntil) => Quote::factory()->for($case, 'case')
        ->create(['status' => $status, 'valid_until' => $validUntil]);

    $late = $make(QuoteStatus::Sent, today()->subDay());
    $today = $make(QuoteStatus::Sent, today());
    $accepted = $make(QuoteStatus::Accepted, today()->subDay());

    $this->artisan('quotes:expire')->assertSuccessful();

    expect($late->fresh()->status)->toBe(QuoteStatus::Expired)
        ->and($today->fresh()->status)->toBe(QuoteStatus::Sent)
        ->and($accepted->fresh()->status)->toBe(QuoteStatus::Accepted)
        ->and(AuditLog::where('event', 'quote.expired')->where('subject', $late->public_id)->value('case_id'))->toBe($case->id);
});

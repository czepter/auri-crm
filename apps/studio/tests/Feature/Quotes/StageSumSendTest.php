<?php

use App\Enums\StaffRole;
use App\Enums\Capability;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Actions\SendQuote;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());

/** @param  list<array{0: int, 1: int}>  $stages  percent, minimum */
function stagedQuote(array $stages): Quote
{
    $quote = Quote::factory()->for(bookedContactProject(), 'case')->create(['status' => QuoteStatus::Draft]);
    $quote->items()->create(['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000]);

    foreach ($stages as $order => [$percent, $minimum]) {
        $quote->paymentStages()->create(['label' => "Rate {$order}", 'percent' => $percent, 'minimum' => $minimum, 'sort_order' => $order]);
    }

    $quote->recalculateTotal();

    return $quote->fresh();
}

it('refuses every way of sending while the stages do not add up to 100 %', function (int $first, int $second) {
    $quote = stagedQuote([[$first, 0], [$second, 0]]);
    $message = __('quotes.stagePercentSum', ['percent' => $first + $second]);

    expect(fn () => app(MarkQuoteSent::class)($quote, 'self'))->toThrow(ValidationException::class, $message)
        ->and(fn () => app(SendQuote::class)($quote))->toThrow(ValidationException::class, $message);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post("/angebote/{$quote->public_id}/versendet")
        ->assertSessionHasErrors('quote');

    useSurface(Surface::API);
    $bearer = staffMember(StaffRole::Admin)->createToken('t', [Capability::ManageQuotes->value])->plainTextToken;
    foreach (['send', 'mark-sent'] as $way) {
        $this->withToken($bearer)->withHeader('Idempotency-Key', "stages-{$way}")
            ->postJson("/api/quotes/{$quote->public_id}/{$way}")
            ->assertUnprocessable();
    }

    expect($quote->fresh()->status)->toBe(QuoteStatus::Draft);
    Notification::assertNothingSent();
})->with([[50, 40], [60, 60]]);

it('sends a plan that adds up, one with a fixed amount, and one without stages', function (array $stages) {
    $quote = stagedQuote($stages);

    app(MarkQuoteSent::class)($quote, 'self');

    expect($quote->fresh()->status)->toBe(QuoteStatus::Sent);
})->with([
    'percent' => [[[30, 0], [70, 0]]],
    'fixed reservation fee' => [[[0, 20_000], [100, 0]]],
    'none' => [[]],
]);

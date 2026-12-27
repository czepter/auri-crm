<?php

use App\Crm\Actions\AdvanceLeadStage;
use App\Crm\Actions\AdvanceShootStatus;
use App\Crm\Actions\BookCase;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadStage;
use App\Crm\Events\LeadStageChanged;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Models\AuditLog;
use App\Models\User;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Models\Quote;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

it('advances a lead, emits the event, and restores the original entry time on undo', function () {
    Event::fake([LeadStageChanged::class]);
    $lead = Lead::factory()->atStage(LeadStage::New, daysAgo: 9)->create();
    $entered = $lead->stage_entered_at;

    $advanced = app(AdvanceLeadStage::class)($lead, stage(LeadStage::Contacted));
    expect($advanced->stage->key)->toBe(LeadStage::Contacted->value)
        ->and($advanced->stage_entered_at->isToday())->toBeTrue();

    Event::assertDispatched(LeadStageChanged::class, fn ($e) => $e->from->key === LeadStage::New->value
        && $e->to->key === LeadStage::Contacted->value);

    app(AdvanceLeadStage::class)($advanced, stage(LeadStage::New));
    expect($lead->fresh()->stage->key)->toBe(LeadStage::New->value)
        ->and($lead->fresh()->stage_entered_at->diffInSeconds($entered))->toBeLessThan(2);
});

it('refuses no-op, lost-lead advances, and double-lost', function () {
    $sent = Lead::factory()->atStage(LeadStage::QuoteSent)->create();
    expect(fn () => app(AdvanceLeadStage::class)($sent, stage(LeadStage::QuoteSent)))->toThrow(DomainException::class);

    $lost = Lead::factory()->lost('Budget')->create();
    expect(fn () => app(AdvanceLeadStage::class)($lost, stage(LeadStage::Contacted)))->toThrow(DomainException::class)
        ->and(fn () => app(AdvanceLeadStage::class)->markLost($lost, 'Nochmal'))->toThrow(DomainException::class);

    expect(AuditLog::where('event', 'lead.stage_changed')->count())->toBe(0);
});

it('books the project and backdates shoots when reaching gebucht, and leaves existing bookings intact', function () {
    $lead = Lead::factory()->atStage(LeadStage::QuoteAccepted)->create();
    $shoot = Shoot::factory()->for($lead->case, 'case')->create();

    app(AdvanceLeadStage::class)($lead, stage(LeadStage::Booked), User::factory()->create(), CarbonImmutable::parse('2026-05-02 10:00'));

    expect($lead->case->fresh()->isBooked())->toBeTrue()
        ->and($lead->case->fresh()->booked_at->toDateString())->toBe('2026-05-02')
        ->and($shoot->fresh()->status_entered_at->toDateString())->toBe('2026-05-02');

    $alreadyBooked = Lead::factory()->atStage(LeadStage::QuoteAccepted)->create();
    markBooked($alreadyBooked->case, ['booked_at' => '2026-04-01 10:00']);
    app(AdvanceLeadStage::class)($alreadyBooked, stage(LeadStage::Booked), User::factory()->create());

    expect($alreadyBooked->case->fresh()->booked_at->toDateString())->toBe('2026-04-01');
});

it('unbooks when leaving gebucht unless a payment plan hangs off the case', function () {
    $actor = User::factory()->create();
    $lead = Lead::factory()->create();

    app(AdvanceLeadStage::class)($lead, stage(LeadStage::Booked), $actor);
    app(AdvanceLeadStage::class)($lead->fresh(), stage(LeadStage::QuoteAccepted), $actor);

    expect(ClientCase::booked()->count())->toBe(0)
        ->and($lead->fresh()->stage->key)->toBe(LeadStage::QuoteAccepted->value);

    app(AdvanceLeadStage::class)($lead->fresh(), stage(LeadStage::Booked), $actor);
    PaymentPlan::factory()->for(ClientCase::booked()->sole(), 'case')->create();

    expect(fn () => app(AdvanceLeadStage::class)($lead->fresh(), stage(LeadStage::QuoteAccepted), $actor))
        ->toThrow(DomainException::class);
    expect($lead->fresh()->stage->key)->toBe(LeadStage::Booked->value);
});

it('rolls back stage move when booking fails and rolls back close when shoot cancel fails', function () {
    $this->mock(BookCase::class)->shouldReceive('__invoke')->andThrow(new DomainException('Shoot'));
    $lead = Lead::factory()->atStage(LeadStage::QuoteAccepted)->create();

    expect(fn () => app(AdvanceLeadStage::class)($lead, stage(LeadStage::Booked), User::factory()->create()))
        ->toThrow(DomainException::class);
    expect($lead->fresh()->stage->key)->toBe(LeadStage::QuoteAccepted->value);

    $this->mock(AdvanceShootStatus::class)->shouldReceive('cancel')->andThrow(new RuntimeException('boom'));
    $other = Lead::factory()->create();
    Shoot::factory()->for($other->case, 'case')->create();

    expect(fn () => app(AdvanceLeadStage::class)->markLost($other, 'Budget'))->toThrow(RuntimeException::class);
    expect($other->case->fresh()->closed_at)->toBeNull();
});

it('follows quote transitions forward without regressing a lead further along', function () {
    Notification::fake();
    $lead = Lead::factory()->create();
    $lead->case->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    $quote = Quote::factory()->create(['case_id' => $lead->case_id]);
    $ahead = Lead::factory()->atStage(LeadStage::Booked)->create();
    $later = Quote::factory()->create(['case_id' => $ahead->case_id]);

    app(MarkQuoteSent::class)($quote, 'self');
    expect($lead->fresh()->stage->key)->toBe(LeadStage::QuoteSent->value);

    app(AcceptQuote::class)($quote->fresh(), $lead->case->primaryContact(), null);
    app(MarkQuoteSent::class)($later, 'self');

    expect($lead->fresh()->stage->key)->toBe(LeadStage::QuoteAccepted->value)
        ->and($ahead->fresh()->stage->key)->toBe(LeadStage::Booked->value);
});

it('cancels open shoots on markLost, preserves earlier cancellations, and restores on reopen', function () {
    $lead = Lead::factory()->atStage(LeadStage::QuoteSent)->create();
    $open = Shoot::factory()->for($lead->case, 'case')->create();
    $earlier = Shoot::factory()->for($lead->case, 'case')->create(['cancelled_at' => now()->subWeek(), 'cancelled_reason' => 'Regen']);

    app(AdvanceLeadStage::class)->markLost($lead, 'Budget', lostAt: CarbonImmutable::parse('2026-05-02 10:00'));

    expect($lead->fresh()->isLost())->toBeTrue()
        ->and($lead->fresh()->stage->key)->toBe(LeadStage::QuoteSent->value)
        ->and($open->fresh()->cancelled_at->toDateString())->toBe('2026-05-02')
        ->and($earlier->fresh()->cancelled_reason)->toBe('Regen');

    app(AdvanceLeadStage::class)->reopen($lead);

    expect($lead->fresh()->isLost())->toBeFalse()
        ->and($open->fresh()->isCancelled())->toBeFalse()
        ->and($earlier->fresh()->isCancelled())->toBeTrue();

    app(AdvanceLeadStage::class)($lead->fresh(), stage(LeadStage::Contacted));
    expect($lead->fresh()->stage->key)->toBe(LeadStage::Contacted->value);
});

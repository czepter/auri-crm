<?php

use App\Automation\Actions\SeedDefaultAutomationRules;
use App\Automation\Actions\SweepDateOffsetAutomationRules;
use App\Automation\Enums\AutomationCondition;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRule;
use App\Automation\Models\AutomationRun;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
use App\Notifications\Support\NotificationPreferences;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    staffMember();

    $this->sent = CarbonImmutable::parse('2026-06-01 10:00', 'UTC');
    $this->contact = Contact::factory()->create();
    $this->case = ClientCase::factory()->create(['portal_visible' => true]);
    $this->case->attachContact($this->contact, CaseContactRole::Primary);
    $this->quote = Quote::factory()->for($this->case, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => $this->sent]);
    $this->thread = Thread::factory()->create(['case_id' => $this->case->id]);

    $this->sweep = fn (int $day) => app(SweepDateOffsetAutomationRules::class)($this->sent->addDays($day));
    $this->drafts = fn () => AutomationRun::query()->where('status', AutomationRunStatus::AwaitingApproval)->count();
});

function messageAt(CarbonImmutable $at, array $attributes): void
{
    Message::factory()->create($attributes)->forceFill(['created_at' => $at])->save();
}

it('drafts at day 7, 14 and 28 while the client is silent', function () {
    app(SeedDefaultAutomationRules::class)();

    messageAt($this->sent->subDay(), ['thread_id' => $this->thread->id, 'contact_id' => $this->contact->id]);
    Message::factory()->fromStaff()->create(['thread_id' => $this->thread->id])->forceFill(['created_at' => $this->sent->addDay()])->save();

    foreach ([7, 14, 28] as $day) {
        ($this->sweep)($day);
    }

    expect(($this->drafts)())->toBe(3);
});

it('drafts nothing further once the client has written', function () {
    app(SeedDefaultAutomationRules::class)();

    ($this->sweep)(7);
    messageAt($this->sent->addDays(10), ['thread_id' => $this->thread->id, 'contact_id' => $this->contact->id]);
    ($this->sweep)(14);
    ($this->sweep)(28);

    expect(($this->drafts)())->toBe(1);
});

it('drafts nothing for an accepted quote', function () {
    app(SeedDefaultAutomationRules::class)();
    $this->quote->update(['status' => QuoteStatus::Accepted]);

    foreach ([7, 14, 28] as $day) {
        ($this->sweep)($day);
    }

    expect(($this->drafts)())->toBe(0);
});

it('gives a seeded studio the later rungs and the condition', function () {
    app(SeedDefaultAutomationRules::class)();
    AutomationRule::query()->whereIn('key', ['quote-no-reply-second', 'quote-no-reply-third', 'packing-list'])->delete();
    AutomationRule::query()->where('key', 'quote-no-reply')->update(['condition' => null]);

    (require database_path('migrations/2026_12_14_100000_add_quote_follow_up_rules.php'))->up();

    expect(AutomationRule::query()->where('key', 'like', 'quote-no-reply%')->where('condition', AutomationCondition::QuoteUnanswered)->count())->toBe(3)
        ->and(AutomationRule::query()->where('key', 'packing-list')->exists())->toBeFalse();
});

it('drafts to the quote recipient of an unbooked project without portal access', function () {
    app(SeedDefaultAutomationRules::class)();
    $this->case->update(['portal_visible' => false]);
    $payer = Contact::factory()->create(['name' => 'Kim Zahlmann']);
    $this->case->attachContact($payer, CaseContactRole::Payer);

    ($this->sweep)(7);

    $run = AutomationRun::query()->where('status', AutomationRunStatus::AwaitingApproval)->sole();
    expect($run->contact_ids)->toBe([$payer->id])
        ->and($run->body)->toStartWith('Guten Tag Kim Zahlmann,');
});

it('drafts nothing to an unsubscribed quote recipient', function () {
    app(SeedDefaultAutomationRules::class)();
    app(NotificationPreferences::class)->set($this->contact, '*', 'mail', false);

    ($this->sweep)(7);

    expect(($this->drafts)())->toBe(0);
});

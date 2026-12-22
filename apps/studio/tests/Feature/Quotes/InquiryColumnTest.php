<?php

use App\Automation\Actions\SeedWorkflowTemplates;
use App\Automation\Enums\AutomationAction;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\AutomationTriggerType;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Models\AutomationRule;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Models\User;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Screens\ReadInquiryColumn;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->staff = User::factory()->withMfa()->create();
    $this->actingAs($this->staff, 'staff');

    app(SeedWorkflowTemplates::class)();
});

/** A sent reminder step of the quote workflow. */
function reminded(ClientCase $project): void
{
    $definition = WorkflowDefinition::query()->where('key', 'angebot')->with('published')->sole();

    WorkflowRun::query()->firstOrCreate(['case_id' => $project->id, 'workflow_definition_id' => $definition->id], [
        'workflow_version_id' => $definition->published->id,
        'status' => WorkflowRunStatus::Done,
        'current_node_id' => 'erinnerung',
        'dedupe_key' => 'test',
    ])->log('erinnerung', WorkflowStepResult::Sent);
}

function projectWithPhone(string $name, string $phone = '+49 40 1234567'): ClientCase
{
    $project = ClientCase::factory()->create(['name' => $name]);
    $project->attachContact(
        Contact::factory()->create(['phone' => $phone]),
        CaseContactRole::Primary,
    );

    return $project;
}

it('does not row a silent quote the machine has not chased yet', function () {
    // Decision 2, and the whole design: the Übersicht shows what the machine
    // cannot do. A quote whose reminder has not gone out yet is the machine's
    // job, not a phone call.
    $project = projectWithPhone('Reuter & Sölter');
    Quote::factory()->for($project, 'case')->create([
        'status' => QuoteStatus::Sent,
        'valid_until' => now()->addDays(5)->toDateString(),
    ]);

    expect(app(ReadInquiryColumn::class)())->toBeEmpty();
});

it('rows a silent quote once the reminders are exhausted', function () {
    $project = projectWithPhone('Reuter & Sölter');
    $quote = Quote::factory()->for($project, 'case')->create([
        'status' => QuoteStatus::Sent,
        'valid_until' => now()->addDays(5)->toDateString(),
    ]);

    reminded($project);
    reminded($project);

    $rows = app(ReadInquiryColumn::class)();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->who)->toBe('Reuter & Sölter')
        ->and($rows->first()->what)->toBe('Angebot still,')
        ->and($rows->first()->emphasis)->toBe('läuft '.$quote->valid_until->format('d.m.Y').' ab')
        ->and($rows->first()->whatTail)->toContain('2× erinnert')
        ->and($rows->first()->action->kind)->toBe('tel')
        ->and($rows->first()->action->target)->toBe('tel:+49401234567')
        ->and($rows->first()->hot)->toBeTrue()
        ->and($rows->first()->projectId)->toBe($project->public_id);
});

it('counts what the old follow-up rule sent', function () {
    $project = projectWithPhone('Alt');
    Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Sent, 'valid_until' => now()->addDays(3)]);
    $rule = AutomationRule::create(['key' => 'quote-follow-up', 'name' => 'Nachfassen', 'trigger_type' => AutomationTriggerType::DateOffset, 'action' => AutomationAction::MailDraft, 'notification_subject' => 'Nachfassen', 'notification_body' => 'Hallo']);
    AutomationRun::query()->forceCreate(['automation_rule_id' => $rule->id, 'anchorable_type' => $project->getMorphClass(), 'anchorable_id' => $project->id, 'idempotency_key' => 'alt', 'fired_at' => now(), 'status' => AutomationRunStatus::Sent]);

    expect(app(ReadInquiryColumn::class)()->sole()->whatTail)->toContain('1× erinnert');
});

it('drops the action when the contact has no phone number', function () {
    // A button that dials nothing is worse than no button; the row still
    // states the fact.
    $project = projectWithPhone('Ohne Telefon', phone: '');
    $quote = Quote::factory()->for($project, 'case')->create([
        'status' => QuoteStatus::Sent,
        'valid_until' => now()->addDays(5)->toDateString(),
    ]);
    reminded($project);

    expect(app(ReadInquiryColumn::class)()->first()->action)->toBeNull();
});

it('shows a crew member only their own projects', function () {
    $project = projectWithPhone('Nicht meins');
    Quote::factory()->for($project, 'case')->create([
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now()->subDay(),
    ]);

    $crew = User::factory()->withMfa()->create(['role' => StaffRole::Contributor]);

    expect(app(ReadInquiryColumn::class)($crew))->toBeEmpty();
});

it('orders chased quotes by soonest expiry first', function () {
    $soon = projectWithPhone('Läuft bald ab');
    Quote::factory()->for($soon, 'case')->create(['status' => QuoteStatus::Sent, 'valid_until' => now()->addDays(3)->toDateString()]);
    reminded($soon);

    $later = projectWithPhone('Läuft später ab');
    Quote::factory()->for($later, 'case')->create(['status' => QuoteStatus::Sent, 'valid_until' => now()->addDays(10)->toDateString()]);
    reminded($later);

    $rows = app(ReadInquiryColumn::class)();

    expect($rows->pluck('who')->all())->toBe(['Läuft bald ab', 'Läuft später ab']);
});

it('does not throw when no viewer is authenticated', function () {
    // ClientCase::visibleTo() takes a non-nullable User; the guard on each
    // sub-query keeps a null viewer from ever reaching it (mirrors
    // ReadPaymentColumn's shape).
    auth('staff')->logout();

    Quote::factory()->create(['status' => QuoteStatus::Accepted, 'accepted_at' => now()->subDay()]);

    expect(fn () => app(ReadInquiryColumn::class)())->not->toThrow(TypeError::class);
});

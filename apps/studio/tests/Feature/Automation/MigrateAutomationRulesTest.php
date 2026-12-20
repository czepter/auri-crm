<?php

use App\Automation\Actions\CutOverToWorkflows;
use App\Automation\Actions\MigrateAutomationRules;
use App\Automation\Actions\PublishWorkflowVersion;
use App\Automation\Actions\SaveWorkflowDraft;
use App\Automation\Actions\SeedWorkflowTemplates;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\AutomationRule;
use App\Automation\Models\LegacyRuleMigration;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowVersion;
use App\Automation\Support\WorkflowAnchors;
use App\Automation\Support\WorkflowClock;
use App\Automation\Support\WorkflowGraphCheck;
use App\Automation\Support\WorkflowPlaceholders;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Shoot;
use App\Enums\WorkflowEventType;
use App\Models\StudioSettings;
use App\Models\WorkflowEvent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    StudioSettings::current()->forceFill(['timezone' => 'Europe/Berlin'])->save();
    StudioSettings::forgetCurrent();
    seedLiveAutomationRules();
    AutomationRule::query()->where('key', 'crew-briefing-day-before')->update(['is_active' => false]);
});

function migrated(bool $apply = true): array
{
    return collect(app(MigrateAutomationRules::class)($apply))->keyBy(fn (array $row) => $row['key'] ?? $row['rule'])->all();
}

function counts(): array
{
    return [LegacyRuleMigration::count(), WorkflowDefinition::count(), WorkflowVersion::count()];
}

function dateRule(array $attributes = []): AutomationRule
{
    return AutomationRule::create([
        'name' => 'Eigene Regel',
        'trigger_type' => 'date_offset',
        'anchor' => 'per_shoot',
        'offset_days' => 7,
        'direction' => 'before',
        'notification_subject' => 'Betreff {{ project.name }}',
        'notification_body' => "Hallo {{ contact.name }},\n\nText zu {{ shoot.date }}.",
        'is_active' => true,
        ...$attributes,
    ]);
}

it('writes nothing in a dry run and reports what apply then does', function () {
    $dry = migrated(false);

    expect(counts())->toBe([0, 0, 0])
        ->and(collect(migrated())->pluck('outcome')->all())->toBe(collect($dry)->pluck('outcome')->all());
});

it('creates nothing on a second pass', function () {
    migrated();
    $after = counts();

    expect(migrated())->each->not->toBeEmpty()
        ->and(counts())->toBe($after);
});

it('replaces the step of a customized rule in a new published version of the studio workflow', function () {
    AutomationRule::where('key', 'shoot-reminder-7-days-before')->update([
        'notification_body' => "Wir sehen uns am {{ shoot.date }}.\n\nBis bald",
        'offset_days' => 10,
    ]);

    $rows = migrated();

    $definition = WorkflowDefinition::where('key', 'vorbereitung')->sole();
    $graph = collect($definition->published->graph['nodes'])->keyBy('id');

    expect($rows['shoot-reminder-7-days-before'])->toMatchArray(['outcome' => 'replaced', 'workflow' => 'vorbereitung', 'nodes' => ['woche']])
        ->and($graph['woche']['params']['body'])->toBe("Wir sehen uns am {Shooting-Datum}.\n\nBis bald\n\n{Signatur}")
        ->and($graph['vorher_7']['params'])->toMatchArray(['amount' => 10, 'unit' => 'days'])
        ->and($rows['packing-list']['outcome'])->toBe('covered');
});

it('flags an offset that breaks the order of the waits', function () {
    AutomationRule::where('key', 'shoot-reminder-7-days-before')->update(['offset_days' => 20]);

    expect(migrated()['shoot-reminder-7-days-before'])->toMatchArray(['outcome' => 'review'])
        ->and(WorkflowDefinition::where('key', 'vorbereitung')->sole()->versions)->toHaveCount(1);
});

it('leaves a standard step as it is when the rule is unchanged', function () {
    expect(migrated()['packing-list'])->toMatchArray(['outcome' => 'covered', 'workflow' => 'vorbereitung', 'nodes' => ['packen']])
        ->and(WorkflowDefinition::where('key', 'vorbereitung')->sole()->versions)->toHaveCount(1);
});

it('turns a rule without a standard step into a workflow of its own that stays off', function () {
    $rows = migrated();
    $definition = WorkflowDefinition::where('key', 'regel-'.AutomationRule::where('key', 'quote-no-reply')->value('public_id'))->sole();

    expect($rows['quote-no-reply'])->toMatchArray(['outcome' => 'own', 'workflow' => $definition->key])
        ->and($definition->mode)->toBe(WorkflowMode::Off)
        ->and($definition->name)->toBe('Angebot ohne Antwort')
        ->and(app(WorkflowGraphCheck::class)->errors($definition->published->graph))->toBe([])
        ->and(collect($definition->published->graph['nodes'])->firstWhere('id', 'warten')['params'])->toEqual(['kind' => 'duration', 'amount' => 7, 'unit' => 'days', 'time' => '09:00'])
        ->and($rows['crew-briefing-day-before'])->toMatchArray(['outcome' => 'inactive', 'note' => 'Crew-Empfänger wird Studio-Team']);
});

it('flags a customized text with a merge field that has no placeholder', function () {
    AutomationRule::where('key', 'inquiry-first-reply')->update(['notification_subject' => 'Neu: {{ inquiry.availability }}']);

    expect(migrated()['inquiry-first-reply'])->toMatchArray(['outcome' => 'review', 'note' => 'Feld inquiry.availability hat keinen Platzhalter']);
});

it('sorts a deactivated rule, a standard step that was switched off and test leftovers', function () {
    AutomationRule::where('key', 'gallery-expiry-soon')->update(['is_active' => false]);
    AutomationRule::where('key', 'booking-confirmation')->update(['is_active' => false]);
    dateRule(['name' => 'Neue Regel']);

    $rows = migrated();

    expect($rows['gallery-expiry-soon']['outcome'])->toBe('inactive')
        ->and($rows['booking-confirmation'])->toMatchArray(['outcome' => 'inactive', 'workflow' => 'buchung', 'note' => 'Regel deaktiviert, Workflow aus'])
        ->and($rows['Neue Regel'])->toMatchArray(['outcome' => 'discarded', 'workflow' => null]);
});

it('asks for a decision on a switched-off rule only while its standard workflow runs', function () {
    AutomationRule::where('key', 'booking-confirmation')->update(['is_active' => false]);
    app(SeedWorkflowTemplates::class)();
    WorkflowDefinition::where('key', 'buchung')->update(['mode' => WorkflowMode::Draft]);

    expect(migrated()['booking-confirmation'])->toMatchArray(['outcome' => 'review', 'note' => 'Regel deaktiviert, Standardschritt aktiv']);

    WorkflowDefinition::where('key', 'buchung')->update(['mode' => WorkflowMode::Off]);
    migrated();
    WorkflowDefinition::where('key', 'buchung')->update(['mode' => WorkflowMode::Draft]);

    expect(app(CutOverToWorkflows::class)->blockers())->toBe(['Buchungsbestätigung: Regel deaktiviert, Standardschritt aktiv']);
});

it('covers a rule with the steps a workflow published from an older template has', function () {
    app(SeedWorkflowTemplates::class)();
    $graph = json_decode(file_get_contents(__DIR__.'/../../Fixtures/workflow-graphs/anfrage-template-v1.json'), true)['Anfrage, Vorlage Version 1'];
    $anfrage = WorkflowDefinition::where('key', 'anfrage')->sole();
    app(SaveWorkflowDraft::class)($anfrage, $graph);
    app(PublishWorkflowVersion::class)($anfrage);

    expect(migrated()['inquiry-first-reply'])->toMatchArray(['outcome' => 'covered', 'workflow' => 'anfrage', 'nodes' => ['eingang']]);
});

it('lets the standard step cover a client rule that was never switched on', function () {
    AutomationRule::where('key', 'shoot-reminder-7-days-before')->update(['is_active' => false, 'previewed_at' => null]);

    expect(migrated()['shoot-reminder-7-days-before'])->toMatchArray(['outcome' => 'covered', 'workflow' => 'vorbereitung']);
});

it('notices a rule changed after it was migrated and leaves the mapping alone', function () {
    migrated();
    $checksum = LegacyRuleMigration::query()->orderBy('id')->value('checksum');
    $rule = AutomationRule::where('key', 'quote-no-reply')->first();
    $rule->update(['offset_days' => 9]);

    expect(migrated()['quote-no-reply'])->toMatchArray(['outcome' => 'review', 'note' => 'changed_since_migration'])
        ->and(LegacyRuleMigration::where('automation_rule_id', $rule->id)->sole()->outcome->value)->toBe('own')
        ->and(LegacyRuleMigration::query()->orderBy('id')->value('checksum'))->toBe($checksum);
});

it('starts no run from a migrated workflow while it is off', function () {
    migrated();
    $own = WorkflowDefinition::where('key', 'like', 'regel-%')->pluck('id');
    $case = ClientCase::factory()->create();

    foreach (['quote_sent', 'shoot_scheduled', 'gallery_published', 'inquiry_received', 'installment_created', 'shoot_status_changed'] as $event) {
        WorkflowEvent::record(WorkflowEventType::from($event), $case->id);
    }

    expect($own)->not->toBeEmpty()
        ->and(WorkflowRun::whereIn('workflow_definition_id', $own)->count())->toBe(0);

    $quote = WorkflowDefinition::where('key', 'regel-'.AutomationRule::where('key', 'quote-no-reply')->value('public_id'))->sole();
    $quote->update(['mode' => WorkflowMode::Draft]);
    WorkflowEvent::record(WorkflowEventType::QuoteSent, ClientCase::factory()->create()->id);

    expect(WorkflowRun::where('workflow_definition_id', $quote->id)->count())->toBe(1);
});

// The legacy sweep fires on the day anchor ∓ offset; the workflow wakes on the local date its wait computes.
it('wakes on the day the legacy sweep fires, across a clock change', function (string $anchor, string $direction, int $days, string $on) {
    $rule = dateRule(['anchor' => $anchor, 'direction' => $direction, 'offset_days' => $days]);
    migrated();

    $wait = collect(WorkflowDefinition::where('key', "regel-{$rule->public_id}")->sole()->published->graph['nodes'])->firstWhere('id', 'warten')['params'];
    $from = CarbonImmutable::parse("{$on} 12:00", 'Europe/Berlin');
    $legacy = $direction === 'before' ? $from->subDays($days) : $from->addDays($days);
    $sign = ($wait['kind'] === 'relative_date' && $wait['direction'] === 'before') ? -1 : 1;
    $wakes = app(WorkflowClock::class)->offset($from, $sign * $wait['amount'], $wait['unit'], $wait['time'])->setTimezone('Europe/Berlin');

    expect($wakes->toDateString())->toBe($legacy->toDateString());
})->with([
    'shoot, 7 before over the spring change' => ['per_shoot', 'before', 7, '2027-03-30'],
    'quote validity, 7 before' => ['quote_validity', 'before', 7, '2027-03-30'],
    'installment, 7 before' => ['installment_due', 'before', 7, '2027-03-30'],
    'gallery expiry, 14 before' => ['gallery_expiry', 'before', 14, '2027-04-05'],
    'delivered, 3 after over the autumn change' => ['delivered', 'after', 3, '2027-10-31'],
    'quote sent, 3 after' => ['quote_sent', 'after', 3, '2027-10-31'],
    'inquiry captured, 2 after' => ['inquiry_captured', 'after', 2, '2027-10-30'],
]);

it('wakes a migrated shoot rule on the date the legacy sweep fires', function () {
    $rule = dateRule(['offset_days' => 7]);
    migrated();

    $wait = collect(WorkflowDefinition::where('key', "regel-{$rule->public_id}")->sole()->published->graph['nodes'])->firstWhere('id', 'warten')['params'];
    $case = ClientCase::factory()->create();
    Shoot::factory()->for($case, 'case')->primary()->on('2027-03-30')->create();

    expect(app(WorkflowAnchors::class)->wake($wait, $case)->setTimezone('Europe/Berlin')->toDateString())->toBe('2027-03-23');
});

it('fills the placeholders a converted rule text uses from the case and the studio', function () {
    StudioSettings::current()->forceFill(['bank_account_holder' => 'Foto Berg', 'bank_iban' => 'DE02120300000000202051'])->save();
    StudioSettings::forgetCurrent();
    $case = ClientCase::factory()->create(['name' => 'Hochzeit Berg']);

    [$text, $missing] = app(WorkflowPlaceholders::class)->fill('{Projekt}: {Kontoinhaber}, {IBAN}', $case, null);

    expect($text)->toBe('Hochzeit Berg: Foto Berg, DE02120300000000202051')
        ->and($missing)->toBe([]);
});

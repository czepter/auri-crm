<?php

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\AutomationRule;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDefinition;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Shoot;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    StudioSettings::current()->forceFill(['timezone' => 'Europe/Berlin'])->save();
    StudioSettings::forgetCurrent();
    $this->travelTo(CarbonImmutable::parse('2027-03-01 08:00', 'UTC'));
    staffMember();
    seedLiveAutomationRules();
});

/** @return string what the migration printed to the deploy log */
function retire(): string
{
    ob_start();

    try {
        DB::transaction(fn () => (require database_path('migrations/2026_12_22_090000_retire_legacy_automation_rules.php'))->up());

        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

function legacyRun(array $attributes = []): AutomationRun
{
    $case = ClientCase::factory()->create();

    return AutomationRun::query()->forceCreate([
        'anchorable_type' => $case->getMorphClass(),
        'anchorable_id' => $case->id,
        'idempotency_key' => fake()->uuid(),
        'fired_at' => now(),
        'status' => AutomationRunStatus::Sent,
        ...$attributes,
    ]);
}

function legacyExport(): array
{
    return json_decode(Storage::disk('local')->get(Storage::disk('local')->files('exports')[0]), true);
}

it('switches a legacy studio, exports the rows and drops the legacy tables', function () {
    $case = ClientCase::factory()->booked()->create(['name' => 'Hochzeit Berg']);
    Shoot::factory()->for($case, 'case')->primary()->on('2027-03-07')->create();
    $rule = AutomationRule::where('key', 'quote-no-reply')->sole();
    $old = legacyRun(['automation_rule_id' => $rule->id]);
    $reminder = legacyRun(['status' => AutomationRunStatus::AwaitingApproval]);

    retire();

    expect(Schema::hasTable('automation_rules'))->toBeFalse()
        ->and(Schema::hasTable('legacy_rule_migrations'))->toBeFalse()
        ->and(Schema::hasColumn('automation_runs', 'automation_rule_id'))->toBeFalse()
        ->and(Schema::hasColumn('studio_settings', 'scheduling_engine'))->toBeFalse()
        ->and(WorkflowDefinition::where('key', "regel-{$rule->public_id}")->exists())->toBeTrue()
        ->and(AutomationRun::find($old->id))->toBeNull()
        ->and($reminder->fresh()->status)->toBe(AutomationRunStatus::AwaitingApproval)
        ->and(legacyExport()['automation_rules'])->toHaveCount(count(config('automation.rules')))
        ->and(collect(legacyExport()['automation_runs'])->pluck('id'))->toContain($old->id)
        ->and(legacyExport()['legacy_rule_migrations'])->not->toBeEmpty()
        ->and(DB::table('auric_226_export')->count())->toBe(1);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get('/workflows')
        ->assertInertia(fn ($page) => $page
            ->where('notSent', fn ($items) => collect($items)->contains(fn ($item) => $item['case'] === ['id' => $case->public_id, 'name' => 'Hochzeit Berg'] && $item['rule'] === 'Shooting-Erinnerung')));
});

it('lists an active rule whose standard workflow is off', function () {
    AutomationRule::where('key', '!=', 'packing-list')->update(['is_active' => false]);
    $rule = AutomationRule::where('key', 'packing-list')->value('name');

    $printed = retire();
    $workflow = WorkflowDefinition::where('key', 'vorbereitung')->sole();

    expect(AuditLog::where('event', 'automation.cutover_stopped')->sole()->context['rules'])->toBe([['rule' => $rule, 'workflow' => $workflow->name]])
        ->and($printed)->toBe("{$rule} → {$workflow->name} (aus)\n")
        ->and($workflow->mode)->toBe(WorkflowMode::Off);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get('/einstellungen/protokoll?ereignis=automation.cutover_stopped')
        ->assertInertia(fn ($page) => $page
            ->where('entries.0.label', 'Umstellung: Regeln ohne aktiven Workflow')
            ->where('entries.0.detail', ["{$rule} → {$workflow->name}"]));
});

it('drops nothing while a rule needs review', function () {
    AutomationRule::where('key', 'shoot-reminder-7-days-before')->update(['offset_days' => 20]);

    expect(fn () => retire())->toThrow(RuntimeException::class, "AURIC-226: Umstellung nicht bereit:\nShooting-Erinnerung: review")
        ->and(Schema::hasTable('automation_rules'))->toBeTrue()
        ->and(DB::table('studio_settings')->value('scheduling_engine'))->toBe('legacy')
        ->and(DB::table('legacy_rule_migrations')->count())->toBe(0)
        ->and(Storage::disk('local')->files('exports'))->toBe([]);
});

it('only exports and drops on a studio already on the engine', function () {
    DB::table('studio_settings')->update(['scheduling_engine' => 'engine']);

    retire();

    expect(Schema::hasTable('automation_rules'))->toBeFalse()
        ->and(WorkflowDefinition::where('key', 'like', 'regel-%')->exists())->toBeFalse()
        ->and(legacyExport()['legacy_rule_migrations'])->toBe([]);
});

it('refuses while a rule draft waits', function () {
    DB::table('studio_settings')->update(['scheduling_engine' => 'engine']);
    legacyRun(['automation_rule_id' => AutomationRule::query()->value('id'), 'status' => AutomationRunStatus::AwaitingApproval]);

    expect(fn () => retire())->toThrow(RuntimeException::class, 'Regel-Entwürfe im Posteingang: 1')
        ->and(Schema::hasTable('automation_rules'))->toBeTrue();
});

<?php

use App\Automation\Actions\SeedDefaultAutomationRules;
use App\Automation\Actions\SweepDateOffsetAutomationRules;
use App\Automation\Enums\AutomationRecipient;
use App\Automation\Models\AutomationRule;
use App\Automation\Models\AutomationRun;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Shoot;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// Midday keeps UTC and the studio zone on one calendar date; the sweep counts days in the studio zone.
beforeEach(fn () => $this->travelTo(now()->setTime(12, 0)));

function rulePayload(AutomationRule $rule, array $changes = []): array
{
    return [
        'name' => $rule->name,
        'anchor' => $rule->anchor->value,
        'offset_days' => $rule->offset_days,
        'direction' => $rule->direction->value,
        'recipient_type' => $rule->recipient_type->value,
        'notification_subject' => $rule->notification_subject,
        'notification_body' => $rule->notification_body,
        'is_active' => true,
        ...$changes,
    ];
}

it('neither activates nor fires a client rule without a confirmed preview', function () {
    $owner = staffMember(StaffRole::Admin);
    $project = ClientCase::factory()->create();
    $project->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    markBooked($project);
    Shoot::factory()->for($project, 'case')->create(['date' => now()->addDays(7)->toDateString()]);
    $rule = AutomationRule::factory()->inactive()->create();
    $url = "/workflows/regeln/{$rule->public_id}";

    $this->actingAs($owner, 'staff')->patch($url, rulePayload($rule))->assertSessionHasErrors('is_active');
    app(SweepDateOffsetAutomationRules::class)();

    expect($rule->fresh()->is_active)->toBeFalse()
        ->and(AutomationRun::query()->count())->toBe(0);

    $this->patch($url, rulePayload($rule, ['is_active' => false, 'previewed' => true]))->assertSessionHasNoErrors();
    $this->patch($url, rulePayload($rule))->assertSessionHasNoErrors();
    app(SweepDateOffsetAutomationRules::class)();

    expect($rule->fresh()->previewed_by_id)->toBe($owner->id)
        ->and(AutomationRun::query()->count())->toBe(1);
});

it('pauses an edited client rule until its preview is confirmed', function () {
    $project = ClientCase::factory()->create();
    $project->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    markBooked($project);
    Shoot::factory()->for($project, 'case')->create(['date' => now()->addDays(7)->toDateString()]);
    $rule = AutomationRule::factory()->create();
    $url = "/workflows/regeln/{$rule->public_id}";
    $edited = ['notification_body' => 'Neuer Text'];

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->patch($url, rulePayload($rule, $edited))->assertSessionHasNoErrors();
    app(SweepDateOffsetAutomationRules::class)();

    expect($rule->fresh()->is_active)->toBeTrue()
        ->and($rule->fresh()->previewed_at)->toBeNull()
        ->and(AutomationRun::query()->count())->toBe(0);

    $this->patch($url, rulePayload($rule, [...$edited, 'previewed' => true]))->assertSessionHasNoErrors();
    app(SweepDateOffsetAutomationRules::class)();

    expect(AutomationRun::query()->count())->toBe(1);
});

it('asks for the preview on the next activation of an edited client rule', function () {
    $rule = AutomationRule::factory()->create();
    $url = "/workflows/regeln/{$rule->public_id}";
    $edited = ['notification_body' => 'Neuer Text'];

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->patch($url, rulePayload($rule, $edited))->assertSessionHasNoErrors();
    $this->patch($url, rulePayload($rule, [...$edited, 'is_active' => false]))->assertSessionHasNoErrors();
    $this->patch($url, rulePayload($rule, $edited))->assertSessionHasErrors('is_active');
});

it('keeps a client rule running when only offset or name change', function () {
    $project = ClientCase::factory()->create();
    $project->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    markBooked($project);
    Shoot::factory()->for($project, 'case')->create(['date' => now()->addDays(5)->toDateString()]);
    $rule = AutomationRule::factory()->create();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch("/workflows/regeln/{$rule->public_id}", rulePayload($rule, ['offset_days' => 5, 'name' => 'Anderer Name']))
        ->assertSessionHasNoErrors();
    app(SweepDateOffsetAutomationRules::class)();

    expect($rule->fresh()->previewed_at)->not->toBeNull()
        ->and(AutomationRun::query()->count())->toBe(1);
});

it('asks for the preview when a running studio rule turns to the client', function () {
    $rule = AutomationRule::factory()->create(['recipient_type' => AutomationRecipient::Studio, 'previewed_at' => now()]);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch("/workflows/regeln/{$rule->public_id}", rulePayload($rule, ['recipient_type' => 'client']))
        ->assertSessionHasErrors('is_active');
});

it('activates a studio rule without a preview', function () {
    $rule = AutomationRule::factory()->inactive()->create(['recipient_type' => AutomationRecipient::Studio]);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch("/workflows/regeln/{$rule->public_id}", rulePayload($rule))
        ->assertSessionHasNoErrors();

    expect($rule->fresh()->is_active)->toBeTrue();
});

it('seeds client rules paused and unpreviewed, studio rules running', function () {
    app(SeedDefaultAutomationRules::class)();

    expect(AutomationRule::query()->where('recipient_type', AutomationRecipient::Client)->where(fn ($rules) => $rules->where('is_active', true)->orWhereNotNull('previewed_at'))->count())->toBe(0)
        ->and(AutomationRule::query()->where('key', 'packing-list')->value('is_active'))->toBeTrue()
        ->and(AutomationRule::query()->where('key', 'crew-briefing-day-before')->value('is_active'))->toBeFalse();
});

it('marks the rules already running as previewed on migration', function () {
    $migration = require database_path('migrations/2026_12_14_100000_gate_client_automation_rules_behind_preview.php');
    $running = AutomationRule::factory()->create();
    $paused = AutomationRule::factory()->inactive()->create();
    $migration->down();

    $migration->up();

    expect($running->fresh()->is_active)->toBeTrue()
        ->and($running->fresh()->previewed_at)->not->toBeNull()
        ->and($paused->fresh()->previewed_at)->toBeNull();
});

it('audits creating, changing and deleting a rule with its key', function () {
    $owner = staffMember(StaffRole::Admin);
    $this->actingAs($owner, 'staff')->post('/workflows/regeln')->assertRedirect();
    $rule = AutomationRule::query()->latest('id')->firstOrFail();

    $this->actingAs($owner, 'staff')
        ->patch("/workflows/regeln/{$rule->public_id}", rulePayload($rule, ['name' => 'Umbenannt', 'is_active' => false]))
        ->assertSessionHasNoErrors();
    $this->actingAs($owner, 'staff')->delete("/workflows/regeln/{$rule->public_id}")->assertRedirect();

    expect(AuditLog::where('subject', $rule->key)->where('actor_id', $owner->id)->orderBy('id')->pluck('event')->all())
        ->toBe(['automation_rule.created', 'automation_rule.updated', 'automation_rule.deleted']);
});

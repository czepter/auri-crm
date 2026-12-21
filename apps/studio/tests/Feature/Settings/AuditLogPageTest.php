<?php

use App\Automation\Models\WorkflowDefinition;
use App\Crm\Models\ClientCase;
use App\Documents\Models\DocumentTemplate;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

function auditEntries(array $query = []): array
{
    return test()->get('/einstellungen/protokoll?'.http_build_query($query))
        ->assertOk()
        ->viewData('page')['props']['entries'];
}

it('lists the entries newest first with a plain-text event, without the context', function () {
    $owner = staffMember(StaffRole::Admin);
    $project = ClientCase::factory()->create();

    AuditLogger::record('staff.logout', $owner);
    AuditLogger::record('project.booked', $owner, ['note' => 'context-marker'], $project->public_id, $project->id);

    $this->actingAs($owner, 'staff');
    $page = $this->get('/einstellungen/protokoll')->assertOk()->viewData('page')['props'];

    expect(array_column($page['entries'], 'label'))->toBe(['Projekt gebucht', 'Abgemeldet'])
        ->and($page['entries'][0]['actor'])->toBe($owner->name)
        ->and($page['entries'][0]['target'])->toBe(['name' => $project->name, 'href' => "/auftraege/{$project->public_id}"])
        ->and(json_encode($page['entries']))->not->toContain('context-marker');
});

it('hides the page from everybody but the owner', function () {
    $this->actingAs(staffMember(StaffRole::Manager), 'staff')
        ->get('/einstellungen/protokoll')
        ->assertNotFound();
});

it('filters by event, person and period', function () {
    $owner = staffMember(StaffRole::Admin);
    $other = staffMember(StaffRole::Manager);

    AuditLogger::record('staff.logout', $owner);
    AuditLogger::record('staff.logout', $other);
    AuditLogger::record('staff.login.succeeded', $other);
    $old = AuditLogger::record('staff.login.failed', $owner);
    DB::table('audit_logs')->where('id', $old->id)->update(['created_at' => now()->subDays(10)]);

    $this->actingAs($owner, 'staff');

    expect(array_column(auditEntries(['ereignis' => 'staff.logout']), 'label'))->toBe(['Abgemeldet', 'Abgemeldet'])
        ->and(auditEntries(['person' => $other->public_id, 'anmeldungen' => 1]))->toHaveCount(2)
        ->and(auditEntries(['person' => $owner->public_id, 'ereignis' => 'staff.logout']))->toHaveCount(1)
        ->and(auditEntries(['bis' => now()->subDays(5)->format('Y-m-d')]))->toHaveCount(1)
        ->and(auditEntries(['von' => now()->subDays(5)->format('Y-m-d'), 'anmeldungen' => 1]))->toHaveCount(3);
});

// A name that is missing here shows up raw in the log.
it('has a plain-text label for every event AuditLogger::record is called with', function () {
    $missing = [];
    $unread = [];

    foreach (File::allFiles(app_path()) as $file) {
        $source = $file->getContents();

        preg_match_all('/AuditLogger::record(?:Throttled)?\(/', $source, $calls, PREG_OFFSET_CAPTURE);

        foreach ($calls[0] as [$match, $offset]) {
            $depth = 0;
            $argument = '';

            for ($i = $offset + strlen($match); $i < strlen($source); $i++) {
                $char = $source[$i];
                $depth += match ($char) {
                    '(' => 1,
                    ')' => -1,
                    default => 0,
                };

                if ($depth < 0 || ($char === ',' && $depth === 0)) {
                    break;
                }

                $argument .= $char;
            }

            preg_match_all("/'([a-z0-9_.]+)'/", $argument, $names);

            if ($names[1] === []) {
                $unread[] = $file->getRelativePathname();
            }

            foreach ($names[1] as $name) {
                if (! trans()->has("audit.{$name}")) {
                    $missing[] = $name;
                }
            }
        }
    }

    expect($unread)->toBe([])->and($missing)->toBe([]);
});

it('shows old and new value of a settings change', function () {
    $owner = staffMember(StaffRole::Admin);

    AuditLogger::record('studio_settings.updated', $owner, ['key' => 'retention_months', 'old' => 24, 'new' => 36]);
    AuditLogger::record('studio_settings.updated', $owner, ['keys' => ['payments_stripe_mode', 'payments_stripe_test_secret_key'], 'changes' => ['payments_stripe_mode' => ['test', 'live']]]);

    $this->actingAs($owner, 'staff');

    expect(array_column(auditEntries(), 'detail'))->toBe([
        ['Stripe-Modus: Test → Live', 'Stripe Testschlüssel (geheim)'],
        ['Aufbewahrung (Monate): 24 → 36'],
    ]);
});

it('leaves portal link events out unless asked for, and names a legal text instead of its id', function () {
    $owner = staffMember(StaffRole::Admin);
    $template = DocumentTemplate::factory()->create(['name' => 'Widerrufsbelehrung']);

    AuditLogger::record('portal.link_issued', null);
    AuditLogger::record('portal.link_consumed', null);
    AuditLogger::record('studio_settings.updated', $owner, [
        'key' => 'portal_legal_widerruf_family',
        'old' => null,
        'new' => $template->family_id,
    ]);

    $this->actingAs($owner, 'staff');
    $entries = auditEntries();

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['detail'])->toBe(['Widerruf: — → Widerrufsbelehrung'])
        ->and(auditEntries(['ereignis' => 'portal.link_issued']))->toHaveCount(1);
});

it('names the workflow and its version, and keeps the name of a deleted one', function () {
    $owner = staffMember(StaffRole::Admin);
    $workflow = WorkflowDefinition::create(['key' => 'anfrage', 'name' => 'Anfrage']);

    AuditLogger::record('workflow.restored', $owner, ['version' => 3, 'from' => 1, 'note' => 'context-marker'], $workflow->public_id);
    AuditLogger::record('workflow.published', $owner, ['version' => 2], $workflow->public_id);
    AuditLogger::record('workflow.deleted', $owner, ['name' => 'Alt'], 'gone');

    $this->actingAs($owner, 'staff');
    $entries = auditEntries();

    expect($entries[0]['target'])->toBe(['name' => 'Alt', 'href' => null])
        ->and($entries[1]['target'])->toBe(['name' => 'Anfrage', 'href' => "/workflows/{$workflow->public_id}"])
        ->and($entries[1]['detail'])->toBe(['Version 2'])
        ->and($entries[2]['detail'])->toBe(['Version 3', 'aus Version 1 wiederhergestellt'])
        ->and(json_encode($entries))->not->toContain('context-marker');
});

it('names the step and the direction of a workflow change without writing mail text', function () {
    $owner = staffMember(StaffRole::Admin);
    $workflow = WorkflowDefinition::create(['key' => 'anfrage', 'name' => 'Anfrage']);
    $graph = fn (bool $off) => ['schema_version' => 1, 'nodes' => [
        ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'mail'],
        ['id' => 'mail', 'type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Betreff-Marker', 'body' => 'Text-Marker', 'off' => $off], 'next' => 'end'],
        ['id' => 'end', 'type' => 'end', 'params' => []],
    ]];
    $workflow->versions()->create(['version' => 1, 'status' => 'draft', 'graph' => $graph(false)]);

    $this->actingAs($owner, 'staff')->put("/workflows/{$workflow->public_id}/entwurf", [
        'graph' => $graph(true),
        'expected_revision' => $workflow->versions()->first()->revision(),
    ])->assertSessionHasNoErrors();
    AuditLogger::record('workflow.mode_changed', $owner, ['old' => 'paused', 'new' => 'automatic'], $workflow->public_id);
    AuditLogger::record('workflow.mode_changed', $owner, ['old' => 'off', 'new' => 'draft'], $workflow->public_id);
    AuditLogger::record('studio_settings.updated', $owner, ['key' => 'care_mail_basis', 'old' => 'opt_out', 'new' => 'opt_in']);
    AuditLogger::record('workflow.draft_saved', $owner, [], $workflow->public_id);
    AuditLogger::record('studio_settings.updated', $owner, ['key' => 'care_mail_notice', 'old' => null, 'new' => 'Alter Hinweis-Marker']);
    app(UpdateStudioSetting::class)('care_mail_notice', 'Neuer Hinweis-Marker', $owner);

    $entries = auditEntries();

    expect($entries[0]['detail'])->toBe(['Widerspruchshinweis'])
        ->and($entries[1]['detail'])->toBe(['Widerspruchshinweis'])
        ->and($entries[2]['detail'])->toBe([])
        ->and($entries[3]['detail'])->toBe(['Pflege-Mails: Grundlage: Mit Widerspruchsrecht → Nur mit Einwilligung'])
        ->and($entries[4]['detail'])->toBe(['Aus → Aktiv (Entwurf)'])
        ->and($entries[5]['detail'])->toBe(['Pausiert → Aktiv (automatisch)'])
        ->and($entries[6]['detail'])->toBe(['Mail an Kunden (Schritt 2): an → aus'])
        ->and(json_encode($entries))->not->toContain('Marker')
        ->and(json_encode(AuditLog::where('event', '!=', 'studio_settings.updated')->pluck('context')))->not->toContain('Marker')
        ->and(json_encode(AuditLog::latest('id')->first()->context))->not->toContain('Marker');
});

it('names the old and new span of a changed wait and falls back for entries without one', function () {
    $owner = staffMember(StaffRole::Admin);
    $workflow = WorkflowDefinition::create(['key' => 'anfrage', 'name' => 'Anfrage']);
    $graph = fn (int $amount, string $unit) => ['schema_version' => 1, 'nodes' => [
        ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'warten'],
        ['id' => 'warten', 'type' => 'wait', 'params' => ['kind' => 'duration', 'amount' => $amount, 'unit' => $unit], 'next' => 'end'],
        ['id' => 'end', 'type' => 'end', 'params' => []],
    ]];
    $workflow->versions()->create(['version' => 1, 'status' => 'draft', 'graph' => $graph(1, 'days')]);

    $this->actingAs($owner, 'staff')->put("/workflows/{$workflow->public_id}/entwurf", [
        'graph' => $graph(2, 'weeks'),
        'expected_revision' => $workflow->versions()->first()->revision(),
    ])->assertSessionHasNoErrors();
    AuditLogger::record('workflow.draft_saved', $owner, ['steps' => [['id' => 'warten', 'kind' => 'wait', 'position' => 2, 'change' => 'changed']]], $workflow->public_id);

    $entries = auditEntries();

    expect($entries[0]['detail'])->toBe(['Warten (Schritt 2): geändert'])
        ->and($entries[1]['detail'])->toBe(['Warten (Schritt 2): 1 Tag → 2 Wochen']);
});

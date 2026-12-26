<?php

use App\Automation\Actions\SeedWorkflowTemplates;
use App\Automation\Actions\SimulateWorkflow;
use App\Automation\Data\WorkflowSimulationStep;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Support\WorkflowGraphCheck;
use App\Automation\Support\WorkflowTemplates;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Shoot;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Mail::fake();
    Queue::fake();
    StudioSettings::current()->forceFill(['timezone' => 'Europe/Berlin'])->save();
    StudioSettings::forgetCurrent();
});

function templateCase(): ClientCase
{
    $case = ClientCase::factory()->create();
    $case->attachContact(Contact::factory()->create(['name' => 'Lena Berg']), CaseContactRole::Primary);
    Shoot::factory()->for($case, 'case')->primary()->create(['date' => '2027-09-18']);
    $plan = PaymentPlan::factory()->for($case, 'case')->create(['total' => 100000]);
    invoiced(PaymentInstallment::factory()->create(['payment_plan_id' => $plan->id, 'due_on' => '2027-06-20']));

    return $case;
}

function simulateTemplate(string $key, ClientCase $case, string $start, array $events = []): array
{
    $templates = app(WorkflowTemplates::class);
    $simulation = app(SimulateWorkflow::class)($templates->graph($templates->find($key)), $case, $events, WorkflowMode::Draft, CarbonImmutable::parse($start, 'UTC'));

    return [$simulation->status, array_map(fn (WorkflowSimulationStep $step) => [$step->nodeId, $step->at->utc()->format('m-d H:i'), $step->result?->value], $simulation->steps)];
}

function zahlungenWithMailBody(Closure $body): WorkflowDefinition
{
    $templates = app(WorkflowTemplates::class);
    $template = $templates->find('zahlungen');
    $graph = $templates->graph($template);
    $mail = collect($graph['nodes'])->search(fn ($node) => data_get($node, 'params.channel') === 'mail');
    $graph['nodes'][$mail]['params']['body'] = $body($graph['nodes'][$mail]['params']['body']);
    $workflow = WorkflowDefinition::create(['key' => 'zahlungen', 'name' => $template['name'], 'mode' => WorkflowMode::Off, 'source_template_key' => 'zahlungen', 'source_template_version' => 0]);
    $workflow->versions()->create(['version' => 1, 'status' => WorkflowVersionStatus::Published, 'graph' => $graph, 'source_template_version' => 0, 'validated_at' => now(), 'published_at' => now()]);
    app(SeedWorkflowTemplates::class)();

    return $workflow;
}

it('seeds every standard workflow switched off and published, once', function () {
    expect(app(SeedWorkflowTemplates::class)())->toBe(18)
        ->and(app(SeedWorkflowTemplates::class)())->toBe(0);

    $definitions = WorkflowDefinition::with('published')->get();

    expect($definitions)->toHaveCount(18)
        ->and($definitions->pluck('mode')->unique()->all())->toBe([WorkflowMode::Off])
        ->and($definitions->every(fn (WorkflowDefinition $definition) => $definition->published?->version === 1
            && $definition->source_template_key === $definition->key
            && $definition->source_template_version === app(WorkflowTemplates::class)->find($definition->key)['version']))->toBeTrue();
});

// AURIC-189: the editor validates what PHP serializes, so an end node's {} must not come back as [].
it('serves every seeded graph in the shape of its file', function () {
    StudioSettings::current()->forceFill(['client_register' => 'informal'])->save();
    StudioSettings::forgetCurrent();
    app(SeedWorkflowTemplates::class)();

    foreach (glob(resource_path('workflows/*.json')) as $file) {
        $template = json_decode(file_get_contents($file));
        $graph = WorkflowDefinition::where('key', $template->key)->sole()->published->graph;

        expect(json_decode(json_encode($graph)))->toEqual($template->graph, $template->key);
    }
});

it('reads an end node stored as [] as {}', function () {
    $definition = WorkflowDefinition::create(['key' => 'alt', 'name' => 'Alt']);
    $version = $definition->versions()->create(['version' => 1, 'graph' => ['schema_version' => 1, 'nodes' => []]]);
    DB::table('workflow_versions')->where('id', $version->id)->update(['graph' => '{"schema_version":1,"nodes":[{"id":"ende","type":"end","params":[]}]}']);

    expect(json_encode($version->refresh()->graph['nodes'][0]))->toBe('{"id":"ende","type":"end","params":{}}');
});

it('passes the publish check in both registers', function (string $register) {
    StudioSettings::current()->forceFill(['client_register' => $register])->save();
    StudioSettings::forgetCurrent();
    $templates = app(WorkflowTemplates::class);

    foreach ($templates->all() as $template) {
        expect(app(WorkflowGraphCheck::class)->errors($templates->graph($template)))->toBe([], $template['key']);
    }
})->with(['informal', 'formal']);

it('writes the studio’s register into the seeded texts', function () {
    StudioSettings::current()->forceFill(['client_register' => 'formal'])->save();
    StudioSettings::forgetCurrent();

    app(SeedWorkflowTemplates::class)();

    $node = collect(WorkflowDefinition::where('key', 'anfrage')->sole()->published->graph['nodes'])->firstWhere('id', 'eingang');

    expect($node['params']['subject'])->toBe('Ihre Anfrage')
        ->and($node['params']['body'])->toStartWith('danke für Ihre Anfrage.');
});

it('seeds the workflows when onboarding completes', function () {
    StudioSettings::query()->update(['onboarding_completed_at' => null]);
    StudioSettings::forgetCurrent();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post('/einrichtung/studio/abschluss')->assertRedirect('/');

    expect(WorkflowDefinition::where('mode', WorkflowMode::Off)->count())->toBe(18);
});

it('offers a newer standard and resets the draft to it', function () {
    $workflow = zahlungenWithMailBody(fn (string $body) => $body.' Alt.');
    $owner = staffMember(StaffRole::Admin);
    $updated = fn () => $this->actingAs($owner, 'staff')->get('/workflows')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('workflows', fn ($workflows) => collect($workflows)->firstWhere('id', $workflow->public_id)['update'] !== null));

    $updated()->assertOk();
    $workflows = collect($updated()->inertiaProps('workflows'));
    $update = $workflows->firstWhere('id', $workflow->public_id)['update'];
    $templates = app(WorkflowTemplates::class);
    expect($workflows->whereNotNull('update')->count())->toBe(1)
        ->and(collect($update['standard']['nodes'])->pluck('id')->all())->toBe(array_column($templates->find('zahlungen')['graph']['nodes'], 'id'))
        ->and($update['draftVersion'])->toBeNull()
        ->and($update['nextVersion'])->toBe(2);

    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/zuruecksetzen", ['expected_revision' => $workflow->baseRevision()])->assertRedirect();

    $draft = $workflow->versions()->where('status', WorkflowVersionStatus::Draft)->sole();

    expect($draft->version)->toBe(2)
        ->and($draft->graph)->toEqual($templates->graph($templates->find('zahlungen')))
        ->and($draft->source_template_version)->toBe($templates->find('zahlungen')['version'])
        ->and($workflow->refresh()->source_template_version)->toBe(0);

    $offered = fn () => collect($this->actingAs($owner, 'staff')->get('/workflows')->inertiaProps('workflows'))->whereNotNull('update')->count();

    expect($offered())->toBe(1);

    $this->actingAs($owner, 'staff')->delete("/workflows/{$workflow->public_id}/entwurf", ['expected_revision' => $workflow->baseRevision()])->assertRedirect();

    expect($workflow->versions()->where('status', WorkflowVersionStatus::Draft)->exists())->toBeFalse()
        ->and($offered())->toBe(1);

    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/zuruecksetzen", ['expected_revision' => $workflow->baseRevision()])->assertRedirect();
    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/veroeffentlichen", ['mode' => 'draft', 'expected_revision' => $workflow->versions()->where('status', WorkflowVersionStatus::Draft)->sole()->revision()])->assertRedirect();

    expect($workflow->refresh()->source_template_version)->toBe($templates->find('zahlungen')['version'])
        ->and($offered())->toBe(0);
});

it('offers an update only when the copy differs by more than a typed greeting', function (Closure $body, bool $offered) {
    $workflow = zahlungenWithMailBody($body);

    expect(app(WorkflowTemplates::class)->update($workflow) !== null)->toBe($offered);
})->with([
    'greeting' => [fn (string $body) => "Hallo {Vorname},\n\n".$body, false],
    'greeting and text' => [fn (string $body) => "Hallo {Vorname},\n\n".$body.' Neu.', true],
]);

it('seeds the standard on an upgrade from v0.26.1 after onboarding', function () {
    Schema::dropColumns('workflow_versions', 'source_template_version');
    StudioSettings::current()->forceFill(['onboarding_completed_at' => now()])->save();

    // An upgrade from v0.26.1 runs these after 2026_12_20_110000, up to the first template seed.
    collect(app('migrator')->getMigrationFiles(database_path('migrations')))
        ->filter(fn ($path, $name) => $name > '2026_12_20_110000_add_submitted_at_to_form_instances' && $name <= '2026_12_20_120000_seed_workflow_templates')
        ->each(fn ($path) => (require $path)->up());
    (require database_path('migrations/2026_12_21_120000_add_source_template_version_to_workflow_versions.php'))->up();

    expect(WorkflowDefinition::count())->toBe(count(app(WorkflowTemplates::class)->all()))
        ->and(DB::table('workflow_versions')->whereNull('source_template_version')->exists())->toBeFalse();
});

it('repairs a definition bumped past its live version, once', function () {
    app(SeedWorkflowTemplates::class)();
    $workflow = WorkflowDefinition::where('key', 'zahlungen')->sole();
    $workflow->published->update(['source_template_version' => 0]);
    $workflow->update(['source_template_version' => 5]);
    $other = WorkflowDefinition::where('key', '!=', 'zahlungen')->first();
    $untouched = $other->source_template_version;
    $migration = require database_path('migrations/2026_12_21_150000_repair_workflow_source_template_version.php');

    $migration->up();

    expect($workflow->refresh()->source_template_version)->toBe(0)
        ->and($other->refresh()->source_template_version)->toBe($untouched);

    $migration->up();

    expect($workflow->refresh()->source_template_version)->toBe(0)
        ->and($workflow->versions()->count())->toBe(1);
});

it('keeps the version that was live before applying the standard', function () {
    app(SeedWorkflowTemplates::class)();
    $workflow = WorkflowDefinition::where('key', 'zahlungen')->sole();
    $workflow->update(['source_template_version' => 0]);
    $old = $workflow->published;

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/workflows/{$workflow->public_id}/standard-uebernehmen", ['expected_revision' => $workflow->baseRevision()])->assertRedirect();

    $templates = app(WorkflowTemplates::class);

    expect($old->refresh()->status)->toBe(WorkflowVersionStatus::Archived)
        ->and($workflow->refresh()->published->version)->toBe(2)
        ->and($workflow->published->source_template_version)->toBe($templates->find('zahlungen')['version']);
});

it('restores an archived version as the draft, live only once published, and offers the standard again', function () {
    $workflow = zahlungenWithMailBody(fn (string $body) => $body.' Alt.');
    $old = $workflow->published;
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/standard-uebernehmen", ['expected_revision' => $workflow->baseRevision()])->assertRedirect();
    $old->refresh()->update(['source_template_version' => 0]);
    $standard = $workflow->refresh()->published;

    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/versionen/1/wiederherstellen", ['expected_revision' => $workflow->baseRevision()])->assertSessionHasNoErrors();

    $draft = $workflow->versions()->where('status', WorkflowVersionStatus::Draft)->sole();

    expect($workflow->refresh()->published->is($standard))->toBeTrue()
        ->and($draft->version)->toBe(3)
        ->and($draft->graph)->toEqual($old->graph)
        ->and($draft->restored_from)->toBe(1)
        ->and($workflow->versions()->whereIn('status', [WorkflowVersionStatus::Published, WorkflowVersionStatus::Archived])->pluck('version')->sort()->values()->all())->toBe([1, 2])
        ->and(AuditLog::where('event', 'workflow.restored')->where('subject', $workflow->public_id)->count())->toBe(1);

    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/veroeffentlichen", ['mode' => 'draft', 'expected_revision' => $workflow->baseRevision()])->assertSessionHasNoErrors();

    $live = $workflow->refresh()->published;

    expect($live->version)->toBe(3)
        ->and($live->restored_from)->toBe(1)
        ->and($workflow->source_template_version)->toBe(0)
        ->and(collect($this->actingAs($owner, 'staff')->get('/workflows')->inertiaProps('workflows'))->firstWhere('id', $workflow->public_id)['update']['liveVersion'])->toBe(3);

    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/versionen/3/wiederherstellen", ['expected_revision' => $workflow->baseRevision()])->assertNotFound();
    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/versionen/9/wiederherstellen", ['expected_revision' => $workflow->baseRevision()])->assertNotFound();
});

it('keeps the whole history after applying the standard and restoring', function () {
    app(SeedWorkflowTemplates::class)();
    $workflow = WorkflowDefinition::where('key', 'zahlungen')->sole();
    $workflow->update(['source_template_version' => 0]);
    $owner = staffMember(StaffRole::Admin);
    $publish = fn () => $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/veroeffentlichen", ['mode' => 'draft', 'expected_revision' => $workflow->baseRevision()])->assertSessionHasNoErrors();

    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/standard-uebernehmen", ['expected_revision' => $workflow->baseRevision()])->assertRedirect();
    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/versionen/1/wiederherstellen", ['expected_revision' => $workflow->baseRevision()])->assertSessionHasNoErrors();
    $publish();
    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/versionen/2/wiederherstellen", ['expected_revision' => $workflow->baseRevision()])->assertSessionHasNoErrors();
    $publish();

    expect($workflow->versions()->orderBy('version')->pluck('version')->all())->toBe([1, 2, 3, 4])
        ->and($workflow->versions()->where('version', 4)->value('restored_from'))->toBe(2);

    $this->actingAs($owner, 'staff')->get("/workflows/{$workflow->public_id}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('versions.0.version', 4)
            ->where('versions.0.restoredFrom', 2)
            ->where('versions.3.restoredFrom', null));
});

it('offers the standard again after restoring a version from before the template column', function () {
    $workflow = zahlungenWithMailBody(fn (string $body) => $body.' Alt.');
    $owner = staffMember(StaffRole::Admin);
    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/standard-uebernehmen", ['expected_revision' => $workflow->baseRevision()])->assertRedirect();
    DB::table('workflow_versions')->where('workflow_definition_id', $workflow->id)->where('version', 1)->update(['source_template_version' => null]);
    expect($workflow->refresh()->source_template_version)->toBeGreaterThan(0);

    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/versionen/1/wiederherstellen", ['expected_revision' => $workflow->baseRevision()])->assertSessionHasNoErrors();
    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/veroeffentlichen", ['mode' => 'draft', 'expected_revision' => $workflow->baseRevision()])->assertSessionHasNoErrors();

    expect($workflow->refresh()->source_template_version)->toBe(0)
        ->and(collect($this->actingAs($owner, 'staff')->get('/workflows')->inertiaProps('workflows'))->firstWhere('id', $workflow->public_id)['update'])->not->toBeNull();
});

it('lets only the owner restore a version', function (StaffRole $role) {
    app(SeedWorkflowTemplates::class)();
    $workflow = WorkflowDefinition::where('key', 'zahlungen')->sole();
    $owner = staffMember(StaffRole::Admin);
    $this->actingAs($owner, 'staff')->post("/workflows/{$workflow->public_id}/standard-uebernehmen", ['expected_revision' => $workflow->baseRevision()])->assertRedirect();

    $this->actingAs(staffMember($role), 'staff')->post("/workflows/{$workflow->public_id}/versionen/1/wiederherstellen")->assertNotFound();

    expect($workflow->versions()->count())->toBe(2);
})->with([StaffRole::Manager, StaffRole::Contributor]);

it('duplicates a workflow switched off, with its versions', function () {
    app(SeedWorkflowTemplates::class)();
    $workflow = WorkflowDefinition::where('key', 'anfrage')->sole();
    $workflow->update(['mode' => WorkflowMode::Draft]);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/workflows/{$workflow->public_id}/duplizieren")->assertRedirect();

    $copy = WorkflowDefinition::where('name', 'Anfrage (Kopie)')->sole();

    expect($copy->mode)->toBe(WorkflowMode::Off)
        ->and($copy->key)->toStartWith('custom-')
        ->and($copy->source_template_key)->toBe('anfrage')
        ->and($copy->published->graph)->toEqual($workflow->published->graph);
});

it('lets only the owner duplicate or reset', function (StaffRole $role) {
    app(SeedWorkflowTemplates::class)();
    $workflow = WorkflowDefinition::where('key', 'anfrage')->sole();
    $staff = staffMember($role);

    $this->actingAs($staff, 'staff')->post("/workflows/{$workflow->public_id}/duplizieren")->assertNotFound();
    $this->actingAs($staff, 'staff')->post("/workflows/{$workflow->public_id}/zuruecksetzen")->assertNotFound();

    expect(WorkflowDefinition::count())->toBe(18)
        ->and($workflow->versions()->count())->toBe(1);
})->with([StaffRole::Manager, StaffRole::Contributor]);

it('plays every template through without failing', function (string $key) {
    [$status] = simulateTemplate($key, templateCase(), '2027-03-01 08:00');

    expect($status)->not->toBe(WorkflowRunStatus::Failed);
})->with(array_map(fn (string $file) => json_decode(file_get_contents($file), true)['key'], glob(__DIR__.'/../../../resources/workflows/*.json')));

// Berlin moves to summer time on 28 March 2027: 09:00 is 08:00 UTC before, 07:00 after.
it('runs the inquiry follow-ups on days 1, 4, 14 and 34', function () {
    [$status, $steps] = simulateTemplate('anfrage', templateCase(), '2027-03-01 08:00');

    expect($status)->toBe(WorkflowRunStatus::Done)->and($steps)->toBe([
        ['start', '03-01 08:00', null],
        ['datum', '03-01 08:00', null],
        ['kalender', '03-01 08:00', 'checked'],
        ['eingang', '03-01 08:00', 'draft'],
        ['antwort', '03-01 08:00', 'draft'],
        ['warten_1', '03-01 08:00', null],
        ['nachfrage_1', '03-02 08:00', 'draft'],
        ['warten_4', '03-02 08:00', null],
        ['datum_4', '03-05 08:00', null],
        ['nachfrage_4', '03-05 08:00', 'draft'],
        ['warten_14', '03-05 08:00', null],
        ['nachfrage_14', '03-15 08:00', 'draft'],
        ['warten_34', '03-15 08:00', null],
        ['nachfrage_34', '04-04 07:00', 'draft'],
        ['ende', '04-04 07:00', null],
    ]);
});

it('joins the short-notice branch into the same follow-ups', function () {
    StudioSettings::current()->forceFill(['short_notice_days' => 21])->save();
    StudioSettings::forgetCurrent();

    [$status, $steps] = simulateTemplate('anfrage', templateCase(), '2027-09-01 08:00');

    expect($status)->toBe(WorkflowRunStatus::Done)
        ->and(array_column($steps, 0))->toBe(['start', 'datum', 'kalender', 'eingang_kurz', 'antwort', 'warten_1', 'nachfrage_1', 'warten_4', 'datum_4', 'nachfrage_4', 'warten_14', 'nachfrage_14', 'warten_34', 'nachfrage_34', 'ende']);
});

it('asks about the wish date only when there is one', function () {
    $case = templateCase();
    $case->primaryShoot->update(['date' => null]);

    [$status, $steps] = simulateTemplate('anfrage', $case->refresh(), '2027-03-01 08:00');

    expect($status)->toBe(WorkflowRunStatus::Done)
        ->and(array_column($steps, 0))->toBe(['start', 'datum', 'termin_klaeren', 'eingang_offen', 'antwort', 'warten_1', 'nachfrage_1', 'warten_4', 'datum_4', 'warten_14', 'nachfrage_14', 'warten_34', 'nachfrage_34', 'ende']);
});

it('stops the inquiry follow-ups on a reply', function () {
    [$status, $steps] = simulateTemplate('anfrage', templateCase(), '2027-03-01 08:00', [['at' => '2027-03-03 12:00', 'event' => 'customer_replied']]);

    expect($status)->toBe(WorkflowRunStatus::Stopped)->and($steps)->toBe([
        ['start', '03-01 08:00', null],
        ['datum', '03-01 08:00', null],
        ['kalender', '03-01 08:00', 'checked'],
        ['eingang', '03-01 08:00', 'draft'],
        ['antwort', '03-01 08:00', 'draft'],
        ['warten_1', '03-01 08:00', null],
        ['nachfrage_1', '03-02 08:00', 'draft'],
        ['warten_4', '03-02 08:00', 'stopped'],
    ]);
});

it('runs the steps after the shoot up to the overdue gallery', function () {
    [$status, $steps] = simulateTemplate('nach-dem-shooting', templateCase(), '2027-05-10 16:00');

    expect($status)->toBe(WorkflowRunStatus::Done)->and($steps)->toBe([
        ['start', '05-10 16:00', null],
        ['tag_1', '05-10 16:00', null],
        ['danke', '05-11 07:00', 'draft'],
        ['tag_3', '05-11 07:00', null],
        ['vorschau', '05-13 07:00', 'draft'],
        ['vorschau_dienstleister', '05-13 07:00', 'draft'],
        ['woche_3', '05-13 07:00', null],
        ['galerie_21', '05-31 07:00', null],
        ['zwischenstand', '05-31 07:00', 'draft'],
        ['tag_39', '05-31 07:00', null],
        ['galerie_39', '06-18 07:00', null],
        ['fast_fertig', '06-18 07:00', 'draft'],
        ['woche_6', '06-18 07:00', null],
        ['galerie_42', '06-21 07:00', null],
        ['liefern', '06-21 07:00', 'draft'],
        ['geliefert', '06-21 07:00', null],
        ['ueberfaellig', '06-24 07:00', 'draft'],
        ['ende', '06-24 07:00', null],
    ]);
});

it('reminds of a rate, then escalates it when it stays open', function () {
    [$status, $steps] = simulateTemplate('zahlungen', templateCase(), '2027-06-01 10:00');

    expect($status)->toBe(WorkflowRunStatus::Done)->and($steps)->toBe([
        ['start', '06-01 10:00', null],
        ['vor_faelligkeit', '06-01 10:00', null],
        ['offen', '06-17 07:00', null],
        ['erinnerung', '06-17 07:00', 'draft'],
        ['bezahlt', '06-17 07:00', null],
        ['klaeren', '06-21 07:00', 'draft'],
        ['nach_aufgabe', '06-21 07:00', null],
        ['noch_offen', '06-24 07:00', null],
        ['ueberfaellig', '06-24 07:00', 'draft'],
        ['erinnert', '06-24 07:00', null],
    ]);
});

it('confirms a rate paid after the reminder', function () {
    [$status, $steps] = simulateTemplate('zahlungen', templateCase(), '2027-06-01 10:00', [['at' => '2027-06-18 15:00', 'event' => 'payment_received']]);

    expect($status)->toBe(WorkflowRunStatus::Done)->and($steps)->toBe([
        ['start', '06-01 10:00', null],
        ['vor_faelligkeit', '06-01 10:00', null],
        ['offen', '06-17 07:00', null],
        ['erinnerung', '06-17 07:00', 'draft'],
        ['bezahlt', '06-17 07:00', null],
        ['bestaetigung', '06-18 15:00', 'draft'],
        ['ende', '06-18 15:00', null],
    ]);
});

it('redirects the old settings addresses to the workflows', function () {
    $admin = staffMember(StaffRole::Admin);

    $this->actingAs($admin, 'staff')->get('/einstellungen/automationen')->assertRedirect('/workflows');
    $this->actingAs($admin, 'staff')->get('/einstellungen/workflows')->assertRedirect('/workflows');
    $this->actingAs($admin, 'staff')->get('/einstellungen/workflows/wf1')->assertRedirect('/workflows/wf1');
});

it('lists the workflows with the templates in their numbered order', function () {
    app(SeedWorkflowTemplates::class)();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->get('/workflows')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('workflows', function ($workflows) {
                $names = collect($workflows)->pluck('name');

                return $names->count() === 18 && $names->search('Anfrage') === 0 && $names->search('Angebot') < $names->search('Hochzeitstag');
            }));
});

it('opens the copy in the editor when duplicated from there', function () {
    app(SeedWorkflowTemplates::class)();
    $workflow = WorkflowDefinition::where('key', 'anfrage')->sole();

    $response = $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post("/workflows/{$workflow->public_id}/duplizieren", ['to_editor' => true]);

    $copy = WorkflowDefinition::where('name', 'Anfrage (Kopie)')->sole();

    $response->assertRedirect("/workflows/{$copy->public_id}");
});

/** Version 1 archived with a custom text, the standard live as version 2. */
function zahlungenAfterStandard(): WorkflowDefinition
{
    $workflow = zahlungenWithMailBody(fn (string $body) => $body.' Alt.');
    test()->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/workflows/{$workflow->public_id}/standard-uebernehmen", ['expected_revision' => $workflow->baseRevision()])->assertSessionHasNoErrors();

    return $workflow->refresh();
}

function zahlungenState(WorkflowDefinition $workflow): array
{
    return [
        $workflow->versions()->orderBy('version')->get(['version', 'status', 'graph', 'source_template_version', 'restored_from'])->toArray(),
        $workflow->fresh()->only(['mode', 'source_template_version']),
    ];
}

/** Saves a draft the way the editor does and returns the revision handed back to that tab. */
function zahlungenSave(WorkflowDefinition $workflow, string $text, ?string $expected): string
{
    $graph = $workflow->fresh()->published->graph;
    $mail = collect($graph['nodes'])->search(fn ($node) => data_get($node, 'params.channel') === 'mail');
    $graph['nodes'][$mail]['params']['body'] .= ' '.$text;
    $id = 'tab-'.$text;
    test()->put("/workflows/{$workflow->public_id}/entwurf", ['graph' => $graph, 'expected_revision' => $expected, 'save_id' => $id])->assertSessionHasNoErrors();

    return session('workflow_saves')[$id];
}

$actions = [
    'restore' => ['post', 'versionen/1/wiederherstellen'],
    'discard' => ['delete', 'entwurf'],
    'reset' => ['post', 'zuruecksetzen'],
    'apply' => ['post', 'standard-uebernehmen'],
];

it('refuses an action over a draft the tab does not know, however often it is sent', function (string $method, string $path) {
    $workflow = zahlungenAfterStandard();
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $stale = $workflow->baseRevision();
    zahlungenSave($workflow, 'Anderer Tab', $stale);
    $before = zahlungenState($workflow);

    foreach ([1, 2] as $click) {
        $this->{$method}("/workflows/{$workflow->public_id}/{$path}", ['expected_revision' => $stale])->assertSessionHasErrors('revision');
        expect(zahlungenState($workflow))->toEqual($before);
    }
    $this->{$method}("/workflows/{$workflow->public_id}/{$path}", [])->assertSessionHasErrors('expected_revision');
    expect(zahlungenState($workflow))->toEqual($before);
})->with($actions);

it('runs an action on the revision of the tab’s own second save without a reload', function (string $method, string $path) {
    $workflow = zahlungenAfterStandard();
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $base = zahlungenSave($workflow, 'Zweite', zahlungenSave($workflow, 'Erste', $workflow->baseRevision()));

    $this->{$method}("/workflows/{$workflow->public_id}/{$path}", ['expected_revision' => $base])->assertSessionHasNoErrors();

    $draft = $workflow->versions()->where('status', WorkflowVersionStatus::Draft)->first();
    match ($path) {
        'entwurf' => expect($draft)->toBeNull(),
        'standard-uebernehmen' => expect($draft)->toBeNull()->and($workflow->fresh()->published->version)->toBe(3),
        default => expect($draft->version)->toBe(3)->and($workflow->fresh()->published->version)->toBe(2),
    };
})->with($actions);

it('takes back a standard just applied: the version before goes live at once, nothing else', function () {
    $workflow = zahlungenAfterStandard();
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $old = $workflow->versions()->where('version', 1)->sole();

    $this->post("/workflows/{$workflow->public_id}/standard-zuruecknehmen/1", ['expected_revision' => $workflow->baseRevision()])->assertSessionHasNoErrors();

    $live = $workflow->refresh()->published;
    expect($live->version)->toBe(3)
        ->and($live->graph)->toEqual($old->graph)
        ->and($live->restored_from)->toBe(1)
        ->and($workflow->source_template_version)->toBe(0)
        ->and($workflow->versions()->where('status', WorkflowVersionStatus::Draft)->exists())->toBeFalse();
});

it('refuses to take back anything but the version right before the live one', function () {
    $workflow = zahlungenAfterStandard();
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $this->post("/workflows/{$workflow->public_id}/standard-uebernehmen", ['expected_revision' => $workflow->baseRevision()])->assertSessionHasNoErrors();
    $before = zahlungenState($workflow);

    $this->post("/workflows/{$workflow->public_id}/standard-zuruecknehmen/1", ['expected_revision' => $workflow->baseRevision()])->assertNotFound();
    $this->post("/workflows/{$workflow->public_id}/standard-zuruecknehmen/3", ['expected_revision' => $workflow->baseRevision()])->assertNotFound();

    expect(zahlungenState($workflow))->toEqual($before);
});

it('refuses to take back a standard over a draft, however often it is sent', function (bool $known) {
    $workflow = zahlungenAfterStandard();
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $stale = $workflow->baseRevision();
    $saved = zahlungenSave($workflow, 'Entwurf', $stale);
    $before = zahlungenState($workflow);

    foreach ([1, 2] as $click) {
        $this->post("/workflows/{$workflow->public_id}/standard-zuruecknehmen/1", ['expected_revision' => $known ? $saved : $stale])->assertSessionHasErrors('revision');
        expect(zahlungenState($workflow))->toEqual($before);
    }
    $this->post("/workflows/{$workflow->public_id}/standard-zuruecknehmen/1", [])->assertSessionHasErrors('expected_revision');
})->with(['draft from another tab' => false, 'draft started in this tab' => true]);

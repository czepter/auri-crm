<?php

use App\Automation\Actions\SeedWorkflowTemplates;
use App\Automation\Actions\SimulateWorkflow;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Support\WorkflowGraphCheck;
use App\Automation\Support\WorkflowTemplates;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Shoot;
use App\Models\StudioSettings;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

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

it('passes the publish check in both registers', function (string $register) {
    StudioSettings::current()->forceFill(['client_register' => $register])->save();
    StudioSettings::forgetCurrent();
    $templates = app(WorkflowTemplates::class);

    foreach ($templates->all() as $template) {
        expect(app(WorkflowGraphCheck::class)->errors($templates->graph($template)))->toBe([], $template['key']);
    }
})->with(['informal', 'formal']);

it('plays every template through without failing', function (string $key) {
    $templates = app(WorkflowTemplates::class);
    $simulation = app(SimulateWorkflow::class)($templates->graph($templates->find($key)), templateCase(), [], WorkflowMode::Draft, CarbonImmutable::parse('2027-03-01 08:00', 'UTC'));

    expect($simulation->status)->not->toBe(WorkflowRunStatus::Failed);
})->with(array_map(fn (string $file) => json_decode(file_get_contents($file), true)['key'], glob(__DIR__.'/../../../resources/workflows/*.json')));

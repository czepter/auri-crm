<?php

use App\Crm\Actions\CaptureInquiry;
use App\Crm\Data\CaptureInquiryData;
use App\Crm\Enums\CaptureChannel;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadSource;
use App\Crm\Enums\LeadStage;
use App\Crm\Enums\ProjectFieldType;
use App\Crm\Enums\ProjectType;
use App\Crm\Enums\ShootStatus;
use App\Crm\Events\LeadCaptured;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Crm\Models\ProjectField;
use App\Crm\Models\ProjectType as ProjectTypeModel;
use App\Crm\Models\Shoot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->staff = User::factory()->withMfa()->create();
});

function payload(array $overrides = []): array
{
    return array_merge([
        'contact_name' => 'Annika Steffens',
        'contact_email' => 'a.steffens@posteo.de',
        'contact_phone' => '0171 3948820',
        'people' => [['name' => 'Ruben Falk', 'email' => null, 'phone' => null]],
        'project_name' => 'Steffens & Falk — Hochzeit',
        'type' => ProjectType::Wedding->value,
        'source' => LeadSource::Referral->value,
        'captured_via' => CaptureChannel::Phone->value,
        'date' => '2026-06-14',
        'inquiry_text' => 'Wir heiraten am 14. Juni 2026 auf Gut Basthorst.',
    ], $overrides);
}

it('creates the full inquiry graph with primary contact, partner, lead and primary shoot', function () {
    $response = $this->actingAs($this->staff, 'staff')->post('/anfragen', payload());

    $project = ClientCase::sole();
    $response->assertRedirect("/anfragen/{$project->public_id}");
    $lead = Lead::sole();
    $shoot = Shoot::sole();

    expect($project->name)->toBe('Steffens & Falk — Hochzeit')
        ->and($project->type->key)->toBe(ProjectType::Wedding->value)
        ->and($project->portal_visible)->toBeFalse()
        ->and(Contact::count())->toBe(2)
        ->and($project->primaryContact()->name)->toBe('Annika Steffens')
        ->and($project->contacts()->wherePivot('role', CaseContactRole::Partner->value)->sole()->name)->toBe('Ruben Falk')
        ->and($lead->stage->key)->toBe(LeadStage::New->value)
        ->and($lead->captured_by_id)->toBe($this->staff->id)
        ->and($shoot->is_primary)->toBeTrue()
        ->and($shoot->status->key)->toBe(ShootStatus::Requested->value)
        ->and($shoot->date->format('Y-m-d'))->toBe('2026-06-14');
});

it('reuses existing primary and partner contacts and honours portal visibility override', function () {
    $existing = Contact::factory()->create([
        'name' => 'Annika Steffens',
        'email' => 'a.steffens@posteo.de',
        'portal_overrides' => ['portal_visible' => true],
    ]);
    $partner = Contact::factory()->create(['name' => 'Ruben Falk', 'email' => 'r.falk@example.test']);

    $this->actingAs($this->staff, 'staff')->post('/anfragen', payload([
        'contact_id' => $existing->public_id,
        'people' => [['name' => 'R. Falk', 'email' => 'r.falk@example.test', 'phone' => null]],
    ]))->assertSessionHasNoErrors();

    $project = ClientCase::sole();

    expect(Contact::count())->toBe(2)
        ->and($project->primaryContact()->id)->toBe($existing->id)
        ->and($project->contacts()->wherePivot('role', CaseContactRole::Partner->value)->sole()->id)->toBe($partner->id)
        ->and($project->portal_visible)->toBeTrue();
});

it('rolls the whole graph back if any part fails mid-transaction', function () {
    Event::listen(LeadCaptured::class, fn () => throw new RuntimeException('boom'));

    expect(fn () => app(CaptureInquiry::class)(
        CaptureInquiryData::from(payload()),
        $this->staff,
    ))->toThrow(RuntimeException::class);

    expect(ClientCase::count())->toBe(0)
        ->and(Contact::count())->toBe(0)
        ->and(Lead::count())->toBe(0)
        ->and(Shoot::count())->toBe(0);
});

it('rejects unauthenticated capture and creates nothing on validation failure', function () {
    $this->post('/anfragen', payload())->assertRedirect('/login');

    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['type' => 'not-a-type']))
        ->assertSessionHasErrors('type');

    expect(ClientCase::count())->toBe(0)
        ->and(Contact::count())->toBe(0);
});

it('keeps Sonstige detail and drops it when the enum changes', function () {
    $this->actingAs($this->staff, 'staff')->post('/anfragen', payload([
        'type' => ProjectType::Other->value,
        'type_other' => 'Tierfotografie',
        'source' => LeadSource::Other->value,
        'source_other' => 'Zeitungsartikel',
        'captured_via' => CaptureChannel::Other->value,
        'captured_via_other' => 'Brief',
    ]))->assertSessionHasNoErrors();

    $project = ClientCase::sole();
    $lead = Lead::sole();

    $project->update(['type' => ProjectType::Wedding]);
    $lead->update(['source' => LeadSource::Website]);

    expect($project->fresh()->type_other)->toBeNull()
        ->and($lead->fresh()->source_other)->toBeNull()
        ->and($lead->fresh()->captured_via_other)->toBe('Brief');
});

it('backdates capture, stage and shoot status, and refuses a future date', function () {
    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['captured_at' => '2026-05-02']))
        ->assertSessionHasNoErrors();

    expect(Lead::sole()->captured_at->toDateString())->toBe('2026-05-02')
        ->and(Lead::sole()->stage_entered_at->toDateString())->toBe('2026-05-02')
        ->and(Shoot::sole()->status_entered_at->toDateString())->toBe('2026-05-02');

    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['captured_at' => now()->addDay()->toDateString()]))
        ->assertSessionHasErrors('captured_at');
});

it('writes type custom fields captured with the inquiry', function () {
    $wedding = ProjectTypeModel::query()->where('key', ProjectType::Wedding->value)->sole();

    ProjectField::create([
        'project_type_id' => $wedding->id,
        'key' => 'gaeste',
        'label' => 'Gäste',
        'type' => ProjectFieldType::Number,
        'unit' => 'Personen',
        'sort_order' => 0,
    ]);

    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['fields' => ['gaeste' => 80]]))
        ->assertSessionHasNoErrors();

    expect(ClientCase::sole()->field_values)->toBe(['gaeste' => 80]);
});

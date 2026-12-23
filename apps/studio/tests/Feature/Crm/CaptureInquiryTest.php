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
use App\Models\AuditLog;
use App\Models\StudioClosure;
use App\Models\User;
use App\Reporting\Support\BookingFunnel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Inertia\Support\SessionKey;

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

it('creates the whole graph from one post', function () {
    $response = $this->actingAs($this->staff, 'staff')->post('/anfragen', payload());

    $project = ClientCase::sole();
    $response->assertRedirect("/anfragen/{$project->public_id}")->assertSessionHas('status', 'Anfrage angelegt');
    $lead = Lead::sole();
    $shoot = Shoot::sole();

    expect($project->name)->toBe('Steffens & Falk — Hochzeit')
        ->and($project->type->key)->toBe(ProjectType::Wedding->value)
        ->and($project->portal_visible)->toBeFalse()
        ->and($lead->stage->key)->toBe(LeadStage::New->value)
        ->and($lead->captured_by_id)->toBe($this->staff->id)
        ->and($lead->case_id)->toBe($project->id)
        ->and($shoot->is_primary)->toBeTrue()
        ->and($shoot->status->key)->toBe(ShootStatus::Requested->value)
        ->and($shoot->date->format('Y-m-d'))->toBe('2026-06-14');
});

it('returns to an empty form for the next inquiry, flashing the case it created', function () {
    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['next' => true]))
        ->assertRedirect('/anfragen/neu')
        ->assertSessionHas(SessionKey::FLASH_DATA, ['captured' => ClientCase::sole()->public_id]);
});

it('creates exactly one shoot, the primary one', function () {
    // Mockup 03 has no repeater: further shoots are added on the project
    // screen, which is what makes is_primary unambiguous at intake.
    $this->actingAs($this->staff, 'staff')->post('/anfragen', payload());

    expect(Shoot::count())->toBe(1);
});

it('creates the partner as a second contact with the partner role', function () {
    $this->actingAs($this->staff, 'staff')->post('/anfragen', payload());

    $project = ClientCase::sole();

    expect(Contact::count())->toBe(2)
        ->and($project->primaryContact()->name)->toBe('Annika Steffens')
        ->and($project->contacts()->wherePivot('role', CaseContactRole::Partner->value)->sole()->name)
        ->toBe('Ruben Falk');
});

it('reuses an existing contact rather than creating a second one', function () {
    $existing = Contact::factory()->create([
        'name' => 'Annika Steffens',
        'email' => 'a.steffens@posteo.de',
    ]);

    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['contact_id' => $existing->public_id]));

    expect(Contact::where('name', 'Annika Steffens')->count())->toBe(1)
        ->and(ClientCase::sole()->primaryContact()->id)->toBe($existing->id);
});

it('shows a new project in the portal when the contact says so', function () {
    $existing = Contact::factory()->create([
        'email' => 'a.steffens@posteo.de',
        'portal_overrides' => ['portal_visible' => true],
    ]);

    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['contact_id' => $existing->public_id]));

    expect(ClientCase::sole()->portal_visible)->toBeTrue();
});

it('saves without a partner', function () {
    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['people' => []]))
        ->assertSessionHasNoErrors();

    expect(Contact::count())->toBe(1);
});

it('saves without a date', function () {
    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['date' => null]))
        ->assertSessionHasNoErrors();

    expect(Shoot::sole()->date)->toBeNull();
});

it('saves without an email, because a contact without one is honest', function () {
    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['contact_email' => null]))
        ->assertSessionHasNoErrors();

    // Contact::sole() would not do here — the partner is a second contact.
    expect(ClientCase::sole()->primaryContact()->email)->toBeNull();
});

it('warns about a conflicting date but saves anyway', function () {
    $other = ClientCase::factory()->wedding()->create(['name' => 'Meier & Kowalski']);
    Lead::factory()->for($other, 'case')->create();
    Shoot::factory()->for($other, 'case')->primary()->on('2026-06-14')->create();

    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload())
        ->assertSessionHasNoErrors()
        ->assertSessionHasNoErrors();

    expect(ClientCase::count())->toBe(2)
        ->and(Shoot::where('date', '2026-06-14')->count())->toBe(2);
});

it('warns about a date inside a studio closure but saves anyway', function () {
    // T-09: it warns, never blocks — a closure conflict is informational
    // only, exactly like an existing-shoot conflict already is.
    StudioClosure::factory()->spanning('2026-06-01', '2026-06-30')->create(['label' => 'Weihnachtspause']);

    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['date' => '2026-06-14']))
        ->assertSessionHasNoErrors()
        ->assertSessionHasNoErrors();

    expect(ClientCase::count())->toBe(1)
        ->and(Shoot::where('date', '2026-06-14')->count())->toBe(1);
});

it('writes an audit row for the capture', function () {
    $this->actingAs($this->staff, 'staff')->post('/anfragen', payload());

    $row = AuditLog::where('event', 'lead.captured')->sole();

    expect($row->subject)->toBe(Lead::sole()->case->public_id)
        ->and($row->context['source'])->toBe('referral');
});

it('creates nothing when validation fails', function () {
    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['type' => 'not-a-type']))
        ->assertSessionHasErrors('type');

    expect(ClientCase::count())->toBe(0)
        ->and(Contact::count())->toBe(0);
});

it('rolls the whole graph back if any part fails mid-transaction', function () {
    // LeadCaptured fires inside the transaction, after every row is written —
    // the only cheap place to prove the rollback is real rather than proving
    // that validation runs first.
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

it('requires a contact name when no existing contact was chosen', function () {
    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['contact_name' => null, 'contact_id' => null]))
        ->assertSessionHasErrors('contact_name');
});

it('renders the capture page with its options and no integer ids', function () {
    $props = $this->actingAs($this->staff, 'staff')
        ->get('/anfragen/neu')
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['types'])->toHaveCount(3)
        ->and($props['sources'])->toHaveCount(5)
        ->and($props['channels'])->toHaveCount(4)
        // Die drei Vorschlagslisten hinter „Sonstige" und die Felder des Typs:
        // beide füllt das Formular ohne zweite Anfrage, beide fallen sonst
        // stumm leer aus.
        ->and($props['presets'])->toHaveKeys(['type', 'source', 'channel'])
        ->and($props['fieldsByType'])->toHaveKey(ProjectType::Wedding->value)
        ->and(integerIdPaths($props))->toBe([]);
});

it('prefills the main date from the url, nothing for a malformed one', function () {
    $this->actingAs($this->staff, 'staff');

    expect(props('/anfragen/neu?termin=2027-06-12')['date'])->toBe('2027-06-12')
        ->and(props('/anfragen/neu?termin=2027-13-45')['date'])->toBeNull();
});

it('rejects an unauthenticated capture', function () {
    $this->post('/anfragen', payload())->assertRedirect('/login');

    expect(ClientCase::count())->toBe(0);
});

it('records who referred a client when the source is a referral', function () {
    $referrer = Contact::factory()->create(['name' => 'Familie Osterhoff']);

    $project = app(CaptureInquiry::class)(new CaptureInquiryData(
        contact_id: null,
        contact_name: 'Steffens & Falk',
        contact_email: 'steffens@example.test',
        contact_phone: null,
        people: [],
        project_name: 'Steffens & Falk',
        type: ProjectType::Wedding->value,
        source: LeadSource::Referral,
        captured_via: CaptureChannel::Phone,
        date: null,
        inquiry_text: null,
        referred_by_contact_id: $referrer->public_id,
    ), $this->staff);

    expect($project->lead->referredBy->is($referrer))->toBeTrue();
});

it('leaves the referrer null when nobody recorded one', function () {
    // A referral whose referrer nobody wrote down is still a referral. A
    // required field would push whoever takes the call into inventing one.
    $project = app(CaptureInquiry::class)(new CaptureInquiryData(
        contact_id: null,
        contact_name: 'Ohne Vermittler',
        contact_email: 'ohne@example.test',
        contact_phone: null,
        people: [],
        project_name: 'Ohne Vermittler',
        type: ProjectType::Wedding->value,
        source: LeadSource::Referral,
        captured_via: CaptureChannel::Phone,
        date: null,
        inquiry_text: null,
        referred_by_contact_id: null,
    ), $this->staff);

    expect($project->lead->referredBy)->toBeNull();
});

// C-09 (#244): a partner used to arrive as a bare name and could never be
// reached. Every further person is a ProjectContact of their own, with their
// own mail and phone — which is also what gives them their own portal login.
it('captures every person on the inquiry with their own reach', function () {
    test()->actingAs(test()->staff, 'staff')
        ->post('/anfragen', payload([
            'people' => [
                ['name' => 'Tim Erdmann', 'email' => 't.erdmann@example.test', 'phone' => '0170 111'],
                ['name' => 'Mira Sundermann', 'email' => null, 'phone' => null],
            ],
        ]))
        ->assertRedirect();

    $partners = ClientCase::first()->contacts()
        ->wherePivot('role', CaseContactRole::Partner->value)
        ->get();

    expect($partners->pluck('name')->all())->toBe(['Tim Erdmann', 'Mira Sundermann'])
        ->and($partners->firstWhere('name', 'Tim Erdmann')->email)->toBe('t.erdmann@example.test')
        ->and($partners->firstWhere('name', 'Tim Erdmann')->phone)->toBe('0170 111');
});

it('reuses a partner already on file by email', function () {
    $partner = Contact::factory()->create(['name' => 'Ruben Falk', 'email' => 'r.falk@example.test']);

    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload([
            'people' => [['name' => 'R. Falk', 'email' => 'r.falk@example.test', 'phone' => null]],
        ]))
        ->assertSessionHasNoErrors();

    expect(Contact::where('email', 'r.falk@example.test')->count())->toBe(1)
        ->and(ClientCase::sole()->contacts()->wherePivot('role', CaseContactRole::Partner->value)->sole()->id)
        ->toBe($partner->id);
});

it('skips a person row left blank', function () {
    test()->actingAs(test()->staff, 'staff')
        ->post('/anfragen', payload(['people' => []]))
        ->assertRedirect();

    expect(ClientCase::first()->contacts)->toHaveCount(1);
});

// "Sonstige" alone is not a fact: the detail beside it is what the funnel
// splits on, and it must not survive a switch back to a named case.
it('keeps the detail behind Sonstige and drops it when the case changes', function () {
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

    expect($project->type_other)->toBe('Tierfotografie')
        ->and($lead->source_other)->toBe('Zeitungsartikel')
        ->and($lead->captured_via_other)->toBe('Brief')
        ->and($project->typeLabel())->toBe('Sonstige — Tierfotografie');

    $project->update(['type' => ProjectType::Wedding]);
    $lead->update(['source' => LeadSource::Website]);

    expect($project->fresh()->type_other)->toBeNull()
        ->and($lead->fresh()->source_other)->toBeNull()
        ->and($lead->fresh()->captured_via_other)->toBe('Brief');
});

it('backdates the capture to the day the inquiry actually arrived', function () {
    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['captured_at' => '2026-05-02']))
        ->assertSessionHasNoErrors();

    expect(Lead::sole()->captured_at->toDateString())->toBe('2026-05-02');
});

it('backdates the stage and the shoot status with the capture', function () {
    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['captured_at' => '2026-05-02']))
        ->assertSessionHasNoErrors();

    expect(Lead::sole()->stage_entered_at->toDateString())->toBe('2026-05-02')
        ->and(Shoot::sole()->status_entered_at->toDateString())->toBe('2026-05-02');
});

it('captures now when no date is given, and refuses a future one', function () {
    $this->actingAs($this->staff, 'staff')->post('/anfragen', payload());

    expect(Lead::sole()->captured_at->isToday())->toBeTrue();

    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['captured_at' => now()->addDay()->toDateString()]))
        ->assertSessionHasErrors('captured_at');
});

it('writes the type own fields captured with the inquiry', function () {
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

it('puts times and venue on the primary shoot the capture creates', function () {
    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload([
            'call_time' => '13:00',
            'end_time' => '22:30',
            'venue_name' => 'Gut Basthorst',
            'venue_city' => 'Basthorst',
        ]))
        ->assertSessionHasNoErrors();

    $shoot = Shoot::sole();

    expect($shoot->is_primary)->toBeTrue()
        ->and($shoot->date->format('Y-m-d'))->toBe('2026-06-14')
        ->and($shoot->call_time)->toStartWith('13:00')
        ->and($shoot->end_time)->toStartWith('22:30')
        ->and($shoot->venue_name)->toBe('Gut Basthorst')
        ->and($shoot->venue_city)->toBe('Basthorst');
});

it('accepts a shoot ending after midnight', function () {
    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['call_time' => '14:00', 'end_time' => '01:00']))
        ->assertSessionHasNoErrors()
        ->assertSessionHasNoErrors();

    expect(Shoot::sole()->end_time)->toStartWith('01:00');
});

it('captures without source and channel and counts it as unknown', function () {
    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload(['source' => null, 'captured_via' => null]))
        ->assertSessionHasNoErrors()
        ->assertSessionHasNoErrors();

    $lead = Lead::sole();

    expect($lead->source)->toBeNull()
        ->and($lead->captured_via)->toBeNull()
        ->and(BookingFunnel::bySource(now()->subDay(), now()->addDay()))
        ->toBe([['source' => 'unknown', 'label' => 'Unbekannt', 'captured' => 1, 'booked' => 0, 'revenue' => 0]]);
});

it('saves without times and venue', function () {
    $this->actingAs($this->staff, 'staff')
        ->post('/anfragen', payload())
        ->assertSessionHasNoErrors();

    $shoot = Shoot::sole();

    expect($shoot->call_time)->toBeNull()
        ->and($shoot->end_time)->toBeNull()
        ->and($shoot->venue_name)->toBeNull()
        ->and($shoot->venue_city)->toBeNull();
});

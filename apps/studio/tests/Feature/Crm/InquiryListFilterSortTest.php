<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadOutcome;
use App\Crm\Enums\LeadStage;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Enums\StaffRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->staff = staffMember(StaffRole::Admin);
});

function seededLead(string $name, LeadStage $stage, int $daysAgo, ?string $shootDate = null, bool $booked = false, ?LeadOutcome $closed = null): Lead
{
    $case = ClientCase::factory()->create(['name' => $name]);
    $contact = Contact::factory()->create(['name' => $name]);
    $case->attachContact($contact, CaseContactRole::Primary);

    if ($booked) {
        markBooked($case);
    }

    if ($closed !== null) {
        $case->forceFill(['closed_at' => now()->subDays(1), 'close_outcome' => $closed, 'close_reason' => 'Belegt'])->save();
    }

    $lead = Lead::factory()->for($case, 'case')->atStage($stage, daysAgo: $daysAgo)->create();

    if ($shootDate !== null) {
        Shoot::factory()->primary()->for($case, 'case')->on($shootDate)->create();
    }

    return $lead;
}

it('sorts inquiries by waiting time descending (oldest stage_entered_at first), not by shoot date', function () {
    $newest = seededLead('Nina Sturm', LeadStage::New, daysAgo: 1, shootDate: '2027-01-10');
    $oldest = seededLead('Charlotte & Paul', LeadStage::New, daysAgo: 10, shootDate: '2027-09-20');
    $middle = seededLead('Jasmin & Kolja', LeadStage::Contacted, daysAgo: 4, shootDate: null);

    $props = $this->actingAs($this->staff, 'staff')
        ->get('/anfragen')
        ->assertOk()
        ->viewData('page')['props'];

    $expectedIds = [
        $oldest->case->public_id,
        $middle->case->public_id,
        $newest->case->public_id,
    ];

    expect(collect($props['rows'])->pluck('id')->all())->toBe($expectedIds)
        ->and(collect($props['groups'][0]['rows'])->pluck('id')->all())->toBe($expectedIds)
        ->and(collect($props['queue'][0]['rows'])->pluck('id')->all())->toBe($expectedIds);
});

it('filters by tab (du_bist_dran, kunde_ist_dran, gebucht, alle), returns exact tabCounts, and hides closed and foreign-tenant leads', function () {
    $newLead = seededLead('Neu Alt', LeadStage::New, daysAgo: 8, shootDate: '2027-06-12');
    $contactedLead = seededLead('Kontaktiert', LeadStage::Contacted, daysAgo: 3, shootDate: '2027-07-01');
    $acceptedLead = seededLead('Angenommen', LeadStage::QuoteAccepted, daysAgo: 5, shootDate: '2027-07-15');
    $quoteSentLead = seededLead('Angebot raus', LeadStage::QuoteSent, daysAgo: 6, shootDate: '2027-08-01');
    $bookedLead = seededLead('Schon gebucht', LeadStage::Booked, daysAgo: 12, shootDate: '2027-09-01', booked: true);
    seededLead('Abgesagt', LeadStage::New, daysAgo: 20, closed: LeadOutcome::Declined);

    $foreign = seededLead('Fremder Mandant', LeadStage::New, daysAgo: 30, shootDate: '2027-05-01');
    DB::table('leads')->where('id', $foreign->id)->update(['tenant_id' => '00000000-0000-4000-8000-00000000dead']);
    DB::table('cases')->where('id', $foreign->case_id)->update(['tenant_id' => '00000000-0000-4000-8000-00000000dead']);

    $expectedCounts = [
        'du_bist_dran' => 3,
        'kunde_ist_dran' => 1,
        'gebucht' => 1,
        'alle' => 5,
    ];

    $action = $this->actingAs($this->staff, 'staff')->get('/anfragen?stand=du_bist_dran')->assertOk()->viewData('page')['props'];
    expect($action['tab'])->toBe('du_bist_dran')
        ->and($action['tabCounts'])->toBe($expectedCounts)
        ->and(collect($action['rows'])->pluck('id')->all())->toBe([
            $newLead->case->public_id,
            $acceptedLead->case->public_id,
            $contactedLead->case->public_id,
        ]);

    $waiting = $this->actingAs($this->staff, 'staff')->get('/anfragen?stand=kunde_ist_dran')->assertOk()->viewData('page')['props'];
    expect($waiting['tab'])->toBe('kunde_ist_dran')
        ->and(collect($waiting['rows'])->pluck('id')->all())->toBe([$quoteSentLead->case->public_id]);

    $booked = $this->actingAs($this->staff, 'staff')->get('/anfragen?stand=gebucht')->assertOk()->viewData('page')['props'];
    expect($booked['tab'])->toBe('gebucht')
        ->and(collect($booked['rows'])->pluck('id')->all())->toBe([$bookedLead->case->public_id]);

    $all = $this->actingAs($this->staff, 'staff')->get('/anfragen?stand=alle')->assertOk()->viewData('page')['props'];
    expect($all['tab'])->toBe('alle')
        ->and(collect($all['rows'])->pluck('id')->all())->toBe([
            $bookedLead->case->public_id,
            $newLead->case->public_id,
            $quoteSentLead->case->public_id,
            $acceptedLead->case->public_id,
            $contactedLead->case->public_id,
        ]);

    $fallback = $this->actingAs($this->staff, 'staff')->get('/anfragen?stand=unbekannt')->assertOk()->viewData('page')['props'];
    expect($fallback['tab'])->toBe('du_bist_dran')
        ->and($fallback['view'])->toBe('liste');

    $default = $this->actingAs($this->staff, 'staff')->get('/anfragen')->assertOk()->viewData('page')['props'];
    expect($default['view'])->toBe('liste');
});

it('N-2: scopes booked projects and open leads on /anfragen to visibleTo for Contributor', function () {
    $contributor = staffMember(StaffRole::Contributor);

    $crewedBooked = seededLead('Eigener gebuchter Auftrag', LeadStage::Booked, daysAgo: 5, shootDate: '2027-09-01', booked: true);
    $otherBooked = seededLead('Fremder gebuchter Auftrag', LeadStage::Booked, daysAgo: 8, shootDate: '2027-09-02', booked: true);
    $crewedOpenLead = seededLead('Eigene offene Anfrage', LeadStage::New, daysAgo: 3, shootDate: '2027-09-03');
    $otherOpenLead = seededLead('Fremde offene Anfrage', LeadStage::New, daysAgo: 4, shootDate: '2027-09-04');

    CrewAssignment::create([
        'shoot_id' => $crewedBooked->case->primaryShoot->id,
        'user_id' => $contributor->id,
    ]);
    CrewAssignment::create([
        'shoot_id' => $crewedOpenLead->case->primaryShoot->id,
        'user_id' => $contributor->id,
    ]);

    $bookedProps = $this->actingAs($contributor, 'staff')
        ->get('/anfragen?stand=gebucht')
        ->assertOk()
        ->viewData('page')['props'];

    expect($bookedProps['tabCounts']['gebucht'])->toBe(1)
        ->and($bookedProps['tabCounts']['alle'])->toBe(2)
        ->and(collect($bookedProps['rows'])->pluck('id')->all())->toBe([$crewedBooked->case->public_id]);

    $allProps = $this->actingAs($contributor, 'staff')
        ->get('/anfragen?stand=alle')
        ->assertOk()
        ->viewData('page')['props'];

    expect(collect($allProps['rows'])->pluck('id')->all())
        ->toContain($crewedBooked->case->public_id, $crewedOpenLead->case->public_id)
        ->not->toContain($otherBooked->case->public_id, $otherOpenLead->case->public_id);
});

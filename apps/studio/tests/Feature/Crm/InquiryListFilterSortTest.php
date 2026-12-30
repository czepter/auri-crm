<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadOutcome;
use App\Crm\Enums\LeadStage;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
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
    $middle = seededLead('Jasmin & Kolja', LeadStage::New, daysAgo: 4, shootDate: null);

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
        'du_bist_dran' => 2,
        'kunde_ist_dran' => 2,
        'gebucht' => 1,
        'alle' => 5,
    ];

    $action = $this->actingAs($this->staff, 'staff')->get('/anfragen?stand=du_bist_dran')->assertOk()->viewData('page')['props'];
    expect($action['tab'])->toBe('du_bist_dran')
        ->and($action['tabCounts'])->toBe($expectedCounts)
        ->and($action['waitingForReplyCount'])->toBe(1)
        ->and(collect($action['rows'])->pluck('id')->all())->toBe([
            $newLead->case->public_id,
            $acceptedLead->case->public_id,
        ]);

    $waiting = $this->actingAs($this->staff, 'staff')->get('/anfragen?stand=kunde_ist_dran')->assertOk()->viewData('page')['props'];
    expect($waiting['tab'])->toBe('kunde_ist_dran')
        ->and(collect($waiting['rows'])->pluck('id')->all())->toBe([
            $quoteSentLead->case->public_id,
            $contactedLead->case->public_id,
        ]);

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

it('T-F11: counts only studio-owes-reply inquiries as Wartet auf Antwort across KPI, list tabs, queue groups, and detail', function () {
    // 1. Fresh unanswered lead -> studio owes reply.
    $newLead = seededLead('Neu Offen', LeadStage::New, daysAgo: 5, shootDate: '2027-06-10');

    // 2. Contacted lead (studio replied, waiting on client) -> does NOT wait for studio reply.
    $answeredLead = seededLead('Schon Beantwortet', LeadStage::Contacted, daysAgo: 4, shootDate: '2027-06-11');
    $answeredThread = Thread::create(['case_id' => $answeredLead->case_id, 'subject' => 'Anfrage']);
    Message::forceCreate([
        'thread_id' => $answeredThread->id,
        'author_id' => $this->staff->id,
        'contact_id' => null,
        'body' => 'Hallo, der Termin ist frei.',
        'delivery_state' => 'sent',
    ]);

    // 3. Contacted lead where client wrote back -> studio owes reply again.
    $clientRepliedLead = seededLead('Kunde Schrieb Nach', LeadStage::Contacted, daysAgo: 3, shootDate: '2027-06-12');
    $repliedThread = Thread::create(['case_id' => $clientRepliedLead->case_id, 'subject' => 'Anfrage']);
    Message::forceCreate([
        'thread_id' => $repliedThread->id,
        'author_id' => $this->staff->id,
        'contact_id' => null,
        'body' => 'Erste Antwort',
        'delivery_state' => 'sent',
        'created_at' => now()->subHours(4),
    ]);
    Message::forceCreate([
        'thread_id' => $repliedThread->id,
        'author_id' => null,
        'contact_id' => $clientRepliedLead->case->contacts()->first()->id,
        'body' => 'Danke, wie sind die Preise?',
        'created_at' => now()->subHours(1),
    ]);

    // 4. QuoteSent (waiting on client) and QuoteAccepted (studio books, not reply).
    $quoteSentLead = seededLead('Angebot Raus', LeadStage::QuoteSent, daysAgo: 6, shootDate: '2027-06-13');
    $acceptedLead = seededLead('Angebot Angenommen', LeadStage::QuoteAccepted, daysAgo: 2, shootDate: '2027-06-14');

    $props = $this->actingAs($this->staff, 'staff')
        ->get('/anfragen?stand=du_bist_dran')
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['waitingForReplyCount'])->toBe(2)
        ->and($props['tabCounts'])->toBe([
            'du_bist_dran' => 3, // new + clientReplied + accepted
            'kunde_ist_dran' => 2, // answered + quoteSent
            'gebucht' => 0,
            'alle' => 5,
        ])
        ->and(collect($props['groups'])->firstWhere('key', 'unbeantwortet')['rows'])->toHaveCount(2)
        ->and(collect($props['groups'])->firstWhere('key', 'wartet')['rows'])->toHaveCount(1)
        ->and(collect(collect($props['queue'])->firstWhere('key', 'unbeantwortet')['rows'])->pluck('id')->all())
        ->toBe([$newLead->case->public_id, $clientRepliedLead->case->public_id]);

    $waitingTab = $this->actingAs($this->staff, 'staff')
        ->get('/anfragen?stand=kunde_ist_dran')
        ->assertOk()
        ->viewData('page')['props'];
    expect(collect($waitingTab['rows'])->pluck('id')->all())
        ->toBe([$quoteSentLead->case->public_id, $answeredLead->case->public_id]);

    // Detail agrees on waitingForReply
    $newDetail = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$newLead->case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $answeredDetail = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$answeredLead->case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $acceptedDetail = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$acceptedLead->case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($newDetail['lead']['waitingForReply'])->toBeTrue()
        ->and($answeredDetail['lead']['waitingForReply'])->toBeFalse()
        ->and($acceptedDetail['lead']['waitingForReply'])->toBeFalse();
});

it('M-02: aligns Wartet auf Antwort thread selection across list, KPI and detail, keeps failed partial deliveries unanswered, and sets followUp step for wartet leads', function () {
    // 1. Two threads created in the same second: older non-participant thread has staff reply,
    // newer active-participant thread has client reply -> both list/KPI and detail MUST agree (waitingForReply = true).
    $this->travelTo('2026-12-30 10:00:00');
    $twoThreadLead = seededLead('Zwei Threads', LeadStage::Contacted, daysAgo: 2, shootDate: '2027-07-01');
    $contact = $twoThreadLead->case->contacts()->first();

    $oldThread = Thread::create(['case_id' => $twoThreadLead->case_id, 'subject' => 'Alt']);
    Message::forceCreate([
        'thread_id' => $oldThread->id,
        'author_id' => $this->staff->id,
        'contact_id' => null,
        'body' => 'Alte Studio-Antwort',
        'delivery_state' => 'sent',
    ]);

    $activeThread = Thread::create(['case_id' => $twoThreadLead->case_id, 'subject' => 'Aktiv']);
    $activeThread->participants()->create(['contact_id' => $contact->id]);
    Message::forceCreate([
        'thread_id' => $activeThread->id,
        'author_id' => null,
        'contact_id' => $contact->id,
        'body' => 'Neue Kundenrückfrage',
    ]);

    // 2. Failed partial staff reply (delivery_state = 'failed') -> studio still owes completion (waitingForReply = true).
    $failedLead = seededLead('Teilversand Offen', LeadStage::Contacted, daysAgo: 3, shootDate: '2027-07-02');
    $failedThread = Thread::create(['case_id' => $failedLead->case_id, 'subject' => 'Teilversand']);
    $failedThread->participants()->create(['contact_id' => $failedLead->case->contacts()->first()->id]);
    Message::forceCreate([
        'thread_id' => $failedThread->id,
        'author_id' => $this->staff->id,
        'contact_id' => null,
        'body' => 'Antwort teilweise fehlgeschlagen',
        'delivery_state' => 'failed',
    ]);

    // 3. Answered lead (sent, with shoot date, no draft quote) -> wartet group, step = 'followUp' (never 'reply').
    $answeredLead = seededLead('Antwort Raus', LeadStage::Contacted, daysAgo: 1, shootDate: '2027-07-03');
    $answeredThread = Thread::create(['case_id' => $answeredLead->case_id, 'subject' => 'Beantwortet']);
    $answeredThread->participants()->create(['contact_id' => $answeredLead->case->contacts()->first()->id]);
    Message::forceCreate([
        'thread_id' => $answeredThread->id,
        'author_id' => $this->staff->id,
        'contact_id' => null,
        'body' => 'Alles geklärt',
        'delivery_state' => 'sent',
    ]);

    $board = $this->actingAs($this->staff, 'staff')
        ->get('/anfragen?stand=du_bist_dran')
        ->assertOk()
        ->viewData('page')['props'];

    $unansweredIds = collect(collect($board['groups'])->firstWhere('key', 'unbeantwortet')['rows'])->pluck('id')->all();
    $wartetQueue = collect(collect($board['queue'])->firstWhere('key', 'wartet')['rows']);

    expect($board['waitingForReplyCount'])->toBe(2)
        ->and($unansweredIds)->toContain($twoThreadLead->case->public_id, $failedLead->case->public_id)
        ->and($unansweredIds)->not->toContain($answeredLead->case->public_id)
        ->and($wartetQueue->firstWhere('id', $answeredLead->case->public_id)['step'])->toBe('followUp');

    $twoThreadDetail = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$twoThreadLead->case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $failedDetail = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$failedLead->case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $answeredDetail = $this->actingAs($this->staff, 'staff')
        ->get("/anfragen/{$answeredLead->case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($twoThreadDetail['lead']['waitingForReply'])->toBeTrue()
        ->and($failedDetail['lead']['waitingForReply'])->toBeTrue()
        ->and($answeredDetail['lead']['waitingForReply'])->toBeFalse();
});

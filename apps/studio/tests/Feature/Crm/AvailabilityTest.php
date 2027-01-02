<?php

use App\Crm\Actions\AdvanceShootStatus;
use App\Crm\Actions\CheckDateAvailability;
use App\Crm\Enums\LeadOutcome;
use App\Crm\Enums\ShootStatus;
use App\Crm\Models\ClientCase;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Enums\StaffRole;
use App\Models\Absence;
use App\Models\StudioClosure;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function bookedOn(string $date, string $name = 'Meier & Kowalski'): ClientCase
{
    $project = ClientCase::factory()->wedding()->create(['name' => $name]);
    Lead::factory()->for($project, 'case')->create();
    Shoot::factory()->for($project, 'case')->primary()->on($date)->create([
        'venue_name' => 'Gut Basthorst',
        'venue_city' => 'Basthorst',
    ]);

    return $project;
}

it('reports shoot, closure and absence conflicts on a colliding date and nothing outside', function () {
    bookedOn('2026-12-26');
    StudioClosure::factory()->spanning('2026-12-24', '2026-12-31')->create(['label' => 'Weihnachtspause']);
    Absence::factory()->for(User::factory()->create(['name' => 'Nina Sturm']))
        ->spanning('2026-12-24', '2026-12-31')
        ->create(['category' => 'holiday']);

    $conflicts = app(CheckDateAvailability::class)->forDate('2026-12-26');
    $sources = collect($conflicts)->pluck('source')->sort()->values()->all();

    expect($sources)->toBe(['absence', 'closure', 'shoot'])
        ->and(app(CheckDateAvailability::class)->forDate('2026-12-23'))->toBe([])
        ->and(app(CheckDateAvailability::class)->forDate(null))->toBe([]);
});

it('ignores lost leads, cancelled shoots and the project being checked', function () {
    $lost = bookedOn('2026-06-14');
    $lost->forceFill(['closed_at' => now(), 'close_reason' => 'Budget', 'close_outcome' => LeadOutcome::Lost])->save();

    $cancelled = bookedOn('2026-06-15');
    app(AdvanceShootStatus::class)->cancel($cancelled->shoots()->sole(), 'Verschoben');

    $self = bookedOn('2026-06-16');

    expect(app(CheckDateAvailability::class)->forDate('2026-06-14'))->toBe([])
        ->and(app(CheckDateAvailability::class)->forDate('2026-06-15'))->toBe([])
        ->and(app(CheckDateAvailability::class)->forDate('2026-06-16', $self))->toBe([]);
});

it('resolves multiple dates in a fixed number of queries', function () {
    bookedOn('2026-06-14');
    bookedOn('2026-08-22', 'Vehse & Rieck');
    StudioClosure::factory()->spanning('2026-12-24', '2026-12-31')->create();
    stage(ShootStatus::Booked);

    DB::enableQueryLog();
    $result = app(CheckDateAvailability::class)->forDates([
        '2026-06-14', '2026-08-22', '2026-09-05', '2026-12-26',
    ]);
    $queries = DB::getRawQueryLog();
    DB::disableQueryLog();

    expect($queries)->toHaveCount(5)
        ->and($result['2026-06-14'])->toHaveCount(1)
        ->and($result['2026-12-26'])->toHaveCount(1)
        ->and($result)->not->toHaveKey('2026-09-05');
});

it('serves availability to signed-in staff and rejects unauthenticated requests', function () {
    bookedOn('2026-06-14');

    $this->get('/verfuegbarkeit?datum=2026-06-14')->assertRedirect('/login');

    $this->actingAs(User::factory()->withMfa()->create(), 'staff')
        ->getJson('/verfuegbarkeit?datum=2026-06-14')
        ->assertOk()
        ->assertJsonCount(1, 'conflicts')
        ->assertJsonPath('conflicts.0.projectName', 'Meier & Kowalski');
});

it('N-03: hides foreign booked projects and inquiries on /verfuegbarkeit for Contributor', function () {
    $contributor = staffMember(StaffRole::Contributor);

    $foreignBooked = bookedOn('2026-06-14', 'Fremde Hochzeit');
    markBooked($foreignBooked);
    bookedOn('2026-06-14', 'Fremde Anfrage');

    $ownCase = bookedOn('2026-06-14', 'Eigenes Shooting');
    CrewAssignment::create([
        'shoot_id' => $ownCase->shoots()->sole()->id,
        'user_id' => $contributor->id,
    ]);

    $response = $this->actingAs($contributor, 'staff')
        ->getJson('/verfuegbarkeit?datum=2026-06-14')
        ->assertOk();

    $names = collect($response->json('conflicts'))->pluck('projectName')->filter()->values()->all();
    expect($names)->toBe(['Eigenes Shooting'])
        ->not->toContain('Fremde Hochzeit')
        ->not->toContain('Fremde Anfrage');
});

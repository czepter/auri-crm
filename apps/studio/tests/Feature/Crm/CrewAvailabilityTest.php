<?php

use App\Crm\Actions\CrewAvailability;
use App\Crm\Data\CrewCandidateData;
use App\Crm\Models\ClientCase;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\ExternalBusyRange;
use App\Crm\Models\Shoot;
use App\Enums\StaffRole;
use App\Models\Absence;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @param  list<CrewCandidateData>  $candidates */
function candidate(array $candidates, User $user): CrewCandidateData
{
    return collect($candidates)->firstOrFail(fn (CrewCandidateData $one) => $one->id === $user->public_id);
}

it('answers free, absent or busy for every candidate on the shooting day', function () {
    $free = User::factory()->withMfa()->create(['role' => StaffRole::Manager, 'name' => 'Ada Frei']);
    $away = User::factory()->withMfa()->create(['role' => StaffRole::Contributor, 'name' => 'Nina Sturm']);
    $busy = User::factory()->withMfa()->create(['role' => StaffRole::Contributor, 'name' => 'Tom Boll']);

    Absence::factory()->for($away)->spanning('2026-09-01', '2026-09-07')->create(['category' => 'holiday']);

    $project = ClientCase::factory()->create();
    $shoot = Shoot::factory()->for($project, 'case')->on('2026-09-03')->create();

    $other = ClientCase::factory()->create(['name' => 'Sommer & Winter']);
    $otherShoot = Shoot::factory()->for($other, 'case')->on('2026-09-03')->create();
    CrewAssignment::factory()->for($otherShoot)->for($busy)->create();

    $candidates = app(CrewAvailability::class)->forCase($project)[$shoot->public_id];

    expect(candidate($candidates, $free)->status)->toBe('free')
        ->and(candidate($candidates, $free)->note)->toBeNull()
        ->and(candidate($candidates, $away)->status)->toBe('absent')
        ->and(candidate($candidates, $away)->note)->toBe('Urlaub')
        ->and(candidate($candidates, $busy)->status)->toBe('busy')
        ->and(candidate($candidates, $busy)->note)->toBe('Sommer & Winter');
});

it('does not call somebody busy for the very shoot they are being picked for', function () {
    $tom = staffMember(StaffRole::Contributor);

    $project = ClientCase::factory()->create();
    $shoot = Shoot::factory()->for($project, 'case')->on('2026-09-03')->create();
    CrewAssignment::factory()->for($shoot)->for($tom)->create();

    $candidates = app(CrewAvailability::class)->forCase($project)[$shoot->public_id];

    expect(candidate($candidates, $tom)->status)->toBe('free');
});

it('leaves everybody free on a shoot that has no date yet', function () {
    $nina = staffMember(StaffRole::Contributor);
    Absence::factory()->for($nina)->spanning('2026-09-01', '2026-09-07')->create();

    $project = ClientCase::factory()->create();
    $shoot = Shoot::factory()->for($project, 'case')->create(['date' => null]);

    $candidates = app(CrewAvailability::class)->forCase($project)[$shoot->public_id];

    expect(candidate($candidates, $nina)->status)->toBe('free');
});

it('answers calendar for a day read from the external calendar, and lets an absence win', function () {
    $booked = staffMember(StaffRole::Contributor);
    $away = staffMember(StaffRole::Contributor);

    ExternalBusyRange::query()->create(['user_id' => $booked->id, 'starts_on' => '2026-09-03', 'ends_on' => '2026-09-03']);
    ExternalBusyRange::query()->create(['user_id' => $away->id, 'starts_on' => '2026-09-03', 'ends_on' => '2026-09-03']);
    Absence::factory()->for($away)->spanning('2026-09-03', '2026-09-03')->create();

    $project = ClientCase::factory()->create();
    $day = Shoot::factory()->for($project, 'case')->on('2026-09-03')->create();
    $next = Shoot::factory()->for($project, 'case')->on('2026-09-04')->create();

    $candidates = app(CrewAvailability::class)->forCase($project);

    expect(candidate($candidates[$day->public_id], $booked)->status)->toBe('calendar')
        ->and(candidate($candidates[$day->public_id], $booked)->note)->toBeNull()
        ->and(candidate($candidates[$next->public_id], $booked)->status)->toBe('free')
        ->and(candidate($candidates[$day->public_id], $away)->status)->toBe('absent');
});

<?php

use App\Crm\Models\ClientCase;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\ProjectType;
use App\Crm\Models\Shoot;
use App\Models\Absence;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('serves only assigned shoots with UTC times, all-day fallback and midnight rollover', function () {
    ProjectType::query()->where('key', 'wedding')->update(['duration_minutes' => 480]);
    $mine = User::factory()->create(['name' => 'Nina Sturm']);
    $theirs = User::factory()->create();
    $project = ClientCase::factory()->wedding()->create(['name' => 'Meier & Kowalski']);

    $timed = Shoot::factory()->for($project, 'case')->on('2026-06-14')->create(['label' => 'Hochzeitstag', 'call_time' => '09:00', 'end_time' => null, 'venue_name' => 'Gut Basthorst']);
    $allDay = Shoot::factory()->on('2026-07-05')->create(['label' => 'Ganztag', 'call_time' => null]);
    $midnight = Shoot::factory()->on('2026-06-15')->create(['label' => 'Party', 'call_time' => '21:00', 'end_time' => '02:00']);
    $other = Shoot::factory()->on('2026-06-20')->create(['label' => 'Fremd']);

    foreach ([$timed, $allDay, $midnight] as $shoot) {
        CrewAssignment::factory()->for($shoot)->for($mine)->create();
    }
    CrewAssignment::factory()->for($other)->for($theirs)->create();

    $body = $this->get("/kalender/{$mine->calendarToken()}/shootings.ics")->assertOk()->getContent();

    expect($body)->toStartWith("BEGIN:VCALENDAR\r\n")
        ->toContain('DTSTART:20260614T070000Z')
        ->toContain('DTEND:20260614T150000Z')
        ->toContain('SUMMARY:Hochzeitstag · Meier & Kowalski')
        ->toContain('DTSTART;VALUE=DATE:20260705')
        ->toContain('DTEND:20260616T000000Z')
        ->not->toContain('Fremd');
});

it('rejects unknown and revoked tokens, mints lazily and never serialises the token', function () {
    $user = User::factory()->create();
    expect($user->calendar_token)->toBeNull();

    $old = $user->calendarToken();
    expect($user->fresh()->toArray())->not->toHaveKey('calendar_token');

    $this->get('/kalender/'.str_repeat('a', 64).'/shootings.ics')->assertNotFound();

    $user->regenerateCalendarToken();
    $this->get("/kalender/{$old}/shootings.ics")->assertNotFound();
    $this->get("/kalender/{$user->fresh()->calendarToken()}/shootings.ics")->assertOk();
});

it('never lets an absence category or date reach this feed, even for the person it belongs to', function () {
    $user = User::factory()->create(['name' => 'Nina Sturm']);
    $shoot = Shoot::factory()->on('2026-09-03')->create();
    CrewAssignment::factory()->for($shoot)->for($user)->create();
    Absence::factory()->for($user)->spanning('2026-09-01', '2026-09-07')->create(['category' => 'holiday']);

    $body = $this->get("/kalender/{$user->calendarToken()}/shootings.ics")->getContent();

    expect($body)->not->toContain('holiday')
        ->not->toContain('Urlaub')
        ->not->toContain('2026-09-01')
        ->not->toContain('2026-09-07');
});

it('carries every dated shoot when the studio has only one person', function () {
    $owner = User::factory()->create();
    Shoot::factory()->on('2026-06-14')->create(['label' => 'Unbesetzt']);

    expect($this->get("/kalender/{$owner->calendarToken()}/shootings.ics")->getContent())
        ->toContain('Unbesetzt');
});

<?php

use App\Crm\Data\ShootData;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\Shoot;
use App\Crm\Models\TimelineEntry;
use App\Crm\Support\CrewDayLink;
use App\Models\User;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => useSurface(Surface::PORTAL));

function dayShoot(array $attributes = []): Shoot
{
    $case = ClientCase::factory()->booked()->create(['portal_visible' => true]);

    return Shoot::factory()->for($case, 'case')->on('2027-06-21')->create($attributes);
}

function dayClient(Shoot $shoot): Contact
{
    $contact = Contact::factory()->create();
    $shoot->case->attachContact($contact, CaseContactRole::Primary);

    return $contact;
}

function dayPath(string $url): string
{
    return parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
}

it('shows the client their shoot day', function () {
    $shoot = dayShoot(['venue_name' => 'Gut Sarnow', 'latitude' => 52.52, 'longitude' => 13.405]);
    TimelineEntry::factory()->for($shoot)->create(['title' => 'Trauung', 'note' => 'Ringe']);
    CrewAssignment::factory()->for($shoot)->for(User::factory()->create(['name' => 'Jana Roth', 'phone' => '+49 170 1']))->create();

    $this->actingAs(dayClient($shoot), 'portal');

    $day = props("/projekte/{$shoot->case->public_id}/tag/{$shoot->public_id}")['day'];

    expect($day['sunset'])->toBe('21:33')
        ->and($day['venue'])->toBe('Gut Sarnow')
        ->and($day['timeline'][0]['title'])->toBe('Trauung')
        ->and($day['timeline'][0])->not->toHaveKey('note')
        ->and($day['crew'])->toBe([['name' => 'Jana Roth', 'phone' => '+49 170 1']]);
});

it('leaves sunset out without coordinates', function () {
    $shoot = dayShoot();
    $this->actingAs(dayClient($shoot), 'portal');

    expect(props("/projekte/{$shoot->case->public_id}/tag/{$shoot->public_id}")['day']['sunset'])->toBeNull();
});

it("never opens another project's shoot day", function () {
    $own = dayShoot();
    $other = dayShoot();
    $this->actingAs(dayClient($own), 'portal');

    $this->get("/projekte/{$other->case->public_id}/tag/{$other->public_id}")->assertNotFound();
    $this->get("/projekte/{$own->case->public_id}/tag/{$other->public_id}")->assertNotFound();
});

it('opens the day to crew through the signed link alone', function () {
    $assignment = CrewAssignment::factory()->for(dayShoot())->create();
    TimelineEntry::factory()->for($assignment->shoot)->create(['note' => 'Ringe']);
    $path = dayPath(CrewDayLink::for($assignment));

    expect(props($path)['back'])->toBeNull()
        ->and(props($path)['day']['timeline'][0]['note'])->toBe('Ringe');

    $this->get(strtok($path, '?'))->assertForbidden();
    $this->get($path.'0')->assertForbidden();

    $this->travelTo('2027-06-23 00:30');
    $this->get($path)->assertForbidden();
});

it('closes the crew link once the person is taken off the shoot', function () {
    $assignment = CrewAssignment::factory()->for(dayShoot())->create();
    $path = dayPath(CrewDayLink::for($assignment));
    $assignment->delete();

    $this->get($path)->assertNotFound();
});

it('hands the shoot screen one working link per crew member', function () {
    $assignment = CrewAssignment::factory()->for(dayShoot())->create();
    useSurface(Surface::ADMIN);

    $link = ShootData::fromShoot($assignment->shoot->fresh())->dayLinks[$assignment->public_id];

    expect($link)->toStartWith(config('portal.url').'/tagesplan/');

    useSurface(Surface::PORTAL);
    $this->get(dayPath($link))->assertOk();
});

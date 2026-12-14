<?php

use App\Crm\Actions\CheckDateAvailability;
use App\Crm\Models\ExternalBusyRange;
use App\Crm\Support\IcsBusyRanges;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

// A literal public address, so no test depends on DNS.
const ICS_URL = 'https://93.184.216.34/private.ics';

beforeEach(fn () => $this->travelTo('2027-01-04 09:00:00'));

function fakeCalendar(): void
{
    Http::fake([ICS_URL => Http::response(file_get_contents(base_path('tests/Fixtures/allday.ics')))]);
}

it('turns an all-day event into a conflict on that date and none on the next', function () {
    fakeCalendar();
    $user = staffMember();
    $user->forceFill(['external_calendar_url' => ICS_URL])->save();

    $this->artisan('calendar:sync-external')->assertSuccessful();

    $conflicts = app(CheckDateAvailability::class)->forDate('2027-06-14');

    expect($conflicts)->toHaveCount(1)
        ->and($conflicts[0]->source)->toBe('absence')
        ->and($conflicts[0]->personId)->toBe($user->public_id)
        ->and($conflicts[0]->label)->toBe("{$user->name} · Kalender")
        ->and(app(CheckDateAvailability::class)->forDate('2027-06-15'))->toBe([]);
});

it('reads timed events in studio time and leaves free and cancelled ones out', function () {
    $event = fn (string ...$lines) => implode("\r\n", ['BEGIN:VEVENT', ...$lines, 'END:VEVENT']);

    $ranges = IcsBusyRanges::parse(implode("\r\n", [
        $event('DTSTART:20270614T223000Z', 'DTEND:20270614T233000Z'),
        $event('DTSTART;TZID=Europe/Berlin:20270620T200000', 'DTEND;TZID=Europe/Berlin:20270621T000000'),
        $event('DTSTART;TZID="W. Europe Standard Time":20270625T100000', 'DURATION:P1DT2H'),
        $event('DTSTART;VALUE=DATE:20270701', 'TRANSP:TRANSPARENT'),
        $event('DTSTART;VALUE=DATE:20270702', 'STATUS:CANCELLED'),
    ]), 'Europe/Berlin');

    expect($ranges)->toBe([
        ['starts_on' => '2027-06-15', 'ends_on' => '2027-06-15'],
        ['starts_on' => '2027-06-20', 'ends_on' => '2027-06-20'],
        ['starts_on' => '2027-06-25', 'ends_on' => '2027-06-26'],
    ]);
});

it('saves the address from the profile and drops the dates when it is removed', function () {
    fakeCalendar();
    $user = staffMember();

    $this->actingAs($user, 'staff')
        ->put('/kalender/extern', ['url' => 'webcal://93.184.216.34/private.ics'])
        ->assertSessionHasNoErrors();

    expect($user->refresh()->external_calendar_url)->toBe(ICS_URL)
        ->and(ExternalBusyRange::query()->count())->toBe(1);

    $this->put('/kalender/extern', ['url' => ''])->assertSessionHasNoErrors();

    expect($user->refresh()->external_calendar_url)->toBeNull()
        ->and(ExternalBusyRange::query()->count())->toBe(0);
});

it('refuses an address inside the network', function (string $url) {
    Http::fake();
    $user = staffMember();

    $this->actingAs($user, 'staff')
        ->put('/kalender/extern', ['url' => $url])
        ->assertSessionHasErrors('url');

    Http::assertNothingSent();
    expect($user->refresh()->external_calendar_url)->toBeNull();
})->with([
    'http://127.0.0.1/a.ics',
    'http://localhost/a.ics',
    'http://2130706433/a.ics',
    'http://10.0.0.8/a.ics',
    'http://100.64.0.1/a.ics',
    'http://169.254.169.254/latest',
    'http://[::1]/a.ics',
    'http://[::ffff:127.0.0.1]/a.ics',
    'ftp://93.184.216.34/a.ics',
]);

it('keeps the last dates when the calendar stops answering', function () {
    Http::fakeSequence()
        ->push(file_get_contents(base_path('tests/Fixtures/allday.ics')))
        ->push('gone', 404);
    $user = staffMember();
    $user->forceFill(['external_calendar_url' => ICS_URL])->save();

    $this->artisan('calendar:sync-external')->assertSuccessful();
    $this->artisan('calendar:sync-external')->assertSuccessful();

    expect(ExternalBusyRange::query()->count())->toBe(1);
});

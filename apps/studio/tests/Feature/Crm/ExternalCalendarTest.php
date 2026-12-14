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

function fakeCalendar(string $fixture = 'allday'): void
{
    Http::fake([ICS_URL => Http::response(file_get_contents(base_path("tests/Fixtures/{$fixture}.ics")))]);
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

it('blocks the repeats of a weekly all-day event', function (string $date, int $conflicts) {
    fakeCalendar('recurring');
    staffMember()->forceFill(['external_calendar_url' => ICS_URL])->save();

    $this->artisan('calendar:sync-external')->assertSuccessful();

    expect(app(CheckDateAvailability::class)->forDate($date))->toHaveCount($conflicts);
})->with([
    'next week' => ['2027-06-21', 1],
    'EXDATE' => ['2027-06-28', 0],
    'UNTIL' => ['2027-07-05', 1],
    'after UNTIL' => ['2027-07-12', 0],
]);

it('expands a series', function (array $events, array $days) {
    $ics = implode("\r\n", array_map(fn (array $lines) => implode("\r\n", ['BEGIN:VEVENT', ...$lines, 'END:VEVENT']), $events));

    expect(array_column(IcsBusyRanges::parse($ics, 'Europe/Berlin'), 'starts_on'))->toBe($days);
})->with([
    'BYDAY, INTERVAL and COUNT across DST' => [
        [['DTSTART;TZID=Europe/Berlin:20270322T003000', 'RRULE:FREQ=WEEKLY;INTERVAL=2;BYDAY=FR,MO;COUNT=3']],
        ['2027-03-22', '2027-03-26', '2027-04-05'],
    ],
    'daily until a UTC instant' => [
        [['DTSTART:20270614T100000Z', 'RRULE:FREQ=DAILY;UNTIL=20270615T100000Z']],
        ['2027-06-14', '2027-06-15'],
    ],
    'short months are skipped' => [
        [['DTSTART;VALUE=DATE:20270131', 'RRULE:FREQ=MONTHLY;COUNT=3']],
        ['2027-01-31', '2027-03-31', '2027-05-31'],
    ],
    'stops 18 months ahead' => [
        [['DTSTART;VALUE=DATE:20260801', 'RRULE:FREQ=YEARLY']],
        ['2026-08-01', '2027-08-01'],
    ],
    'unsupported part' => [
        [['DTSTART;VALUE=DATE:20270614', 'RRULE:FREQ=MONTHLY;BYDAY=2MO']],
        ['2027-06-14'],
    ],
    'moved instance' => [
        [
            ['UID:a', 'DTSTART;VALUE=DATE:20270614', 'RRULE:FREQ=WEEKLY;COUNT=2'],
            ['UID:a', 'RECURRENCE-ID;VALUE=DATE:20270621', 'DTSTART;VALUE=DATE:20270623'],
        ],
        ['2027-06-14', '2027-06-23'],
    ],
]);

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

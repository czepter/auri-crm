<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Engagement\Actions\StartThread;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
use App\Models\StudioSettings;
use App\Support\LiveUpdate;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

// T-08's "messaging" switch defaults to off (see
// tests/Feature/Portal/CapabilitySwitchesTest.php for that default and the
// 404 it produces while off) — every test below exercises the mailbox itself,
// so the switch is on for all of them. Cache::flush() first: the resolver
// caches the row (T-01), and a row already cached by an earlier test in the
// same suite run would otherwise still read as off.
beforeEach(function () {
    useSurface(Surface::PORTAL);
    Cache::store('redis')->flush();
    StudioSettings::query()->update(['portal_messaging_mode' => 'any']);
});

function bookedContact(): array
{
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create(['name' => 'Lena Meier']);
    $project->attachContact($contact, CaseContactRole::Primary);

    return [$project, $contact];
}

it('refuses a booking the contact is not on, as a 404 rather than a 403', function () {
    $other = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create();

    test()->actingAs($contact, 'portal')
        ->post('/nachrichten', ['subject' => 'Thema', 'body' => 'Text.', 'project' => $other->public_id])
        ->assertNotFound();

    expect(Thread::count())->toBe(0);
});

it('refuses a booking the studio has not made portal-visible', function () {
    $project = ClientCase::factory()->create(['portal_visible' => false]);
    $contact = Contact::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);

    test()->actingAs($contact, 'portal')
        ->post('/nachrichten', ['subject' => 'Thema', 'body' => 'Text.', 'project' => $project->public_id])
        ->assertNotFound();
});

it('refuses a reply on a thread the contact is not a participant on', function () {
    [$project, $owner] = bookedContact();
    $thread = app(StartThread::class)($project, $owner, 'Thema', 'Text.');

    $stranger = Contact::factory()->create();

    test()->actingAs($stranger, 'portal')
        ->post("/nachrichten/{$thread->public_id}", ['body' => 'Fremde Nachricht.'])
        ->assertNotFound();

    expect(Message::count())->toBe(1);
});

it('hands the contact a subscriber cookie for their own topic only', function () {
    config(['services.mercure.subscriber_key' => 'subscriber-key', 'session.secure' => true, 'services.mercure.portal_public_url' => '/hub']);
    [, $contact] = bookedContact();

    $response = test()->actingAs($contact, 'portal')->get('/nachrichten')->assertOk();

    $page = $response->viewData('page');
    $listener = [
        'channel' => ['name' => LiveUpdate::contactTopic($contact->public_id), 'type' => 'public'],
        'events' => [LiveUpdate::EVENT],
    ];

    expect($page['props']['live'])->toBe('/hub')
        ->and($page['liveProps']['threads']['listeners'])->toBe([$listener])
        ->and($page['liveProps']['openThread']['listeners'])->toBe([$listener]);
    $response->assertCookie('__Secure-mercure_access_token', encrypted: false);
});

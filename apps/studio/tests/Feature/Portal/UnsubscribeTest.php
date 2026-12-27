<?php

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Task;
use App\Crm\Support\UnsubscribeLink;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Notifications\GalleryPublished;
use App\Notifications\Support\NotificationPreferences;
use App\Portal\Models\ClientAccess;
use App\Portal\Notifications\TaskDue;
use App\Quotes\Models\Quote;
use App\Quotes\Notifications\QuoteFollowUp;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => useSurface(Surface::PORTAL));

it('refuses a forged or unauthenticated POST unsubscribe without unsubscribing the contact', function () {
    $contact = Contact::factory()->create();
    $other = Contact::factory()->create();

    $this->get("/abmelden/{$contact->public_id}?signature=forged")->assertForbidden();
    $this->post("/abmelden/{$contact->public_id}")->assertForbidden();
    $this->post("/abmelden/{$contact->public_id}?signature=forged")->assertForbidden();
    $this->post("/abmelden/{$contact->public_id}?signature=".UnsubscribeLink::token($other))->assertForbidden();

    expect(app(NotificationPreferences::class)->unsubscribed($contact))->toBeFalse()
        ->and($contact->consents()->count())->toBe(0);
});

it('sends a legacy unsigned unsubscribe link through portal sign-in to the account mail switch without letting another contact unsubscribe them', function () {
    $contact = Contact::factory()->create(['email' => 'lena@example.test']);
    $other = Contact::factory()->create(['email' => 'fremd@example.test']);
    $accountPost = '/einstellungen?bereich=post';
    $loginRedirect = '/anmelden?ziel='.rawurlencode($accountPost);

    $this->get("/abmelden/{$contact->public_id}")->assertRedirect($accountPost);
    $this->get($accountPost)->assertRedirect($loginRedirect);
    expect(app(NotificationPreferences::class)->unsubscribed($contact))->toBeFalse();

    $otherToken = 'other-token-'.str_repeat('a', 32);
    ClientAccess::create([
        'contact_id' => $other->id,
        'token_hash' => ClientAccess::hash($otherToken),
        'expires_at' => now()->addMinutes(15),
    ]);
    $this->get("/zugang/{$otherToken}?ziel=".rawurlencode($accountPost))->assertRedirect($accountPost);
    $this->post("/abmelden/{$contact->public_id}")->assertForbidden();
    $this->post('/einstellungen/post', ['subscribed' => false])->assertRedirect();
    expect(app(NotificationPreferences::class)->unsubscribed($contact))->toBeFalse()
        ->and(app(NotificationPreferences::class)->unsubscribed($other))->toBeTrue();

    $ownToken = 'own-token-'.str_repeat('b', 32);
    ClientAccess::create([
        'contact_id' => $contact->id,
        'token_hash' => ClientAccess::hash($ownToken),
        'expires_at' => now()->addMinutes(15),
    ]);
    $this->get("/zugang/{$ownToken}?ziel=".rawurlencode($accountPost))->assertRedirect($accountPost);
    $this->get($accountPost)->assertOk();
    $this->post('/einstellungen/post', ['subscribed' => false])->assertRedirect();

    expect(app(NotificationPreferences::class)->unsubscribed($contact))->toBeTrue();
});

it('signs every mail unsubscribe link and unsubscribes once verified', function () {
    $contact = Contact::factory()->create(['email' => 'lena@example.test']);
    $project = ClientCase::factory()->create();
    $quote = Quote::factory()->for($project, 'case')->create(['sent_at' => now()->subDays(3)]);
    $task = Task::factory()->for($project, 'case')->create(['title' => 'Fragebogen ausfüllen']);
    $gallery = Gallery::factory()->for($project, 'case')->create();
    $version = GalleryVersion::factory()->for($gallery)->create();

    $expectedUrl = UnsubscribeLink::for($contact);

    expect((string) (new QuoteFollowUp($quote, 'Betreff', 'Nachricht'))->toMail($contact)->render())->toContain($expectedUrl)
        ->and((string) (new TaskDue($task))->toMail($contact)->render())->toContain($expectedUrl)
        ->and((string) (new GalleryPublished($gallery, $version, 'Galerie', 'Text'))->toMail($contact)->render())->toContain($expectedUrl);

    $path = UnsubscribeLink::path($contact);

    $props = $this->get($path)->assertOk()->viewData('page')['props'];
    expect($props['contact'])->toBe("{$contact->public_id}?signature=".UnsubscribeLink::token($contact))
        ->and($props['unsubscribed'])->toBeFalse();

    $this->post("/abmelden/{$props['contact']}")->assertRedirect($path);

    expect(app(NotificationPreferences::class)->unsubscribed($contact))->toBeTrue();
});

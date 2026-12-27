<?php

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Task;
use App\Crm\Support\UnsubscribeLink;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Notifications\GalleryPublished;
use App\Notifications\Support\NotificationPreferences;
use App\Portal\Notifications\TaskDue;
use App\Quotes\Models\Quote;
use App\Quotes\Notifications\QuoteFollowUp;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => useSurface(Surface::PORTAL));

it('refuses an unsigned or forged unsubscribe request without unsubscribing the contact', function () {
    $contact = Contact::factory()->create();
    $other = Contact::factory()->create();

    $this->get("/abmelden/{$contact->public_id}")->assertForbidden();
    $this->post("/abmelden/{$contact->public_id}")->assertForbidden();
    $this->post("/abmelden/{$contact->public_id}?signature=forged")->assertForbidden();
    $this->post("/abmelden/{$contact->public_id}?signature=".UnsubscribeLink::token($other))->assertForbidden();

    expect(app(NotificationPreferences::class)->unsubscribed($contact))->toBeFalse()
        ->and($contact->consents()->count())->toBe(0);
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

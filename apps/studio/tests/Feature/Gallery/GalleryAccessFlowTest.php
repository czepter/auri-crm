<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Gallery\Actions\ConsumeGalleryEmailVerification;
use App\Gallery\Jobs\BuildZip;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryEmailVerification;
use App\Gallery\Models\GalleryList;
use App\Gallery\Notifications\GalleryEmailVerificationLink;
use App\Media\Enums\ZipBuildScope;
use App\Media\Enums\ZipBuildSize;
use App\Media\Enums\ZipBuildStatus;
use App\Media\Models\Asset;
use App\Media\Models\ZipBuild;
use App\Notifications\Jobs\SendMailNotification;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::PORTAL);
});

it('refuses the wrong password and unlocks on the right password', function () {
    $gallery = Gallery::factory()->create();
    $gallery->rotateViewPassword('basthorst2026');

    $this->post("/galerien/{$gallery->public_id}/passwort", ['password' => 'wrong'])
        ->assertSessionHasErrors('password');
    expect(props("/galerien/{$gallery->public_id}")['unlocked'])->toBeFalse();

    $this->post("/galerien/{$gallery->public_id}/passwort", ['password' => 'basthorst2026'])
        ->assertRedirect("/galerien/{$gallery->public_id}");
    expect(props("/galerien/{$gallery->public_id}")['unlocked'])->toBeTrue();
});

it('does not carry a claim from one gallery to another', function () {
    $a = Gallery::factory()->create();
    $a->rotateViewPassword('one');
    $b = Gallery::factory()->create();
    $b->rotateViewPassword('two');

    $this->post("/galerien/{$a->public_id}/passwort", ['password' => 'one']);

    expect(props("/galerien/{$a->public_id}")['unlocked'])->toBeTrue()
        ->and(props("/galerien/{$b->public_id}")['unlocked'])->toBeFalse();
});

// ---------- G-14: withdrawal closes this entry point, not only the gated ones ----------

it('404s the gate screen for a withdrawn gallery, no password required', function () {
    $gallery = Gallery::factory()->create();
    Asset::factory()->for($gallery)->create(['key' => 'galleries/g/a.jpg']);
    $gallery->publish();
    $gallery->forceFill(['unpublished_at' => now()])->save();

    $this->get("/galerien/{$gallery->public_id}")->assertNotFound();

    expect($gallery->fresh()->versions()->count())->toBe(1);
});

// R17: store() is the uniform-failure path (unlike show(), which does 404
// a withdrawn gallery) — a distinct status here would let a garbage
// password enumerate withdrawn ids, exactly what G-07 closes for a
// nonexistent one.
it('answers a withdrawn gallery exactly as it answers one that never existed', function () {
    $gallery = Gallery::factory()->create();
    $gallery->rotateViewPassword('basthorst2026');
    $gallery->publish();
    $gallery->forceFill(['unpublished_at' => now()])->save();

    $this->post("/galerien/{$gallery->public_id}/passwort", ['password' => 'irgendwas'])
        ->assertRedirect()
        ->assertSessionHasErrors(['password' => __('gallery.password_wrong')]);

    $this->post('/galerien/nonexistent-cuid/passwort', ['password' => 'irgendwas'])
        ->assertRedirect()
        ->assertSessionHasErrors(['password' => __('gallery.password_wrong')]);

    expect($gallery->fresh()->versions()->count())->toBe(1);
});

// ---------- reaching "download" requires the view gate first ----------

it('bounces an unauthenticated download request back to the password gate', function () {
    $gallery = Gallery::factory()->create();
    $gallery->rotateViewPassword('basthorst2026');

    $this->get("/galerien/{$gallery->public_id}/download")
        ->assertRedirect("/galerien/{$gallery->public_id}");
});

function leaveAddress(Gallery $gallery, string $email = 'gast@example.test'): void
{
    test()->post("/galerien/{$gallery->public_id}/download/email", ['email' => $email]);
}

it('refuses the wrong pin and enforces download pin independently of the view gate', function () {
    $gallery = Gallery::factory()->create();
    $gallery->rotateDownloadPin('4821');

    $this->post("/galerien/{$gallery->public_id}/download/pin", ['pin' => '0000'])
        ->assertSessionHasErrors('pin');
    expect(props("/galerien/{$gallery->public_id}/download")['step'])->toBe('pin');

    $this->post("/galerien/{$gallery->public_id}/download/pin", ['pin' => '4821']);
    leaveAddress($gallery);

    expect(props("/galerien/{$gallery->public_id}/download")['step'])->toBe('ready');
});

it('bounces an email request made before the pin gate is cleared', function () {
    $gallery = Gallery::factory()->create();
    $gallery->rotateDownloadPin('4821');
    $gallery->rotateEmailVerification(true);

    $this->post("/galerien/{$gallery->public_id}/download/email", ['email' => 'anna@example.test'])
        ->assertRedirect("/galerien/{$gallery->public_id}/download");

    expect(GalleryEmailVerification::count())->toBe(0);
});

it('sends a verification link and grants the claim once it is opened', function () {
    Notification::fake();
    $gallery = Gallery::factory()->create();
    $gallery->rotateEmailVerification(true);

    $this->post("/galerien/{$gallery->public_id}/download/email", ['email' => 'anna@example.test'])
        ->assertRedirect();

    $verification = GalleryEmailVerification::sole();
    expect($verification->email)->toBe('anna@example.test')
        ->and($verification->consumed_at)->toBeNull();

    Notification::assertSentOnDemand(GalleryEmailVerificationLink::class);

    $token = null;
    Notification::assertSentOnDemand(
        GalleryEmailVerificationLink::class,
        function ($notification, $channels, $notifiable) use (&$token) {
            $token = (string) str($notification->toMail($notifiable)->actionUrl)->afterLast('/');

            return true;
        }
    );

    $this->get("/galerien/{$gallery->public_id}/download/email/{$token}")
        ->assertRedirect("/galerien/{$gallery->public_id}/download");

    expect(props("/galerien/{$gallery->public_id}/download")['step'])->toBe('ready')
        ->and($verification->fresh()->consumed_at)->not->toBeNull();
});

it('refuses a forged email verification token', function () {
    $gallery = Gallery::factory()->create();
    $gallery->rotateEmailVerification(true);

    $this->get('/galerien/'.$gallery->public_id.'/download/email/'.str_repeat('a', 64));

    expect(props("/galerien/{$gallery->public_id}/download")['step'])->toBe('email');
});

it('lets one email link be spent only once', function () {
    Notification::fake();
    $gallery = Gallery::factory()->create();
    $gallery->rotateEmailVerification(true);
    $this->post("/galerien/{$gallery->public_id}/download/email", ['email' => 'anna@example.test']);
    $verification = GalleryEmailVerification::sole();

    $first = app(ConsumeGalleryEmailVerification::class);
    // The raw token never left the notification, so reissue one the same way
    // the action itself would have and hash it the same way to compare.
    $raw = 'known-for-the-test';
    $verification->forceFill(['token_hash' => GalleryEmailVerification::hash($raw)])->save();

    expect($first($gallery, $raw))->toBe('anna@example.test')
        ->and($first($gallery, $raw))->toBeNull();
});

// ---------- rotation independence — the story's central acceptance criterion ----------

it('rotating the pin leaves an existing view session and email verification intact', function () {
    Notification::fake();
    $gallery = Gallery::factory()->create();
    $gallery->rotateViewPassword('basthorst2026');
    $gallery->rotateDownloadPin('4821');
    $gallery->rotateEmailVerification(true);

    $this->post("/galerien/{$gallery->public_id}/passwort", ['password' => 'basthorst2026']);
    $this->post("/galerien/{$gallery->public_id}/download/pin", ['pin' => '4821']);
    $this->post("/galerien/{$gallery->public_id}/download/email", ['email' => 'anna@example.test']);
    $verification = GalleryEmailVerification::sole();
    $raw = 'known-for-the-test';
    $verification->forceFill(['token_hash' => GalleryEmailVerification::hash($raw)])->save();
    $this->get("/galerien/{$gallery->public_id}/download/email/{$raw}");

    expect(props("/galerien/{$gallery->public_id}/download")['step'])->toBe('ready');

    $gallery->rotateDownloadPin('9999');

    // The view gate is untouched — no re-entering the password.
    expect(props("/galerien/{$gallery->public_id}")['unlocked'])->toBeTrue();

    // The download gate is back to asking, because its claim carried the old
    // version.
    expect(props("/galerien/{$gallery->public_id}/download")['step'])->toBe('pin');

    // Clearing the new pin restores "ready" without ever re-asking for the
    // email — that claim's own version was never touched.
    $this->post("/galerien/{$gallery->public_id}/download/pin", ['pin' => '9999']);
    expect(props("/galerien/{$gallery->public_id}/download")['step'])->toBe('ready');
});

it('rotating the view password does not touch a granted download or email claim', function () {
    Notification::fake();
    $gallery = Gallery::factory()->create();
    $gallery->rotateViewPassword('basthorst2026');
    $gallery->rotateDownloadPin('4821');

    $this->post("/galerien/{$gallery->public_id}/passwort", ['password' => 'basthorst2026']);
    $this->post("/galerien/{$gallery->public_id}/download/pin", ['pin' => '4821']);
    leaveAddress($gallery);
    expect(props("/galerien/{$gallery->public_id}/download")['step'])->toBe('ready');

    $gallery->rotateViewPassword('newpassword');

    // The download claim survives even though the view claim is now stale —
    // but reaching /download at all requires the view gate, so this proves
    // the download version specifically was never bumped.
    $this->post("/galerien/{$gallery->public_id}/passwort", ['password' => 'newpassword']);
    expect(props("/galerien/{$gallery->public_id}/download")['step'])->toBe('ready');
});

it('queues one build per selection and size, and reuses a fresh one', function () {
    Queue::fake();

    $gallery = Gallery::factory()->create();
    Asset::factory()->for($gallery)->create(['key' => 'galleries/g/a.jpg']);
    $gallery->publish();
    leaveAddress($gallery);

    test()->post("/galerien/{$gallery->public_id}/download/vorbereiten", ['size' => 'original'])
        ->assertRedirect();

    $build = ZipBuild::sole();
    expect($build->scope)->toBe(ZipBuildScope::All)
        ->and($build->status)->toBe(ZipBuildStatus::Building);

    Queue::assertPushed(BuildZip::class, 1);

    // A different size is a different archive, not the same one again.
    test()->post("/galerien/{$gallery->public_id}/download/vorbereiten", ['size' => 'web']);
    expect(ZipBuild::count())->toBe(2);

    // A Ready one within the window is not rebuilt.
    $build->update(['status' => ZipBuildStatus::Ready]);
    test()->post("/galerien/{$gallery->public_id}/download/vorbereiten", ['size' => 'original']);

    Queue::assertPushed(BuildZip::class, 2);
});

it('refuses to prepare a list the visitor does not own', function () {
    Queue::fake();

    $gallery = Gallery::factory()->create();
    Asset::factory()->for($gallery)->create(['key' => 'galleries/g/a.jpg']);
    $gallery->publish();
    $list = GalleryList::create([
        'gallery_id' => $gallery->id,
        'contact_id' => Contact::factory()->create()->id,
        'name' => 'Album',
    ]);

    test()->post("/galerien/{$gallery->public_id}/download/vorbereiten", [
        'size' => 'original', 'list' => $list->public_id,
    ])->assertNotFound();

    expect(ZipBuild::count())->toBe(0);
});

it('never shows a guest the client\'s own archives or what they called them', function () {
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);

    $gallery = Gallery::factory()->for($project, 'case')->create();
    Asset::factory()->for($gallery)->create(['key' => 'galleries/g/a.jpg']);
    $version = $gallery->publish();

    $list = GalleryList::create([
        'gallery_id' => $gallery->id, 'contact_id' => $contact->id, 'name' => 'Für die Eltern',
    ]);

    foreach ([null, $list->id] as $listId) {
        ZipBuild::create([
            'gallery_version_id' => $version->id,
            'scope' => $listId === null ? ZipBuildScope::All : ZipBuildScope::ListSelection,
            'size' => ZipBuildSize::Original,
            'gallery_list_id' => $listId,
            'status' => ZipBuildStatus::Ready,
            'guests' => $listId === null,
        ]);
    }

    leaveAddress($gallery);
    $asGuest = props("/galerien/{$gallery->public_id}/download");

    expect(collect($asGuest['builds'])->pluck('list')->all())->toBe([''])
        ->and(json_encode($asGuest))->not->toContain('Für die Eltern');

    $asClient = test()->actingAs($contact, 'portal')
        ->get("/galerien/{$gallery->public_id}/download")
        ->assertOk()->viewData('page')['props'];

    expect(collect($asClient['builds'])->pluck('listName')->all())
        ->toEqualCanonicalizing(['Für die Eltern']);
});

it('stops sending the archive-ready mail to one address after three prepares an hour', function () {
    Queue::fake();
    Bus::fake();

    $gallery = Gallery::factory()->create();
    Asset::factory()->for($gallery)->create(['key' => 'galleries/g/a.jpg']);
    $gallery->publish();
    leaveAddress($gallery, 'opfer@example.test');

    test()->post("/galerien/{$gallery->public_id}/download/vorbereiten", ['size' => 'original']);
    ZipBuild::sole()->update(['status' => ZipBuildStatus::Ready]);

    foreach (range(1, 2) as $ignored) {
        test()->post("/galerien/{$gallery->public_id}/download/vorbereiten", ['size' => 'original'])
            ->assertSessionHasNoErrors();
    }

    test()->post("/galerien/{$gallery->public_id}/download/vorbereiten", ['size' => 'original'])
        ->assertSessionHasErrors('email');

    Bus::assertDispatchedTimes(SendMailNotification::class, 2);
});

it('limits a signed-in portal client and prevents redirecting archive-ready mails to a third-party address', function () {
    Queue::fake();
    Bus::fake();

    $contact = Contact::factory()->create(['email' => 'kunde@example.test']);
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact($contact, CaseContactRole::Primary);

    $gallery = Gallery::factory()->for($project, 'case')->create();
    Asset::factory()->for($gallery)->create(['key' => 'galleries/g/a.jpg']);
    $gallery->publish();

    // Portal client attempts to leave a third-party address via download/email and then spam prepare.
    test()->actingAs($contact, 'portal')
        ->post("/galerien/{$gallery->public_id}/download/email", ['email' => 'opfer@example.test'])
        ->assertSessionHasNoErrors();

    test()->actingAs($contact, 'portal')
        ->post("/galerien/{$gallery->public_id}/download/vorbereiten", ['size' => 'original'])
        ->assertSessionHasNoErrors();

    ZipBuild::sole()->update(['status' => ZipBuildStatus::Ready]);

    foreach (range(1, 2) as $ignored) {
        test()->actingAs($contact, 'portal')
            ->post("/galerien/{$gallery->public_id}/download/vorbereiten", ['size' => 'original'])
            ->assertSessionHasNoErrors();
    }

    test()->actingAs($contact, 'portal')
        ->post("/galerien/{$gallery->public_id}/download/vorbereiten", ['size' => 'original'])
        ->assertSessionHasErrors('email');

    Bus::assertDispatchedTimes(SendMailNotification::class, 2);
    Bus::assertNotDispatched(SendMailNotification::class, fn (SendMailNotification $job) => data_get($job->notifiable, 'routes.mail') === 'opfer@example.test');
});

it('shares the archive-ready rate limit across portal prepare and guest API download link', function () {
    Queue::fake();
    Bus::fake();

    $gallery = Gallery::factory()->create();
    Asset::factory()->for($gallery)->create(['key' => 'galleries/g/a.jpg']);
    $gallery->publish();
    leaveAddress($gallery, 'shared@example.test');

    test()->post("/galerien/{$gallery->public_id}/download/vorbereiten", ['size' => 'original'])
        ->assertSessionHasNoErrors();
    test()->post("/galerien/{$gallery->public_id}/download/vorbereiten", ['size' => 'original'])
        ->assertSessionHasNoErrors();

    useSurface(Surface::API);
    test()->postJson("/api/galleries/{$gallery->public_id}/download/link", [
        'email' => 'shared@example.test',
        'size' => 'original',
    ])->assertStatus(202);

    test()->postJson("/api/galleries/{$gallery->public_id}/download/link", [
        'email' => 'shared@example.test',
        'size' => 'original',
    ])->assertStatus(429);
});

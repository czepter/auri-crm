<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Models\User;
use App\Portal\Models\ClientAccess;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    // A-04's kill switch lives entirely on the client surface — same as
    // A-03 and MagicLinkTest — so the process has to be the one that
    // serves it.
    useSurface(Surface::PORTAL);
});

/**
 * Crosses into the admin surface to perform the real revoke through the
 * real route, then switches back — useSurface() is built for exactly this
 * (see tests/Pest.php). Proves the whole seam end to end rather than
 * reaching around it by mutating the contact directly.
 */
function revokeFromAdmin(Contact $contact): void
{
    useSurface(Surface::ADMIN);

    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);

    test()->actingAs($staff, 'staff')
        ->post("/kontakte/{$contact->public_id}/portal-zugang/widerruf")
        ->assertRedirect();

    useSurface(Surface::PORTAL);
}

it('ends a live portal session on the very next request, without a re-login', function () {
    $contact = Contact::factory()->create();
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact($contact, CaseContactRole::Primary);

    // Stands in for a session already open in another tab: the guard is
    // already resolved to this contact — with the old, not-yet-revoked
    // state — before the revoke happens.
    $this->actingAs($contact, 'portal');
    $this->get("/projekte/{$project->public_id}")->assertOk();

    revokeFromAdmin($contact);

    // The same "already open" session gets nothing on its next click.
    $this->get("/projekte/{$project->public_id}")->assertRedirect('/anmelden?ziel='.rawurlencode("/projekte/{$project->public_id}"));
    expect(auth('portal')->check())->toBeFalse();
});

it("removes every one of a contact's projects from the switcher once revoked", function () {
    $contact = Contact::factory()->create();
    $projectA = ClientCase::factory()->create(['portal_visible' => true]);
    $projectB = ClientCase::factory()->create(['portal_visible' => true]);
    $projectA->attachContact($contact, CaseContactRole::Primary);
    $projectB->attachContact($contact, CaseContactRole::Primary);

    $this->actingAs($contact, 'portal');

    revokeFromAdmin($contact);

    $this->get("/projekte/{$projectA->public_id}")->assertRedirect('/anmelden?ziel='.rawurlencode("/projekte/{$projectA->public_id}"));
    $this->get("/projekte/{$projectB->public_id}")->assertRedirect('/anmelden?ziel='.rawurlencode("/projekte/{$projectB->public_id}"));
});

it('leaves an unconsumed magic link dead once its contact is revoked', function () {
    // Stands in for a second tab holding its own still-live link — nothing
    // stops two devices each holding one for the same contact.
    $contact = Contact::factory()->create();
    $token = 'raw-'.bin2hex(random_bytes(8));
    $access = ClientAccess::create([
        'contact_id' => $contact->id,
        'token_hash' => ClientAccess::hash($token),
        'expires_at' => now()->addMinutes(15),
    ]);

    revokeFromAdmin($contact);

    // Issued before the revoke and never consumed — no longer opens
    // anything, and is not falsely stamped as having been used.
    $this->get("/zugang/{$token}")->assertRedirect('/anmelden');
    expect(auth('portal')->check())->toBeFalse()
        ->and($access->fresh()->consumed_at)->toBeNull();
});

it('does not disturb an unrevoked contact sharing the same internal id space', function () {
    // Contacts and staff users are separate tables with independent
    // sequences; nothing about the revoked-check may key off a raw id
    // shared across them.
    $revoked = Contact::factory()->create();
    $untouched = Contact::factory()->create();
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact($untouched, CaseContactRole::Primary);

    revokeFromAdmin($revoked);

    $this->actingAs($untouched, 'portal');
    $this->get("/projekte/{$project->public_id}")->assertOk();
});

it('invalidates client gallery download links and contact API tokens on portal revocation', function () {
    \Illuminate\Support\Facades\Bus::fake();
    $contact = Contact::factory()->create(['email' => 'anna@beispiel.de']);
    $other = Contact::factory()->create(['email' => 'ben@beispiel.de']);
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact($contact, CaseContactRole::Primary);
    $otherProject = ClientCase::factory()->create(['portal_visible' => true]);
    $otherProject->attachContact($other, CaseContactRole::Primary);

    $gallery = \App\Gallery\Models\Gallery::factory()->for($project, 'case')->create();
    \App\Media\Models\Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => \App\Gallery\Models\GallerySet::where('gallery_id', $gallery->id)->first()->id,
        'key' => 'galleries/r/a.jpg',
        'filename' => 'a.jpg',
    ]);
    $gallery->fresh()->publish();

    $otherGallery = \App\Gallery\Models\Gallery::factory()->for($otherProject, 'case')->create();
    \App\Media\Models\Asset::factory()->create([
        'gallery_id' => $otherGallery->id,
        'gallery_set_id' => \App\Gallery\Models\GallerySet::where('gallery_id', $otherGallery->id)->first()->id,
        'key' => 'galleries/r/b.jpg',
        'filename' => 'b.jpg',
    ]);
    $otherGallery->fresh()->publish();

    $clientBuild = \App\Media\Models\ZipBuild::create([
        'gallery_version_id' => $gallery->fresh()->currentVersion->id,
        'scope' => 'all',
        'size' => \App\Media\Enums\ZipBuildSize::Web,
        'status' => \App\Media\Enums\ZipBuildStatus::Ready,
        'guests' => false,
    ]);
    $otherBuild = \App\Media\Models\ZipBuild::create([
        'gallery_version_id' => $otherGallery->fresh()->currentVersion->id,
        'scope' => 'all',
        'size' => \App\Media\Enums\ZipBuildSize::Web,
        'status' => \App\Media\Enums\ZipBuildStatus::Ready,
        'guests' => false,
    ]);

    $clientGuest = \App\Gallery\Models\GalleryGuest::forGallery($gallery, $contact->email);
    $otherGuest = \App\Gallery\Models\GalleryGuest::forGallery($otherGallery, $other->email);
    $clientRawToken = bin2hex(random_bytes(32));
    $otherRawToken = bin2hex(random_bytes(32));

    \App\Gallery\Models\GalleryDownloadLink::create([
        'gallery_id' => $gallery->id,
        'zip_build_id' => $clientBuild->id,
        'gallery_guest_id' => $clientGuest->id,
        'token_hash' => \App\Gallery\Models\GalleryDownloadLink::hash($clientRawToken),
        'expires_at' => now()->addDays(7),
        'download_pin_version' => $gallery->download_pin_version,
        'view_password_version' => $gallery->view_password_version,
    ]);
    \App\Gallery\Models\GalleryDownloadLink::create([
        'gallery_id' => $otherGallery->id,
        'zip_build_id' => $otherBuild->id,
        'gallery_guest_id' => $otherGuest->id,
        'token_hash' => \App\Gallery\Models\GalleryDownloadLink::hash($otherRawToken),
        'expires_at' => now()->addDays(7),
        'download_pin_version' => $otherGallery->download_pin_version,
        'view_password_version' => $otherGallery->view_password_version,
    ]);

    $bearer = $contact->createToken('gallery')->plainTextToken;
    $directRevoked = Contact::factory()->create(['email' => 'direkt@beispiel.de']);
    $directBearer = $directRevoked->createToken('gallery')->plainTextToken;

    revokeFromAdmin($contact);
    $directRevoked->forceFill(['portal_access_revoked_at' => now()])->save();

    expect($contact->tokens()->count())->toBe(0)
        ->and(\App\Gallery\Models\GalleryDownloadLink::forToken($clientRawToken))->toBeNull()
        ->and(\App\Gallery\Models\GalleryDownloadLink::forToken($otherRawToken))->not->toBeNull();

    useSurface(Surface::API);
    app('auth')->forgetGuards();

    $this->getJson("/api/galleries/{$gallery->public_id}/download-mail/{$clientRawToken}")->assertNotFound();
    $this->getJson("/api/galleries/{$otherGallery->public_id}/download-mail/{$otherRawToken}")->assertStatus(202);
    $this->withToken($bearer)->getJson('/api/whoami')->assertUnauthorized();
    $this->withToken($directBearer)->getJson('/api/whoami')->assertUnauthorized();
});

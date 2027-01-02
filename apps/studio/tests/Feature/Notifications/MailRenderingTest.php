<?php

use App\Automation\Notifications\AutomationReminder;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Gallery\Notifications\GalleryGuestCode;
use App\Models\StaffInvitation;
use App\Models\StudioSettings;
use App\Models\User;
use App\Notifications\StaffPasswordReset;
use App\Privacy\Notifications\Studio\StudioDeletionCode;
use App\Privacy\Notifications\Studio\StudioDeletionReminder;
use App\Quotes\Models\Quote;
use App\Quotes\Notifications\QuoteSent;
use App\Staff\Notifications\MorningBriefing;
use App\Staff\Notifications\StaffInvited;
use App\Staff\Notifications\StudioEmailVerification;
use App\Staff\Notifications\StudioReady;
use App\Staff\Notifications\StudioSetupPending;
use App\Staff\Notifications\StudioWelcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mime\Email;

uses(RefreshDatabase::class);

function assertCleanRenderedMail(Email $email, array $expectedUrls = []): void
{
    $html = (string) $email->getHtmlBody();
    $text = (string) $email->getTextBody();

    expect($html)
        ->not->toBe('')
        ->toContain('<p')
        ->not->toContain('<pre')
        ->not->toContain('<code')
        ->not->toContain('&lt;p&gt;')
        ->not->toContain('&lt;div aria-roledescription');

    expect($text)
        ->not->toBe('')
        ->toContain("\n")
        ->not->toMatch('/<[a-z][^>]*>/i')
        ->not->toMatch('/^[ \t]*#{1,6}[ \t]+/m')
        ->not->toMatch('/\*\*[^*\n]+\*\*/')
        ->not->toMatch('/\[[^\]]+\]\([^)]+\)/');

    foreach ($expectedUrls as $url) {
        expect($html)->toContain($url)
            ->and($text)->toContain($url);
    }
}

it('renders StaffInvited and all system mails cleanly in HTML and plain text even after Markdown mails in the same process', function () {
    config([
        'mail.default' => 'array',
        'mail.support_address' => 'hilfe@auri.test',
    ]);
    Mail::purge('array');

    $legal = DocumentTemplate::factory()->create([
        'type' => DocumentTemplateType::Legal,
        'name' => 'AGB',
        'body' => '<p>AGB Inhalt</p>',
    ]);
    StudioSettings::query()->update([
        'display_name' => 'Atelier Nordlicht',
        'mail_clients_enabled' => true,
        'portal_legal_agb_family' => $legal->family_id,
        'portal_legal_agb_attach' => true,
    ]);
    Cache::store('redis')->flush();

    /** @var list<Email> $sent */
    $sent = [];
    Event::listen(MessageSent::class, function (MessageSent $event) use (&$sent) {
        $sent[] = $event->message;
    });

    $inviter = User::factory()->create(['name' => 'Christian', 'email' => 'christian@nordlicht.test', 'role' => StaffRole::Admin]);
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    $contact = $project->contacts()->sole();
    $quote = Quote::factory()->for($project, 'case')->create();
    $gallery = Gallery::factory()->for($project, 'case')->create(['title' => 'Hochzeit Meier']);

    $adminInvite = StaffInvitation::create([
        'email' => 'admin@nordlicht.test',
        'name' => 'Anna Admin',
        'role' => StaffRole::Admin,
        'token_hash' => StaffInvitation::hash('tok-admin'),
        'expires_at' => now()->addDays(7),
        'invited_by_id' => $inviter->id,
    ]);
    $contributorInvite = StaffInvitation::create([
        'email' => 'crew@nordlicht.test',
        'name' => 'Ben Crew',
        'role' => StaffRole::Contributor,
        'token_hash' => StaffInvitation::hash('tok-crew'),
        'expires_at' => now()->addDays(7),
        'invited_by_id' => $inviter->id,
    ]);

    $adminInviteUrl = url('/einladung/tok-admin');
    $crewInviteUrl = url('/einladung/tok-crew');
    $guestCodeUrl = 'https://portal.test/galerie/verify/tok-guest';
    $verifyUrl = url('/e-mail-bestaetigen/tok-verify');

    // 1. Default Markdown mail FIRST — in the old code this left mail:: pointed at text/.
    Notification::sendNow($inviter, new StaffPasswordReset('reset-tok-1'));
    // 2. StaffInvited (Admin + Contributor) right after a Markdown notification.
    Notification::route('mail', $adminInvite->email)->notifyNow(new StaffInvited($adminInvite, $adminInviteUrl));
    Notification::route('mail', $contributorInvite->email)->notifyNow(new StaffInvited($contributorInvite, $crewInviteUrl));
    // 3. System Markdown mails with links, bold markers, headings, and inline HTML links.
    Notification::sendNow($contact, new QuoteSent($quote));
    Notification::route('mail', 'gast@example.test')->notifyNow(new GalleryGuestCode($gallery, '482910', $guestCodeUrl));
    Notification::sendNow($inviter, new MorningBriefing(['Heute' => ['10:00 Hochzeit Meier'], 'Offen' => ['Vertrag prüfen']]));
    Notification::sendNow($contact, new AutomationReminder('Erinnerung', "Hallo Lena,\nZeile zwei.\n\nBis bald."), ['mail']);
    // 4. All other converted product/blocks notifications.
    Notification::sendNow($inviter, new StudioWelcome('Christian'));
    Notification::sendNow($inviter, new StudioReady('Christian', 'anfragen@in.auri.test'));
    Notification::sendNow($inviter, new StudioEmailVerification('Christian', '654321', $verifyUrl));
    Notification::sendNow($inviter, new StudioSetupPending('Christian'));
    Notification::sendNow($inviter, new StudioDeletionCode('Christian', '998877'));
    Notification::sendNow($inviter, new StudioDeletionReminder('Christian', now()->addDay()));

    expect($sent)->toHaveCount(13);

    // 0: StaffPasswordReset
    assertCleanRenderedMail($sent[0], [url('/passwort/neu/reset-tok-1')]);
    expect((string) $sent[0]->getTextBody())->toContain('Hallo Christian,');

    // 1: StaffInvited (Admin)
    assertCleanRenderedMail($sent[1], [$adminInviteUrl, url('/profil/kalender')]);
    expect((string) $sent[1]->getHtmlBody())
        ->toContain('Zugang einrichten')
        ->toContain('Deine Termine im eigenen Kalender')
        ->toContain('Antworten am Auftrag');
    expect((string) $sent[1]->getTextBody())
        ->toContain('Hallo Anna Admin,')
        ->toContain('Zugang einrichten: '.$adminInviteUrl);

    // 2: StaffInvited (Mitwirkender)
    assertCleanRenderedMail($sent[2], [$crewInviteUrl]);
    expect((string) $sent[2]->getTextBody())
        ->toContain('Hallo Ben Crew,')
        ->toContain('Zugang einrichten: '.$crewInviteUrl);

    // 3: QuoteSent
    assertCleanRenderedMail($sent[3], [
        config('portal.url')."/projekte/{$project->public_id}/angebot",
        config('portal.url').'/rechtstexte/agb',
    ]);
    expect((string) $sent[3]->getTextBody())->toContain('AGB: '.config('portal.url').'/rechtstexte/agb');

    // 4: GalleryGuestCode
    assertCleanRenderedMail($sent[4], [$guestCodeUrl]);
    expect((string) $sent[4]->getTextBody())->toContain('482910');

    // 5: MorningBriefing
    assertCleanRenderedMail($sent[5], [url('/uebersicht')]);
    expect((string) $sent[5]->getTextBody())
        ->toContain('Heute')
        ->toContain('10:00 Hochzeit Meier');

    // 6: AutomationReminder
    $unsubscribeUrl = config('portal.url')."/abmelden/{$contact->public_id}";
    assertCleanRenderedMail($sent[6], [$unsubscribeUrl]);
    expect((string) $sent[6]->getTextBody())
        ->toContain("Hallo Lena,\nZeile zwei.")
        ->toContain("Abmelden ({$unsubscribeUrl})");

    // 7: StudioWelcome
    assertCleanRenderedMail($sent[7], [url('/'), url('/einstellungen/portal'), url('/galerien/neu'), url('/posteingang')]);
    expect((string) $sent[7]->getTextBody())->toContain('hilfe@auri.test');

    // 8: StudioReady
    assertCleanRenderedMail($sent[8], [url('/anfragen/neu'), url('/posteingang'), config('portal.url')]);
    expect((string) $sent[8]->getTextBody())->toContain("anfragen@in.auri.test\nDie kannst du auf deiner Website verlinken.");

    // 9: StudioEmailVerification
    assertCleanRenderedMail($sent[9], [$verifyUrl]);
    expect((string) $sent[9]->getTextBody())->toContain('654321');

    // 10: StudioSetupPending
    assertCleanRenderedMail($sent[10], [url('/einrichtung/studio')]);

    // 11: StudioDeletionCode
    assertCleanRenderedMail($sent[11]);
    expect((string) $sent[11]->getTextBody())->toContain('998877');

    // 12: StudioDeletionReminder
    assertCleanRenderedMail($sent[12], [url('/einstellungen/studio-loeschen')]);
});

it('rejects <mj-style inline> and <mj-html-attributes> in MJML sources while domutils ^4.1.2 override is active', function () {
    // Root package.json pins domutils@^4.1.2 to close GHSA-42h4-gpjh-8xhf and
    // GHSA-67qx-9g9r-35qr (0 High in pnpm audit). domutils 4 removed isTag(),
    // which cheerio-select@2.1.0 inside MJML 5 calls only for <mj-style inline>
    // (juice) and <mj-html-attributes>. Keep both out of resources/mail/*.mjml
    // until cheerio-select supports domutils 4.
    $files = glob(resource_path('mail/*.mjml')) ?: [];
    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        $source = (string) file_get_contents($file);
        expect($source)
            ->not->toMatch('/<mj-style\b[^>]*\binline\b/i', basename($file).' must not use <mj-style inline> while domutils@^4.1.2 override is active')
            ->not->toMatch('/<mj-html-attributes\b/i', basename($file).' must not use <mj-html-attributes> while domutils@^4.1.2 override is active');
    }
});

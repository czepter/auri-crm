<?php

use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Models\User;
use App\Quotes\Actions\ReviseQuote;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteAcceptance;
use App\Quotes\Notifications\QuoteAcceptanceConfirmation;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::PORTAL);
    Cache::store('redis')->flush();
    Notification::fake();
    StudioSettings::query()->update(['portal_accept_quotes_enabled' => true]);
});

/** @return array{0: Contact, 1: ClientCase, 2: Quote} */
function acceptableQuote(): array
{
    $contact = Contact::factory()->create(['email' => 'anna@beispiel.de']);
    $case = ClientCase::factory()->create(['portal_visible' => true]);
    $case->attachContact($contact, CaseContactRole::Primary);
    $quote = Quote::factory()->for($case, 'case')->create([
        'status' => QuoteStatus::Sent,
        'number' => 'AN-2026-7',
        'sent_at' => now(),
        'valid_until' => now()->addDays(14),
        'recipient_contact_id' => $contact->id,
    ]);

    return [$contact, $case, $quote];
}

function acceptUrl(ClientCase $case): string
{
    return "/projekte/{$case->public_id}/angebot/annehmen";
}

it('refuses an acceptance without a typed name', function () {
    [$contact, $case, $quote] = acceptableQuote();

    $this->actingAs($contact, 'portal')
        ->post(acceptUrl($case), ['signature' => '  '])
        ->assertSessionHasErrors(['signature' => 'Bitte mit vollem Namen unterschreiben.']);

    expect($quote->fresh()->status)->toBe(QuoteStatus::Sent)
        ->and(QuoteAcceptance::count())->toBe(0);
    Notification::assertNothingSent();
});

it('logs a signed-in acceptance with ip, agent, name and version', function () {
    [$contact, $case, $quote] = acceptableQuote();

    $this->actingAs($contact, 'portal')
        ->withHeader('User-Agent', 'TestBrowser/1.0')
        ->post(acceptUrl($case), ['signature' => 'Anna Beispiel'])
        ->assertRedirect();

    $row = QuoteAcceptance::query()->sole();

    expect($row->quote_id)->toBe($quote->id)
        ->and($row->contact_id)->toBe($contact->id)
        ->and($row->ip)->toBe('127.0.0.1')
        ->and($row->user_agent)->toBe('TestBrowser/1.0')
        ->and($row->signature_name)->toBe('Anna Beispiel')
        ->and($row->quote_number)->toBe('AN-2026-7')
        ->and($row->revision)->toBe(1)
        ->and($row->via)->toBe('sign_in')
        ->and($row->accepted_at->equalTo($quote->fresh()->accepted_at))->toBeTrue();
});

it('marks an acceptance made from a mail link', function () {
    [$contact, $case] = acceptableQuote();
    $url = app(IssueClientDeepLink::class)($contact, $case, DeepLinkTarget::Quote)->url;

    $this->withHeader('X-Inertia', 'true')->post('/link', ['token' => substr(strstr($url, '#'), 1)]);
    $this->post(acceptUrl($case), ['signature' => 'Anna Beispiel'])->assertRedirect();

    expect(QuoteAcceptance::query()->sole()->via)->toBe('deep_link');
});

it('marks an acceptance made through the share link', function () {
    [, , $quote] = acceptableQuote();

    $this->post("/angebot/{$quote->share_token}/teilen/annehmen", ['signature' => 'Anna Beispiel'])->assertRedirect();

    expect(QuoteAcceptance::query()->sole()->via)->toBe('share_link');
});

it('counts the revision of a revised quote', function () {
    [$contact, $case, $quote] = acceptableQuote();
    $revised = app(ReviseQuote::class)($quote, User::factory()->create());
    $revised->update(['status' => QuoteStatus::Sent, 'sent_at' => now(), 'valid_until' => now()->addDays(14)]);

    $this->actingAs($contact, 'portal')->post(acceptUrl($case), ['signature' => 'Anna Beispiel'])->assertRedirect();

    expect(QuoteAcceptance::query()->sole()->revision)->toBe(2);
});

it('logs a yes recorded by staff without a name', function () {
    useSurface(Surface::ADMIN);
    [, , $quote] = acceptableQuote();

    $this->actingAs(User::factory()->withMfa()->create(['role' => StaffRole::Admin]), 'staff')
        ->post("/angebote/{$quote->public_id}/angenommen")->assertRedirect();

    $row = QuoteAcceptance::query()->sole();

    expect($row->via)->toBe('staff')
        ->and($row->signature_name)->toBeNull()
        ->and($row->ip)->toBeNull();
    Notification::assertNotSentTo($quote->recipientContact, QuoteAcceptanceConfirmation::class);
});

it('writes one row for a doubled accept', function () {
    [$contact, $case] = acceptableQuote();

    $this->actingAs($contact, 'portal')->post(acceptUrl($case), ['signature' => 'Anna Beispiel'])->assertRedirect();
    $this->actingAs($contact, 'portal')->post(acceptUrl($case), ['signature' => 'Anna Beispiel'])->assertRedirect();

    expect(QuoteAcceptance::count())->toBe(1);
    Notification::assertSentToTimes($contact, QuoteAcceptanceConfirmation::class, 1);
});

it('hands the acceptance log to the admin quote page', function () {
    [$contact, $case, $quote] = acceptableQuote();
    $this->actingAs($contact, 'portal')
        ->withHeader('User-Agent', 'TestBrowser/1.0')
        ->post(acceptUrl($case), ['signature' => 'Anna Beispiel']);

    useSurface(Surface::ADMIN);
    auth('portal')->logout();

    $props = $this->actingAs(User::factory()->withMfa()->create(['role' => StaffRole::Admin]), 'staff')
        ->get("/angebote/{$quote->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['acceptances'])->toHaveCount(1)
        ->and($props['acceptances'][0])->toMatchArray([
            'signature' => 'Anna Beispiel',
            'userAgent' => 'TestBrowser/1.0',
            'number' => 'AN-2026-7',
            'revision' => 1,
            'via' => 'sign_in',
        ]);
});

it('confirms an acceptance by mail, addressed in the studio\'s register', function (string $register, string $denial) {
    StudioSettings::query()->update(['client_register' => $register]);
    Cache::store('redis')->flush();
    [$contact, $case, $quote] = acceptableQuote();

    $this->actingAs($contact, 'portal')->post(acceptUrl($case), ['signature' => 'Anna Beispiel'])->assertRedirect();

    Notification::assertSentToTimes($contact, QuoteAcceptanceConfirmation::class, 1);

    $mail = (new QuoteAcceptanceConfirmation($quote->fresh()))->toMail($contact);
    $text = implode("\n", [...$mail->introLines, $mail->subject]);

    expect($text)->toContain($denial)->toContain('AN-2026-7')
        ->and($mail->actionUrl)->toBeNull()
        ->and($mail->render()->toHtml())->not->toContain('/link')->not->toContain('/zugang')->not->toContain(config('portal.url'));
})->with([
    'du' => ['informal', 'Das warst du nicht?'],
    'sie' => ['formal', 'Das waren Sie nicht?'],
]);

it('keeps the denial line and drops the closing sentence in the built-in mail', function () {
    [$contact, , $quote] = acceptableQuote();

    $mail = (new QuoteAcceptanceConfirmation($quote->forceFill(['accepted_at' => now()])))->toMail($contact);
    $text = implode("\n", $mail->introLines);

    expect($text)->not->toContain('Wir freuen uns')->toContain('Das waren Sie nicht?');
});

it('takes subject and text from the mail editor but always keeps the denial line', function () {
    [$contact, , $quote] = acceptableQuote();
    mailDefault('quote_accepted', 'Danke für {{ quote.number }}', 'Hallo {{ contact.name }}, eigener Text.');

    $mail = (new QuoteAcceptanceConfirmation($quote->forceFill(['accepted_at' => now()])))->toMail($contact);
    $text = implode("\n", $mail->introLines);

    expect($mail->subject)->toBe('Danke für AN-2026-7')
        ->and($text)->toContain('eigener Text.')->not->toContain('angenommen')
        ->and($text)->toContain('Das waren Sie nicht?');
});

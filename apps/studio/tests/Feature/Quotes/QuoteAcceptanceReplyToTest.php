<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Portal\Notifications\ClientAccessLink;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Notifications\QuoteAcceptanceConfirmation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

/** @param  array<string, string|null>  $attributes */
function replySettings(array $attributes): void
{
    StudioSettings::query()->update([
        'mail_reply_to' => null, 'portal_contact_email' => null, 'email' => null,
        'mail_from_address' => 'noreply@studio.test',
        ...$attributes,
    ]);
    Cache::store('redis')->flush();
}

/** @return array{0: Contact, 1: Quote} */
function replyQuote(int $contacts = 1): array
{
    $case = ClientCase::factory()->create();
    $contact = Contact::factory()->create();
    $case->attachContact($contact, CaseContactRole::Primary);

    for ($i = 1; $i < $contacts; $i++) {
        $case->attachContact(Contact::factory()->create(), CaseContactRole::Partner);
    }

    $quote = Quote::factory()->for($case, 'case')->create([
        'status' => QuoteStatus::Accepted,
        'number' => 'AN-2026-9',
        'accepted_at' => now(),
        'recipient_contact_id' => $contact->id,
    ]);

    return [$contact, $quote];
}

it('replies to the first address the studio filled in', function (array $attributes, string $expected) {
    replySettings($attributes);
    [$contact, $quote] = replyQuote();

    $mail = (new QuoteAcceptanceConfirmation($quote))->toMail($contact);

    expect($mail->replyTo)->toBe([[$expected, null]])
        ->and(implode("\n", $mail->introLines))->toContain('Antworten Sie auf diese Mail');
})->with([
    'antwort-an first' => [['mail_reply_to' => 'antwort@studio.test', 'portal_contact_email' => 'portal@studio.test', 'email' => 'profil@studio.test'], 'antwort@studio.test'],
    'portal contact next' => [['mail_reply_to' => '', 'portal_contact_email' => 'portal@studio.test', 'email' => 'profil@studio.test'], 'portal@studio.test'],
    'profile last' => [['mail_reply_to' => '', 'portal_contact_email' => '', 'email' => 'profil@studio.test'], 'profil@studio.test'],
]);

it('asks for no reply when the studio has no address', function (string $register, int $contacts, string $denial, string $reply) {
    replySettings(['client_register' => $register, 'mail_reply_to' => '', 'portal_contact_email' => '', 'email' => '']);
    [$contact, $quote] = replyQuote($contacts);

    $mail = (new QuoteAcceptanceConfirmation($quote))->toMail($contact);
    $text = implode("\n", $mail->introLines);

    expect($mail->replyTo)->toBe([])
        ->and($mail->from)->toBe(['noreply@studio.test', StudioSettings::current()->mailFromName()])
        ->and($text)->toContain($denial)->not->toContain($reply);
})->with([
    'sie' => ['formal', 1, 'Das waren Sie nicht? Melden Sie sich bitte bei uns.', 'Antworten Sie'],
    'du' => ['informal', 1, 'Das warst du nicht? Melde dich bitte bei uns.', 'Antworte'],
    'ihr' => ['informal', 2, 'Das wart ihr nicht? Meldet euch bitte bei uns.', 'Antwortet'],
]);

it('keeps the denial line under a template of the studio\'s own', function () {
    replySettings([]);
    [$contact, $quote] = replyQuote();
    mailDefault('quote_accepted', 'Danke', 'Hallo {{ contact.name }}, eigener Text.');

    $text = implode("\n", (new QuoteAcceptanceConfirmation($quote))->toMail($contact)->introLines);

    expect($text)->toContain('eigener Text.')->toContain('Das waren Sie nicht? Melden Sie sich bitte bei uns.');
});

it('leaves other mails without reply-to when only a fallback address exists', function () {
    replySettings(['portal_contact_email' => 'portal@studio.test', 'email' => 'profil@studio.test']);
    $contact = Contact::factory()->create();

    expect((new ClientAccessLink($contact, 'https://example.test/zugang'))->toMail($contact)->replyTo)->toBe([]);
});

it('warns on the mail settings only when all three addresses are missing', function (array $attributes, bool $missing) {
    replySettings($attributes);

    $props = $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get('/einstellungen/email')
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['mailReplyMissing'])->toBe($missing);
})->with([
    'none' => [['mail_reply_to' => ''], true],
    'antwort-an' => [['mail_reply_to' => 'antwort@studio.test'], false],
    'portal contact' => [['portal_contact_email' => 'portal@studio.test'], false],
    'profile' => [['email' => 'profil@studio.test'], false],
]);

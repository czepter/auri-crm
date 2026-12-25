<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\User;
use App\Portal\Notifications\ClientAccessLink;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Quotes\Notifications\QuoteFollowUp;
use App\Quotes\Notifications\QuoteSent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function quoteMailSettings(array $attributes = []): void
{
    StudioSettings::query()->update(['display_name' => 'Demo Studio', ...$attributes]);
    Cache::store('redis')->flush();
}

/** @return array{Quote, Contact} */
function quoteMailCase(array $case = [], array $quote = []): array
{
    $project = ClientCase::factory()->create($case);
    $contact = Contact::factory()->create(['name' => 'Lena', 'email' => 'lena@example.test']);
    $project->attachContact($contact, CaseContactRole::Primary);
    $model = Quote::factory()->for($project, 'case')->create(['number' => 'AN-2026-35', ...$quote]);
    QuoteItem::factory()->for($model)->create();

    return [$model, $contact];
}

it('words subject and first sentence by address', function (string $register, int $contacts, string $possessive, string $opening) {
    quoteMailSettings(['client_register' => $register]);
    [$quote, $contact] = quoteMailCase(['portal_visible' => true]);

    if ($contacts === 2) {
        $quote->case->attachContact(Contact::factory()->create(), CaseContactRole::Partner);
    }

    $mail = (new QuoteSent($quote))->toMail($contact);

    expect($mail->subject)->toBe("{$possessive} Angebot AN-2026-35 von Demo Studio")
        ->and($mail->introLines[0])->toBe('Hallo Lena,')
        ->and($mail->introLines[1])->toStartWith($opening);
})->with([
    'sie' => ['formal', 1, 'Ihr', 'hier ist Ihr Angebot. Sie können'],
    'du' => ['informal', 1, 'Dein', 'hier ist dein Angebot. Du kannst'],
    'ihr' => ['informal', 2, 'Euer', 'hier ist euer Angebot. Ihr könnt'],
]);

it('returns to du once the partner is erased', function () {
    quoteMailSettings(['client_register' => 'informal']);
    [$quote] = quoteMailCase();
    $partner = Contact::factory()->create();
    $quote->case->attachContact($partner, CaseContactRole::Partner);
    $partner->forceFill(['dsgvo_erased_at' => now()])->save();

    expect(QuoteSent::defaults($quote)['message'])->toContain('hier ist dein Angebot.');
});

it('offers acceptance only where the client can accept online', function (bool $enabled, string $ending) {
    quoteMailSettings(['portal_accept_quotes_enabled' => $enabled]);
    [$quote] = quoteMailCase(['portal_visible' => true]);

    expect(QuoteSent::defaults($quote)['message'])->toEndWith($ending);
})->with([
    'possible' => [true, 'ansehen und annehmen.'],
    'switched off' => [false, 'online ansehen.'],
]);

it('starts the compose screen from the server defaults', function () {
    quoteMailSettings();
    [$quote] = quoteMailCase();

    $props = $this->actingAs(User::factory()->withMfa()->create(), 'staff')->get("/angebote/{$quote->public_id}/senden")->assertOk()->viewData('page')['props'];

    expect($props['subject'])->toBe(QuoteSent::defaults($quote)['subject'])
        ->and($props['message'])->toBe(QuoteSent::defaults($quote)['message'])
        ->and($props['message'])->not->toContain('Vertrauen');
});

it('sends the deep link with the default body, portal on or off', function (bool $visible) {
    Notification::fake();
    quoteMailSettings();
    [$quote, $contact] = quoteMailCase(['portal_visible' => $visible]);

    $this->actingAs(User::factory()->withMfa()->create(), 'staff')->post("/angebote/{$quote->public_id}/versenden")->assertSessionHasNoErrors();

    Notification::assertSentTo($contact, function (QuoteSent $notification) use ($contact) {
        $mail = $notification->toMail($contact);

        return str_contains($mail->actionUrl, '/link#') && str_starts_with($mail->introLines[1], 'hier ist Ihr Angebot.');
    });
    expect($quote->fresh()->status)->toBe(QuoteStatus::Sent);
})->with([true, false]);

it('blocks the mail for a revoked portal access, but not marking as sent', function () {
    Notification::fake();
    quoteMailSettings();
    [$quote, $contact] = quoteMailCase();
    $contact->revokePortalAccess();
    $blocker = __('quotes.noQuoteLink', ['name' => 'Lena']);
    $this->actingAs(User::factory()->withMfa()->create(), 'staff');

    expect($this->get("/angebote/{$quote->public_id}/senden")->viewData('page')['props']['blocker'])->toBe($blocker);

    $this->post("/angebote/{$quote->public_id}/versenden")->assertSessionHasErrors(['quote' => $blocker]);

    expect($quote->fresh()->status)->toBe(QuoteStatus::Draft)
        ->and(AuditLog::where('event', 'quote.sent')->exists())->toBeFalse();
    Notification::assertNothingSent();

    $this->post("/angebote/{$quote->public_id}/versendet")->assertSessionHasNoErrors();

    expect($quote->fresh()->status)->toBe(QuoteStatus::Sent);
});

it('prefers the studio template', function () {
    mailDefault('quote_sent', 'Angebot {{ quote.number }}', 'Hallo {{ contact.name }}.');
    [$quote] = quoteMailCase();

    expect(QuoteSent::defaults($quote))->toBe(['subject' => "Angebot {$quote->number}", 'message' => 'Hallo Lena.']);
});

it('leaves under the studio’s sender identity', function () {
    quoteMailSettings(['mail_from_name' => 'Atelier Demo', 'mail_from_address' => 'hallo@example.test']);
    [$quote, $contact] = quoteMailCase();
    $from = ['hallo@example.test', 'Atelier Demo'];

    expect((new ClientAccessLink($contact, 'https://example.test/zugang'))->toMail($contact)->from)->toBe($from)
        ->and((new QuoteSent($quote))->toMail($contact)->from)->toBe($from)
        ->and((new QuoteFollowUp($quote, 'Betreff', 'Hallo,'))->toMail($contact)->from)->toBe($from);
});

it('keeps the quote mail’s wording out of the follow-up', function () {
    quoteMailSettings();
    [$quote] = quoteMailCase(quote: ['status' => QuoteStatus::Sent, 'sent_at' => now()]);

    $props = $this->actingAs(User::factory()->withMfa()->create(), 'staff')->get("/angebote/{$quote->public_id}/nachfassen")->assertOk()->viewData('page')['props'];

    expect($props['subject'])->toBe('Ihr Angebot AN-2026-35')
        ->and($props['message'])->not->toContain('Vertrauen')
        ->and($props['message'])->not->toContain('hier ist Ihr Angebot');
});

<?php

use App\Automation\Actions\Workflow\MessageAction;
use App\Automation\Notifications\AutomationReminder;
use App\Automation\Support\WorkflowPlaceholders;
use App\Automation\Support\WorkflowTemplates;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

/** @param  array<string, string|null>  $attributes */
function careReplySettings(string $register, array $attributes): void
{
    StudioSettings::query()->update([
        'client_register' => $register,
        'mail_reply_to' => null, 'portal_contact_email' => null, 'email' => null,
        'mail_from_address' => 'noreply@studio.test',
        ...$attributes,
    ]);
    Cache::store('redis')->flush();
}

/** @return array{0: AutomationReminder, 1: Contact, 2: string} */
function careReplyMail(string $template, string $node, ?string $body = null): array
{
    $case = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['name' => 'Lena Berg', 'email' => 'lena@example.test']);
    $case->attachContact($contact, CaseContactRole::Primary);

    $templates = app(WorkflowTemplates::class);
    $params = collect($templates->graph($templates->find($template))['nodes'])->firstWhere('id', $node)['params'];
    $written = app(MessageAction::class)->write($body === null ? $params : [...$params, 'body' => $body], $case);

    return [new AutomationReminder($written['subject'], $written['body']), $contact, $written['body']];
}

dataset('reply addresses', [
    'antwort-an' => [['mail_reply_to' => 'antwort@studio.test', 'portal_contact_email' => 'portal@studio.test', 'email' => 'profil@studio.test'], 'antwort@studio.test'],
    'only portal contact' => [['portal_contact_email' => 'portal@studio.test'], 'portal@studio.test'],
    'only studio profile' => [['email' => 'profil@studio.test'], 'profil@studio.test'],
    'none' => [[], null],
]);

dataset('reply requests', [
    'gutschein 1 du' => ['gutscheine', 'erinnerung_1', 'informal', 'Antwortet einfach auf diese Mail'],
    'gutschein 1 sie' => ['gutscheine', 'erinnerung_1', 'formal', 'Antworten Sie einfach auf diese Mail'],
    'gutschein 2 du' => ['gutscheine', 'erinnerung_2', 'informal', 'antwortet einfach auf diese Mail'],
    'gutschein 2 sie' => ['gutscheine', 'erinnerung_2', 'formal', 'antworten Sie einfach auf diese Mail'],
    'hochzeitstag du' => ['hochzeitstag', 'angebot', 'informal', 'antwortet einfach auf diese Mail'],
    'hochzeitstag sie' => ['hochzeitstag', 'angebot', 'formal', 'antworten Sie einfach auf diese Mail'],
]);

it('asks for a reply only when one reaches the studio', function (string $template, string $node, string $register, string $request, array $attributes, ?string $replyTo) {
    careReplySettings($register, $attributes);
    [$reminder, $contact, $body] = careReplyMail($template, $node);

    $mail = $reminder->toMail($contact);

    expect($mail->replyTo)->toBe($replyTo === null ? [] : [[$replyTo, null]]);

    $replyTo === null
        ? expect($body)->not->toContain('auf diese Mail')->not->toContain('  ')->not->toContain(' .')
        : expect($body)->toContain($request);
})->with('reply requests')->with('reply addresses');

it('sends a reply request the studio wrote itself as written', function () {
    careReplySettings('informal', []);

    [, , $body] = careReplyMail('gutscheine', 'erinnerung_1', 'Schreibt uns einfach zurück.');

    expect($body)->toContain('Schreibt uns einfach zurück.');
});

it('names a way to object that works', function (string $register, string $reply, string $unsubscribe, array $attributes, ?string $replyTo) {
    careReplySettings($register, $attributes);

    $notice = StudioSettings::current()->careMailNotice();

    expect($notice)->toContain($replyTo === null ? $unsubscribe : $reply);
    if ($replyTo === null) {
        expect($notice)->not->toContain('Antwort');
    }

    [$text] = app(WorkflowPlaceholders::class)->fill('{Widerspruchshinweis}', ClientCase::factory()->create(), null);
    $contact = Contact::factory()->create();
    $mail = (string) (new AutomationReminder('Alles Liebe', $text))->toMail($contact)->render();

    expect($mail)->toContain(config('portal.url')."/abmelden/{$contact->public_id}");
})->with([
    'du' => ['informal', 'Dem kannst du jederzeit widersprechen, mit einer Antwort', 'Dem kannst du jederzeit über den Abmeldelink in unseren Mails widersprechen.'],
    'sie' => ['formal', 'Dem können Sie jederzeit widersprechen, mit einer Antwort', 'Dem können Sie jederzeit über den Abmeldelink in unseren Mails widersprechen.'],
])->with('reply addresses');

it('keeps the notice the studio worded itself', function () {
    careReplySettings('informal', ['care_mail_notice' => 'Antwortet uns, wenn ihr keine Mails mehr wollt.']);

    expect(StudioSettings::current()->careMailNotice())->toBe('Antwortet uns, wenn ihr keine Mails mehr wollt.');
});

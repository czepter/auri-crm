<?php

use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use App\Portal\Notifications\ClientAccessLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

function accessLinkMail(string $register = 'informal'): array
{
    StudioSettings::query()->update(['display_name' => 'Atelier Nordlicht', 'client_register' => $register]);
    Cache::store('redis')->flush();

    $contact = Contact::factory()->create(['name' => 'Lena Voss']);
    $message = (new ClientAccessLink($contact, 'https://portal.example.test/zugang/abc'))->toMail($contact);

    return [
        (string) $message->render(),
        (string) app(Markdown::class)->renderText($message->markdown, $message->data()),
    ];
}

it('names the studio and no admin url in both versions', function () {
    config(['app.name' => 'Studio', 'app.url' => 'https://admin.example.test']);

    foreach (accessLinkMail() as $body) {
        expect($body)
            ->toContain('Atelier Nordlicht')
            ->not->toContain('admin.example.test')
            ->not->toContain('Studio:')
            ->not->toContain('All rights reserved');
    }
});

it('addresses an informal studio\'s client with ihr in both versions', function () {
    foreach (accessLinkMail('informal') as $body) {
        expect($body)
            ->toContain('meldet ihr euch')
            ->toContain('Wenn ihr das nicht angefordert habt, könnt ihr')
            ->toContain('öffnet diesen Link')
            ->not->toMatch('/\b(du|dich|dein\w*|kannst|öffne)\b/u');
    }
});

it('addresses a formal studio\'s client with Sie in both versions', function () {
    foreach (accessLinkMail('formal') as $body) {
        expect($body)
            ->toContain('melden Sie sich')
            ->toContain('Wenn Sie das nicht angefordert haben')
            ->not->toMatch('/\b(du|dein\w*|ihr|euch)\b/u');
    }
});

it('puts the studio signature into the text footer', function () {
    StudioSettings::query()->update(['mail_signature' => 'Viele Grüße, Lena']);

    expect(accessLinkMail()[1])->toContain('Viele Grüße, Lena');
});

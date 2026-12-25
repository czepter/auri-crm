<?php

use App\Crm\Models\Contact;
use App\Gallery\Models\Gallery;
use App\Gallery\Notifications\GalleryGuestCode;
use App\Gallery\Notifications\GalleryPublished;
use App\Portal\Notifications\ClientAccessLink;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders greeting markdown as a real heading instead of a literal hash', function () {
    $contact = Contact::factory()->create(['name' => 'Sophie Krause']);

    $html = (string) (new ClientAccessLink($contact, 'https://example.test/zugang/abc'))
        ->toMail($contact)
        ->render();

    expect((string) $html)
        ->toContain('>Hallo Sophie Krause,')
        ->not->toContain('># Hallo');
});

it('bolds the gallery guest code instead of leaving literal asterisks', function () {
    $gallery = Gallery::factory()->create(['title' => 'Testgalerie']);

    $html = (string) (new GalleryGuestCode($gallery, '482913', 'https://example.test/code'))
        ->toMail((object) [])
        ->render();

    expect((string) $html)
        ->toContain('>482913</strong>')
        ->not->toContain('**482913**');
});

it('turns the unsubscribe markdown link into a real anchor', function () {
    $contact = Contact::factory()->create();
    $gallery = Gallery::factory()->create();

    $html = (string) (new GalleryPublished($gallery, 'Galerie', null))->toMail($contact)->render();

    expect((string) $html)
        ->toContain('<a href="'.config('portal.url')."/abmelden/{$contact->public_id}".'"')
        ->not->toContain('[Benachrichtigungen abbestellen](');
});

<?php

use App\Crm\Models\Contact;
use App\Gallery\Models\Gallery;
use App\Gallery\Notifications\GalleryPublished;
use App\Notifications\Support\MailPreview;
use App\Portal\Notifications\PortalAccessInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders the real mail with the message stand-in as its own paragraph', function () {
    $html = MailPreview::html(
        new PortalAccessInvitation('https://example.test/zugang/abc', '', MailPreview::MESSAGE),
        Contact::factory()->create(),
    );

    expect($html)
        ->toMatch('/<p[^>]*>'.MailPreview::MESSAGE.'<\/p>/')
        ->toMatch('/<p[^>]*>Der Link gilt 7 Tage und funktioniert einmal\.<\/p>/')
        ->toContain('href="https://example.test/zugang/abc"')
        ->not->toContain('&lt;table')
        ->not->toContain('Hello!')
        ->not->toContain('Regards,');
});

it('parses the lines after a button as markdown', function () {
    $contact = Contact::factory()->create();
    $gallery = Gallery::factory()->create();

    $html = MailPreview::html(new GalleryPublished($gallery, 'Galerie', MailPreview::MESSAGE), $contact);

    expect($html)
        ->toContain('<a href="'.config('portal.url')."/abmelden/{$contact->public_id}".'"')
        ->not->toContain('[Benachrichtigungen abbestellen](');
});

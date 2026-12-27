<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Models\StudioSettings;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\MarkQuoteSent;
use App\Quotes\Actions\RenderQuotePdf;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::store('redis')->flush();
    Notification::fake();
    app(UpdateStudioSetting::class)('portal_legal_widerruf_url', 'https://studio.test/widerruf', null);
});

it('reproduces the sent quote PDF after template, letterhead, layout, studio and contact edits, while drafts keep rendering live', function () {
    StudioSettings::query()->first()->update([
        'display_name' => 'Studio Alt',
        'document_layout' => 'classic',
        'document_letterhead_html' => '<header>Briefkopf Alt</header>',
        'document_footer_html' => '<footer>Fußzeile Alt</footer>',
    ]);
    StudioSettings::forgetCurrent();

    $template = DocumentTemplate::createFirstVersion([
        'name' => 'Angebot',
        'type' => DocumentTemplateType::Quote,
        'body' => '<p>Vorlage Alt für {{ contact.name }} von {{ studio.name }}</p>',
    ]);

    $contact = Contact::factory()->create([
        'name' => 'Clara Alt',
        'street' => 'Alte Gasse 1',
        'postcode' => '10115',
        'city' => 'Berlin',
    ]);
    $case = ClientCase::factory()->create();
    $case->attachContact($contact, CaseContactRole::Primary);

    $sentQuote = Quote::factory()->for($case, 'case')->create([
        'number' => 'AN-2026-10',
        'recipient_contact_id' => $contact->id,
        'recipient_street' => null,
        'recipient_postcode' => null,
        'recipient_city' => null,
        'intro' => '<p>Hallo {{ contact.firstName }}</p>',
    ]);
    QuoteItem::factory()->for($sentQuote)->create(['title' => 'Hochzeitsreportage', 'quantity' => 1, 'unit_price' => 200_000]);
    $sentQuote->recalculateTotal();

    $draftQuote = Quote::factory()->for($case, 'case')->create([
        'number' => 'AN-2026-11',
        'recipient_contact_id' => $contact->id,
    ]);
    QuoteItem::factory()->for($draftQuote)->create(['title' => 'Verlobungsshooting', 'quantity' => 1, 'unit_price' => 50_000]);
    $draftQuote->recalculateTotal();

    app(MarkQuoteSent::class)($sentQuote, 'mail');
    $htmlAtSend = app(RenderQuotePdf::class)->html($sentQuote->fresh(['items', 'case', 'recipientContact']));

    StudioSettings::query()->first()->update([
        'display_name' => 'Studio Neu',
        'document_layout' => 'minimal',
        'document_letterhead_html' => '<header>Briefkopf Neu</header>',
        'document_footer_html' => '<footer>Fußzeile Neu</footer>',
    ]);
    StudioSettings::forgetCurrent();

    $template->newVersion([
        'name' => 'Angebot',
        'body' => '<p>Vorlage Neu für {{ contact.name }} von {{ studio.name }}</p>',
    ]);
    $contact->update([
        'name' => 'Clara Neu-Verheiratet',
        'street' => 'Neue Allee 99',
        'postcode' => '80331',
        'city' => 'München',
    ]);

    $htmlAfterEdits = app(RenderQuotePdf::class)->html($sentQuote->fresh(['items', 'case', 'recipientContact']));
    expect($htmlAfterEdits)->toBe($htmlAtSend)
        ->and($htmlAfterEdits)->toContain('Briefkopf Alt')
        ->and($htmlAfterEdits)->toContain('Fußzeile Alt')
        ->and($htmlAfterEdits)->toContain('Vorlage Alt für Clara Alt von Studio Alt')
        ->and($htmlAfterEdits)->toContain('Alte Gasse 1')
        ->and($htmlAfterEdits)->toContain('doc-layout-classic')
        ->and($htmlAfterEdits)->not->toContain('Briefkopf Neu')
        ->and($htmlAfterEdits)->not->toContain('Clara Neu-Verheiratet');

    $accepted = app(AcceptQuote::class)($sentQuote->fresh(), $contact->fresh(), '127.0.0.1', signature: 'Clara');
    $htmlAfterAccept = app(RenderQuotePdf::class)->html($accepted->fresh(['items', 'case', 'recipientContact']));
    expect($htmlAfterAccept)->toBe($htmlAtSend);

    $draftHtml = app(RenderQuotePdf::class)->html($draftQuote->fresh(['items', 'case', 'recipientContact']));
    expect($draftHtml)->toContain('Briefkopf Neu')
        ->and($draftHtml)->toContain('Vorlage Neu für Clara Neu-Verheiratet von Studio Neu')
        ->and($draftHtml)->toContain('doc-layout-minimal');
});

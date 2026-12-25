<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GallerySet;
use App\Gallery\Notifications\GalleryPublished;
use App\Integration\Models\ApiToken;
use App\Media\Models\Asset;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Notifications\Support\NotificationPreferences;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Notifications\InvoiceSent;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Privacy\Data\RetentionPolicyData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Notifications\QuoteSent;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\GotenbergClient;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('media');
    Storage::fake('documents');
    Notification::fake();
    $this->owner = staffMember(StaffRole::Admin);
});

/** @return array{0: ClientCase, 1: Contact, 2: Contact} */
function couple(?ClientCase $case = null): array
{
    $case ??= ClientCase::factory()->create();
    $clara = Contact::factory()->create(['name' => 'Clara', 'email' => 'clara@example.test']);
    $emil = Contact::factory()->create(['name' => 'Emil', 'email' => 'emil@example.test']);
    $case->attachContact($clara, CaseContactRole::Primary);
    $case->attachContact($emil, CaseContactRole::Partner);

    return [$case, $clara, $emil];
}

function erase(Contact $contact, ?RetentionPolicyData $policy = null): void
{
    app(EraseContactDsgvo::class)($contact, policy: $policy ?? RetentionPolicyData::anonymize());
}

function roles(ClientCase $case): array
{
    return DB::table('case_contacts')->where('case_id', $case->id)->pluck('role', 'contact_id')->all();
}

function expectUnsent(Quote $quote): void
{
    expect($quote->fresh()->status)->toBe(QuoteStatus::Draft)
        ->and($quote->fresh()->sent_at)->toBeNull()
        ->and(AuditLog::query()->where('event', 'quote.sent')->exists())->toBeFalse();
    Notification::assertNothingSent();
}

it('hands the primary role to the one person left and mails them', function (RetentionPolicyData $policy) {
    StudioSettings::query()->update(['client_register' => 'informal']);
    [$case, $clara, $emil] = couple();
    erase($clara, $policy);
    $quote = Quote::factory()->for($case, 'case')->create();

    expect($case->fresh()->primaryContact()->id)->toBe($emil->id);

    $props = $this->actingAs($this->owner, 'staff')->get("/angebote/{$quote->public_id}/senden")->viewData('page')['props'];
    expect($props['recipientName'])->toBe('Emil')->and($props['blocker'])->toBeNull()->and($props['address'])->toBe('du');

    $this->post("/angebote/{$quote->public_id}/versenden", ['message' => 'Hallo Emil,'])->assertSessionHasNoErrors();

    Notification::assertSentTo($emil, QuoteSent::class);
    expect($quote->fresh()->status)->toBe(QuoteStatus::Sent);
})->with([
    'anonymised' => [fn () => RetentionPolicyData::anonymize()],
    'detached' => [fn () => RetentionPolicyData::everything()],
]);

it('blocks the send until the studio picks among several', function () {
    [$case, $clara, $emil] = couple();
    $anna = Contact::factory()->create(['name' => 'Anna']);
    $case->attachContact($anna, CaseContactRole::Payer);
    erase($clara);
    $quote = Quote::factory()->for($case, 'case')->create();

    expect(roles($case)[$clara->id])->toBe('primary');

    $this->actingAs($this->owner, 'staff')
        ->post("/angebote/{$quote->public_id}/versenden")
        ->assertSessionHasErrors(['quote' => __('crm.noPrimaryContact')]);
    expectUnsent($quote);

    $this->post("/auftraege/{$case->public_id}/hauptkontakt", ['contact' => $clara->public_id])->assertStatus(422);
    $this->post("/auftraege/{$case->public_id}/hauptkontakt", ['contact' => Contact::factory()->create()->public_id])->assertStatus(422);
    $this->post("/auftraege/{$case->public_id}/hauptkontakt", ['contact' => $emil->public_id])->assertRedirect();

    expect(roles($case))->toEqual([$anna->id => 'payer', $clara->id => 'partner', $emil->id => 'primary']);
});

it('leaves another studio\'s case alone', function () {
    [$case, $clara, $emil] = couple();
    DB::table('cases')->where('id', $case->id)->update(['tenant_id' => '00000000-0000-4000-8000-00000000dead']);

    $this->actingAs($this->owner, 'staff')
        ->post("/auftraege/{$case->public_id}/hauptkontakt", ['contact' => $emil->public_id])
        ->assertNotFound();

    expect(roles($case)[$clara->id])->toBe('primary');
});

it('names the person who cannot be mailed and writes nothing', function (Closure $arrange, string $key) {
    [$case, $clara] = couple();
    $arrange($clara);
    $quote = Quote::factory()->for($case, 'case')->create();

    $this->actingAs($this->owner, 'staff')
        ->post("/angebote/{$quote->public_id}/versenden")
        ->assertSessionHasErrors(['quote' => __($key, ['name' => 'Clara'])]);

    expectUnsent($quote);
})->with([
    'no address' => [fn (Contact $contact) => $contact->update(['email' => null]), 'crm.noEmail'],
    'unsubscribed' => [fn (Contact $contact) => app(NotificationPreferences::class)->set($contact, '*', 'mail', false), 'crm.unsubscribed'],
]);

it('answers the API with the reason and keeps the draft', function () {
    [$case, $clara] = couple();
    $clara->update(['email' => null]);
    $quote = Quote::factory()->for($case, 'case')->create();

    useSurface(Surface::API);

    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageQuotes)->create()))
        ->withHeader('Idempotency-Key', 'send-unmailable')
        ->postJson("/api/quotes/{$quote->public_id}/send")
        ->assertUnprocessable()
        ->assertJsonPath('errors.quote.0', __('crm.noEmail', ['name' => 'Clara']));

    expectUnsent($quote);
});

/** An issued invoice with its PDF on the faked disk. */
function mailInvoice()
{
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    test()->mock(GotenbergClient::class)->shouldReceive('htmlToPdf')->andReturn('%PDF-1.4 fake');

    return app(IssueInvoice::class)(invoiceablePlan())->fresh();
}

it('mails an invoice issued before the erasure to the new primary', function () {
    $invoice = mailInvoice();
    $clara = $invoice->contact;
    $emil = Contact::factory()->create(['name' => 'Emil', 'email' => 'emil@example.test']);
    $invoice->case->attachContact($emil, CaseContactRole::Partner);
    erase($clara);

    $props = $this->actingAs($this->owner, 'staff')->get("/rechnungen/{$invoice->public_id}/versenden")->viewData('page')['props'];
    expect($props['message'])->toStartWith('Hallo Emil,')->and($props['blocker'])->toBeNull();

    $this->post("/rechnungen/{$invoice->public_id}/versenden", ['subject' => 'Rechnung'])->assertRedirect('/rechnungen');

    Notification::assertSentTo($emil, InvoiceSent::class);
    expect($invoice->fresh()->sent_at)->not->toBeNull()
        ->and($invoice->fresh()->contact_id)->toBe($clara->id);
});

it('marks no invoice sent that cannot be mailed', function (Closure $arrange) {
    $invoice = mailInvoice();
    $arrange($invoice);

    $this->actingAs($this->owner, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/versenden", ['subject' => 'Rechnung'])
        ->assertSessionHasErrors('recipient');

    Notification::assertNothingSent();
    expect($invoice->fresh()->sent_at)->toBeNull()
        ->and(AuditLog::query()->where('event', 'payments.invoice.sent')->exists())->toBeFalse();
})->with([
    'own contact without address, another person available' => [function ($invoice) {
        $invoice->contact->update(['email' => null]);
        $other = Contact::factory()->create(['email' => 'emil@example.test']);
        $invoice->case->attachContact($other, CaseContactRole::Partner);
    }],
    'no project, contact erased' => [function ($invoice) {
        DB::table('invoices')->where('id', $invoice->id)->update(['case_id' => null]);
        $invoice->contact->forceFill(['dsgvo_erased_at' => now(), 'email' => null])->save();
    }],
    'client mail switched off' => [fn () => app(UpdateStudioSetting::class)('mail_clients_enabled', false)],
]);

function galleryFor(ClientCase $case): Gallery
{
    $gallery = Gallery::factory()->for($case, 'case')->create();
    Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => GallerySet::where('gallery_id', $gallery->id)->first()->id,
    ]);

    return $gallery;
}

it('offers the gallery mail to the new primary', function () {
    [$case, $clara, $emil] = couple();
    erase($clara);
    $gallery = galleryFor($case);

    $props = $this->actingAs($this->owner, 'staff')->get("/galerien/{$gallery->public_id}")->viewData('page')['props'];
    expect($props['gallery']['canMail'])->toBeTrue()->and($props['gallery']['recipient']['name'])->toBe('Emil');

    $this->post("/galerien/{$gallery->public_id}/veroeffentlichen", ['subject' => 'Galerie', 'message' => 'Hallo Emil'])
        ->assertSessionHasNoErrors();

    Notification::assertSentTo($emil, GalleryPublished::class);
});

it('does not publish a gallery whose mail has nobody to go to', function () {
    [$case, $clara] = couple();
    $clara->update(['email' => null]);
    $gallery = galleryFor($case);

    $this->actingAs($this->owner, 'staff')
        ->post("/galerien/{$gallery->public_id}/veroeffentlichen", ['subject' => 'Galerie'])
        ->assertSessionHasErrors('gallery');

    expect($gallery->fresh()->currentVersion)->toBeNull();
});

it('repairs a primary erased before this release, once', function () {
    [$stale, $clara, $emil] = couple();
    $clara->forceFill(['dsgvo_erased_at' => now()])->save();
    $empty = ClientCase::factory()->create();
    $lone = Contact::factory()->create();
    $empty->attachContact($lone, CaseContactRole::Partner);

    $migration = require database_path('migrations/2026_12_25_130000_hand_primary_over_from_erased_contacts.php');
    $migration->up();
    $migration->up();

    expect(roles($stale))->toEqual([$clara->id => 'partner', $emil->id => 'primary'])
        ->and(roles($empty))->toBe([$lone->id => 'partner']);
});

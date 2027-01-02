<?php

use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GallerySet;
use App\Media\Models\Asset;
use App\Models\StudioSettings;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Notifications\InvoiceSent;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::PORTAL);
    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update(['portal_payment_status_enabled' => true, 'tax_number' => '22/123/45678']);
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

function scopedRedeem(string $url)
{
    return test()->post('/link', ['token' => substr(strstr($url, '#'), 1)], ['X-Inertia' => 'true']);
}

/** @return array{0: Gallery, 1: Contact, 2: string} */
function galleryLink(): array
{
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create(['email' => fake()->unique()->safeEmail()]);
    $project->attachContact($contact, CaseContactRole::Primary);

    $gallery = Gallery::factory()->for($project, 'case')->create();
    Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => GallerySet::where('gallery_id', $gallery->id)->first()->id,
        'key' => 'galleries/g/a.jpg', 'filename' => 'a.jpg',
    ]);
    $gallery->fresh()->publish();

    return [$gallery->fresh(), $contact, app(IssueClientDeepLink::class)($contact, $project, DeepLinkTarget::Gallery, $gallery->public_id)->url];
}

/** @return array{0: ClientCase, 1: Invoice, 2: Contact, 3: string} */
function invoiceLink(): array
{
    Storage::fake('documents');
    Bus::fake();

    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create(['email' => fake()->unique()->safeEmail(), 'street' => 'Gartenweg 4', 'postcode' => '22765', 'city' => 'Hamburg']);
    $project->attachContact($contact, CaseContactRole::Primary);

    markBooked($project);
    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 100_000]);
    $installment = PaymentInstallment::factory()->for($plan, 'plan')->create(['amount' => 100_000, 'due_on' => now()->addWeek()->toDateString()]);
    $invoice = app(IssueInvoice::class)($installment)->fresh();

    return [$project, $invoice, $contact, app(IssueClientDeepLink::class)($contact, $project, DeepLinkTarget::Invoice, $invoice->public_id)->url];
}

it('confines a gallery link to that gallery', function () {
    [$gallery, $contact, $url] = galleryLink();

    scopedRedeem($url)->assertStatus(409)->assertHeader('X-Inertia-Location', "/galerien/{$gallery->public_id}");

    expect(auth('portal')->id())->toBe($contact->id)
        ->and(session('portal_scope_gallery'))->toBe($gallery->public_id);

    $props = $this->get("/galerien/{$gallery->public_id}")->assertOk()->viewData('page')['props'];
    expect($props['project']['id'])->toBe($gallery->case->public_id);

    $this->post("/galerien/{$gallery->public_id}/eure-auswahl/listen/herz/bild", ['key' => 'galleries/g/a.jpg'])->assertRedirect();
    expect(GalleryList::query()->where('contact_id', $contact->id)->count())->toBe(1);
});

it('ends a gallery session on any other portal route', function (string $path) {
    [$gallery, , $url] = galleryLink();
    scopedRedeem($url);

    $this->get(str_replace('{case}', $gallery->case->public_id, $path))
        ->assertRedirect('/anmelden'.($path === '/' ? '' : '?ziel='.rawurlencode(str_replace('{case}', $gallery->case->public_id, $path))));

    $this->assertGuest('portal');
})->with(['/', '/projekte/{case}', '/projekte/{case}/zahlungen']);

it('ends a gallery session on another gallery and refuses writes elsewhere', function () {
    [$gallery, , $url] = galleryLink();
    [$other] = galleryLink();
    scopedRedeem($url);

    $this->post('/nachrichten', ['body' => 'Hallo'])->assertNotFound();

    scopedRedeem($url);
    $this->get("/galerien/{$other->public_id}")->assertRedirect();
    $this->assertGuest('portal');
});

it('keeps a full sign-in whole when a gallery link is opened in it', function () {
    [$gallery, $contact, $url] = galleryLink();

    $this->actingAs($contact, 'portal');
    scopedRedeem($url)->assertHeader('X-Inertia-Location', "/galerien/{$gallery->public_id}");

    expect(session('portal_scope_gallery'))->toBeNull();
});

it('opens an invoice link to the invoice and its payment only', function () {
    [$project, $invoice, $contact, $url] = invoiceLink();
    $path = "/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}";

    scopedRedeem($url)->assertStatus(409)->assertHeader('X-Inertia-Location', $path);
    expect(auth('portal')->id())->toBe($contact->id)
        ->and(session('portal_scope_invoice'))->toBe($invoice->public_id);

    $this->get($path)->assertOk();

    $overview = "/projekte/{$project->public_id}/zahlungen";
    $this->get($overview)->assertRedirect('/anmelden?ziel='.rawurlencode($overview));
    $this->assertGuest('portal');
});

it('starts a checkout for this invoice\'s rate and for no other', function () {
    [$project, $invoice, , $url] = invoiceLink();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_publishable_key' => 'pk_test_abc123',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
    ]);
    Cache::store('redis')->flush();
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([[
        'status' => 200,
        'body' => ['id' => 'cs_test_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1', 'status' => 'open', 'payment_status' => 'unpaid', 'amount_total' => 100000, 'mode' => 'payment'],
    ]]));
    $sibling = PaymentInstallment::factory()->for($project->paymentPlan, 'plan')->create(['amount' => 500]);

    scopedRedeem($url);
    $this->post("/projekte/{$project->public_id}/zahlungen/{$invoice->installments->first()->public_id}/jetzt-zahlen")
        ->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_1');

    $this->post("/projekte/{$project->public_id}/zahlungen/{$sibling->public_id}/jetzt-zahlen")->assertNotFound();
    $this->assertGuest('portal');
});

it('sends an old invoice link through the sign-in to the invoice', function () {
    [$project, $invoice, , $url] = invoiceLink();
    $path = "/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}";

    $this->travel(8)->days();

    scopedRedeem($url)->assertStatus(409)->assertHeader('X-Inertia-Location', '/anmelden?ziel='.rawurlencode($path));
    $this->assertGuest('portal');
});

it('goes straight to the invoice for a client already signed in', function () {
    [$project, $invoice, $contact, $url] = invoiceLink();
    $this->travel(8)->days();

    $this->actingAs($contact, 'portal');
    scopedRedeem($url)->assertHeader('X-Inertia-Location', "/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}");
});

it('honours the studio\'s age limit', function () {
    [, , , $url] = invoiceLink();
    StudioSettings::query()->first()->update(['portal_invoice_link_days' => 3]);
    Cache::store('redis')->flush();

    $this->travel(2)->days();
    scopedRedeem($url)->assertHeader('X-Inertia-Location', '/projekte/'.ClientCase::sole()->public_id.'/zahlungen/'.Invoice::sole()->public_id);
    expect(auth('portal')->check())->toBeTrue();

    $this->flushSession();
    app('auth')->forgetGuards();
    $this->travel(2)->days();
    scopedRedeem($url);
    $this->assertGuest('portal');
});

it('refuses gallery and invoice links once the contact leaves the case', function (string $kind) {
    [$contact, $url] = $kind === 'gallery' ? array_slice(galleryLink(), 1) : array_slice(invoiceLink(), 2);

    ClientCase::sole()->contacts()->detach($contact->id);

    scopedRedeem($url)->assertHeader('X-Inertia-Location', '/link/abgelaufen');
    $this->assertGuest('portal');
})->with(['gallery', 'invoice']);

it('switches cleanly from a gallery session to an invoice link on the same project', function () {
    [$project, $invoice, $contact, $invoiceUrl] = invoiceLink();
    $gallery = Gallery::factory()->for($project, 'case')->create();
    Asset::factory()->create([
        'gallery_id' => $gallery->id,
        'gallery_set_id' => GallerySet::where('gallery_id', $gallery->id)->first()->id,
        'key' => 'galleries/g/switch.jpg', 'filename' => 'switch.jpg',
    ]);
    $gallery->fresh()->publish();
    $galleryUrl = app(IssueClientDeepLink::class)($contact, $project, DeepLinkTarget::Gallery, $gallery->public_id)->url;

    scopedRedeem($galleryUrl)->assertStatus(409)->assertHeader('X-Inertia-Location', "/galerien/{$gallery->public_id}");
    $this->get("/galerien/{$gallery->public_id}")->assertOk();

    $invoicePath = "/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}";
    scopedRedeem($invoiceUrl)->assertStatus(409)->assertHeader('X-Inertia-Location', $invoicePath);
    $this->get($invoicePath)->assertOk();
    expect(session('portal_scope_gallery'))->toBeNull()
        ->and(session('portal_scope_invoice'))->toBe($invoice->public_id);
});

/** The mail link's own page for an invoice the portal itself does not show. */
function linkedPath(Invoice $invoice): string
{
    $link = ClientDeepLink::query()->where('target_id', $invoice->public_id)->sole();

    return "/link/{$link->public_id}/rechnung";
}

function lockPortal(string $how, ClientCase $project, Contact $contact): void
{
    match ($how) {
        'hidden project' => $project->update(['portal_visible' => false]),
        'status off for the studio' => StudioSettings::query()->first()->update(['portal_payment_status_enabled' => false]),
        'status off for the contact' => $contact->forceFill(['portal_overrides' => ['payment_status' => false]])->save(),
    };
    Cache::store('redis')->flush();
}

it('opens the invoice behind the mail link when the portal does not show it', function (string $how) {
    [$project, $invoice, $contact, $url] = invoiceLink();
    lockPortal($how, $project, $contact);
    $path = linkedPath($invoice);
    Storage::disk('documents')->put('invoices/linked.pdf', '%PDF');
    $invoice->update(['pdf_path' => 'invoices/linked.pdf']);

    scopedRedeem($url)->assertStatus(409)->assertHeader('X-Inertia-Location', $path);

    $props = $this->get($path)->assertOk()->viewData('page')['props'];
    expect($props['invoice']['id'])->toBe($invoice->public_id)
        ->and($props['payInstallmentId'])->toBeNull()
        ->and($props['linkedBase'])->toBe($path);
    $this->get("{$path}/pdf")->assertOk();
    $this->get("/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}")->assertNotFound();
})->with(['hidden project', 'status off for the studio', 'status off for the contact']);

it('leads from the button of the mail to the invoice of a hidden project', function () {
    [$project, $invoice, $contact, $url] = invoiceLink();
    lockPortal('hidden project', $project, $contact);
    $link = app(IssueClientDeepLink::class)($contact, $project, DeepLinkTarget::Invoice, $invoice->public_id);
    $button = (new InvoiceSent($invoice, 'Rechnung', null, $link))->toMail($contact)->actionUrl;

    $path = scopedRedeem($button)->headers->get('X-Inertia-Location');

    expect($this->get($path)->assertOk()->viewData('page')['props']['invoice']['number'])->toBe($invoice->number);
});

it('comes back to the linked invoice after the sign-in', function () {
    [$project, $invoice, $contact, $url] = invoiceLink();
    lockPortal('hidden project', $project, $contact);
    $path = linkedPath($invoice);
    $this->travel(8)->days();

    scopedRedeem($url)->assertHeader('X-Inertia-Location', '/anmelden?ziel='.rawurlencode($path));

    $this->actingAs($contact, 'portal');
    scopedRedeem($url)->assertHeader('X-Inertia-Location', $path);
    $this->get($path)->assertOk();
});

it('answers 404 for a link that is not this invoice link', function () {
    [$project, $invoice, $contact] = invoiceLink();
    [$otherProject, $otherInvoice, $otherContact] = invoiceLink();
    [$gallery] = galleryLink();
    lockPortal('hidden project', $project, $contact);
    lockPortal('hidden project', $otherProject, $otherContact);
    $quote = app(IssueClientDeepLink::class)($contact, $project, DeepLinkTarget::Quote);
    $foreign = linkedPath($otherInvoice);
    $wrongTarget = '/link/'.ClientDeepLink::query()->latest('id')->where('target', DeepLinkTarget::Quote)->sole()->public_id.'/rechnung';

    $this->actingAs($contact, 'portal');

    foreach ([$foreign, "{$foreign}/pdf", $wrongTarget, "{$wrongTarget}/pdf"] as $path) {
        $this->get($path)->assertNotFound();
    }
});

it('opens nothing else with the session of an invoice link', function () {
    [$project, $invoice, $contact, $url] = invoiceLink();
    $second = app(IssueInvoice::class)(PaymentInstallment::factory()->for($project->paymentPlan, 'plan')->create(['amount' => 500]))->fresh();
    app(IssueClientDeepLink::class)($contact, $project, DeepLinkTarget::Invoice, $second->public_id);
    [$otherProject, $otherInvoice, $otherContact] = invoiceLink();
    lockPortal('hidden project', $project, $contact);
    scopedRedeem($url);

    $this->get(linkedPath($second))->assertNotFound();
    $this->get(linkedPath($otherInvoice))->assertNotFound();
    $this->get("/projekte/{$project->public_id}/angebot")->assertRedirect();
    $this->assertGuest('portal');
});

it('does not let another mail link session read an invoice link it never opened', function () {
    [$project, $invoice, $contact] = invoiceLink();
    lockPortal('hidden project', $project, $contact);
    $form = app(IssueClientDeepLink::class)($contact, $project, DeepLinkTarget::Message);
    scopedRedeem($form->url);

    $this->get(linkedPath($invoice))->assertNotFound();
});

it('opens only the credit notes of the linked invoice', function () {
    [$project, $invoice, $contact, $url] = invoiceLink();
    [, $otherInvoice] = invoiceLink();
    [$note, $otherNote] = collect([$invoice, $otherInvoice])->map(function (Invoice $one) {
        $one->installments->first()->forceFill(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => today()])->save();

        return app(IssueCreditNote::class)($one->fresh(), 100, 'x');
    });
    lockPortal('hidden project', $project, $contact);
    $path = linkedPath($invoice);
    scopedRedeem($url);

    $props = $this->get($path)->assertOk()->viewData('page')['props'];
    expect(array_column($props['invoice']['creditNotes'], 'id'))->toBe([$note->public_id]);
    $this->get("{$path}/gutschrift/{$otherNote->public_id}")->assertNotFound();
});

it('shows a cancelled invoice as cancelled behind its link', function () {
    [$project, $invoice, $contact, $url] = invoiceLink();
    app(CancelInvoice::class)($invoice, CancellationKind::Correction, 'x');
    lockPortal('hidden project', $project, $contact);
    $path = linkedPath($invoice);
    scopedRedeem($url);

    $props = $this->get($path)->assertOk()->viewData('page')['props'];
    expect($props['invoice']['status'])->toBe('cancelled')
        ->and($props['payInstallmentId'])->toBeNull();
    $this->get("{$path}/pdf")->assertNotFound();
});

it('closes the linked invoice with the link', function (string $how) {
    [$project, $invoice, $contact, $url] = invoiceLink();
    lockPortal('hidden project', $project, $contact);
    $path = linkedPath($invoice);
    scopedRedeem($url);

    match ($how) {
        'revoked' => ClientDeepLink::query()->update(['revoked_at' => now()]),
        'new address' => $contact->update(['email' => 'neu@beispiel.de']),
        'left the project' => $project->contacts()->detach($contact->id),
    };

    foreach ([$path, "{$path}/pdf"] as $url) {
        expect($this->get($url)->status())->toBeIn([302, 404]);
    }
})->with(['revoked', 'new address', 'left the project']);

it('offers a new link once the linked invoice has run out', function () {
    [$project, $invoice, $contact] = invoiceLink();
    lockPortal('hidden project', $project, $contact);
    $path = linkedPath($invoice);
    $this->travel(31)->days();
    $this->actingAs($contact, 'portal');

    $this->get($path)->assertRedirect('/link/abgelaufen');
    $this->get("{$path}/pdf")->assertRedirect('/link/abgelaufen');
});

it('does not send an imported invoice to a page that is not there', function () {
    [$project, $invoice, $contact, $url] = invoiceLink();
    $invoice->forceFill(['imported_at' => now()])->save();

    scopedRedeem($url)->assertHeader('X-Inertia-Location', "/projekte/{$project->public_id}");
});

/**
 * A Schlussrechnung with its deposit invoice, and the link to it.
 *
 * @return array{0: ClientCase, 1: Invoice, 2: Invoice, 3: Contact, 4: string}
 */
function finalInvoiceLink(): array
{
    Storage::fake('documents');
    Bus::fake();

    [$first, $last] = taxedPlan(['standard' => 100_000], [30_000, 70_000]);
    $project = $first->plan->case;
    $project->update(['portal_visible' => true, 'name' => 'Geheimauftrag Weber']);
    $contact = $project->primaryContact();
    $contact->forceFill(['email' => fake()->unique()->safeEmail()])->save();
    $deposit = app(IssueInvoice::class)($first)->fresh();
    $invoice = app(IssueInvoice::class)($last->fresh())->fresh();

    return [$project->fresh(), $invoice, $deposit, $contact, app(IssueClientDeepLink::class)($contact, $project, DeepLinkTarget::Invoice, $invoice->public_id)->url];
}

it('shows no other invoice behind the mail link until the client signs in', function (bool $hidden) {
    [$project, $invoice, $deposit, $contact, $url] = finalInvoiceLink();
    if ($hidden) {
        lockPortal('hidden project', $project, $contact);
    }
    Storage::disk('documents')->put('invoices/final.pdf', '%PDF');
    $invoice->update(['pdf_path' => 'invoices/final.pdf']);

    $path = scopedRedeem($url)->headers->get('X-Inertia-Location');
    $props = $this->get($path)->assertOk()->viewData('page')['props'];

    expect(json_encode($props['invoice']))->not->toContain($deposit->number)
        ->and($props['invoice']['deposits'])->toHaveCount(1)
        ->and($props['invoice']['deposits'][0]['gross'])->toBe("300,00\u{00A0}€")
        ->and($props['invoice']['deposits'][0]['number'])->toBe('')
        ->and($props['invoice']['deposits'][0]['date'])->toBe('')
        ->and($props['showSwitcher'])->toBeFalse();

    $pdf = $hidden ? "{$path}/pdf" : "{$path}/rechnung";
    $this->get($pdf)->assertRedirect('/anmelden?ziel='.rawurlencode($pdf));
    $this->assertGuest('portal');

    $this->actingAs($contact, 'portal');
    session()->flush();
    expect($this->get($path)->assertOk()->viewData('page')['props']['invoice']['deposits'][0]['number'])->toBe($deposit->number);
    $this->get($pdf)->assertOk();
})->with(['visible project' => false, 'hidden project' => true]);

it('says how to pay without a button and nothing else about a hidden project', function () {
    [$project, $invoice, $contact, $url] = invoiceLink();
    StudioSettings::query()->first()->update(['bank_iban' => 'DE02120300000000202051', 'payments_stripe_enabled' => true]);
    $project->update(['name' => 'Geheimauftrag Weber']);
    lockPortal('hidden project', $project, $contact);

    scopedRedeem($url);
    $props = $this->get(linkedPath($invoice))->assertOk()->viewData('page')['props'];

    expect($props['payInstallmentId'])->toBeNull()
        ->and($props['invoice']['paymentLines'])->toContain('IBAN DE02120300000000202051', "Verwendungszweck {$invoice->number}")
        ->and($props['project'])->toBeNull()
        ->and(json_encode($props))->not->toContain('Geheimauftrag')
        ->and(json_encode($props))->not->toContain($project->public_id);
});

it('returns from the checkout of a mail link to its invoice', function (string $status) {
    [$project, $invoice, , $url] = invoiceLink();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_publishable_key' => 'pk_test_abc123',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
    ]);
    Cache::store('redis')->flush();
    $stripe = new FakeStripeHttpClient([[
        'status' => 200,
        'body' => ['id' => 'cs_test_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1', 'status' => 'open', 'payment_status' => 'unpaid', 'amount_total' => 100000, 'mode' => 'payment'],
    ]]);
    ApiRequestor::setHttpClient($stripe);
    $path = "/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}";

    scopedRedeem($url);
    $this->post("/projekte/{$project->public_id}/zahlungen/{$invoice->installments->first()->public_id}/jetzt-zahlen")->assertRedirect();

    $params = $stripe->requests[0]['params'];
    expect($params['success_url'])->toEndWith("{$path}?status=success&session_id={CHECKOUT_SESSION_ID}")
        ->and($params['cancel_url'])->toEndWith("{$path}?status=cancelled");

    expect($this->get("{$path}?status={$status}")->assertOk()->viewData('page')['props']['paymentStatus'])->toBe($status);
})->with(['success', 'cancelled']);

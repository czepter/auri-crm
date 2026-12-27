<?php

use App\Catalog\Models\Package;
use App\Catalog\Models\ServiceSuggestion;
use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GallerySet;
use App\Media\Models\Asset;
use App\Models\StudioSettings;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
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
    $this->get("/projekte/{$project->public_id}/zahlungen?status=success")->assertOk();

    $this->get("/projekte/{$project->public_id}/angebot")->assertRedirect('/anmelden?ziel='.rawurlencode("/projekte/{$project->public_id}/angebot"));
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

it('refuses service suggestions and new service inquiries inside a project-scoped session', function () {
    StudioSettings::query()->first()->update(['portal_offers_enabled' => true]);
    Cache::store('redis')->flush();

    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create(['email' => fake()->unique()->safeEmail()]);
    $project->attachContact($contact, CaseContactRole::Primary);

    $package = Package::factory()->create(['portal_offered' => true, 'portal_requires_date' => false]);
    ServiceSuggestion::create(['contact_id' => $contact->id, 'package_id' => $package->id, 'note' => 'Persönlicher Vorschlag']);

    $url = app(IssueClientDeepLink::class)($contact, $project, DeepLinkTarget::Quote)->url;

    scopedRedeem($url)->assertStatus(409);
    expect(session('portal_scope_case'))->toBe($project->public_id)
        ->and(session('portal_scope_gallery'))->toBeNull()
        ->and(session('portal_scope_invoice'))->toBeNull();

    $this->get("/leistungen/{$package->public_id}")
        ->assertRedirect('/anmelden?ziel='.rawurlencode("/leistungen/{$package->public_id}"));
    $this->assertGuest('portal');

    $url2 = app(IssueClientDeepLink::class)($contact, $project, DeepLinkTarget::Quote)->url;
    scopedRedeem($url2);

    $this->post("/leistungen/{$package->public_id}/anfragen", ['text' => 'Bitte buchen'])
        ->assertNotFound();
    $this->assertGuest('portal');
    expect(ClientCase::count())->toBe(1);
});

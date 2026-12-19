<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GallerySet;
use App\Media\Models\Asset;
use App\Models\StudioSettings;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::PORTAL);
    StudioSettings::current()->forceFill(['portal_payment_status_enabled' => true])->save();
    StudioSettings::forgetCurrent();
});

/** @return array{0: Gallery, 1: Contact, 2: Invoice} */
function galleryWithOpenInvoice(string $rule): array
{
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);

    $gallery = Gallery::factory()->for($project, 'case')->create(['download_rule' => $rule]);
    $set = GallerySet::where('gallery_id', $gallery->id)->first();
    Asset::factory()->create(['gallery_id' => $gallery->id, 'gallery_set_id' => $set->id, 'key' => 'galleries/g/a.jpg', 'filename' => 'a.jpg']);
    $gallery->fresh()->publish();

    $invoice = Invoice::query()->forceCreate(['number' => 'R-'.$project->id, 'case_id' => $project->id, 'issued_at' => now()]);
    $plan = PaymentPlan::query()->create(['case_id' => $project->id, 'total' => 329050]);
    PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 329050,
        'paid_amount' => 0,
        'invoice_id' => $invoice->id,
        'status' => PaymentInstallmentStatus::Invoiced,
    ]);

    return [$gallery->fresh(), $contact, $invoice];
}

it('names the open invoice and links it for the couple', function () {
    [$gallery, $contact, $invoice] = galleryWithOpenInvoice('after_payment');

    $props = $this->actingAs($contact, 'portal')->get("/galerien/{$gallery->public_id}")->assertOk()->viewData('page')['props'];

    expect($props['openInvoice'])->toBe([
        'amount' => 329050,
        'url' => rtrim((string) config('portal.url'), '/')."/projekte/{$gallery->case->public_id}/zahlungen/{$invoice->public_id}",
    ]);
});

it('shows no banner to a guest or when downloads are open', function () {
    [$gallery, $contact] = galleryWithOpenInvoice('after_payment');
    expect($this->get("/galerien/{$gallery->public_id}")->viewData('page')['props']['openInvoice'])->toBeNull();

    [$open, $client] = galleryWithOpenInvoice('open');
    expect($this->actingAs($client, 'portal')->get("/galerien/{$open->public_id}")->viewData('page')['props']['openInvoice'])->toBeNull();
});

it('links no invoice while the portal hides payments', function () {
    StudioSettings::current()->forceFill(['portal_payment_status_enabled' => false])->save();
    StudioSettings::forgetCurrent();
    [$gallery, $contact] = galleryWithOpenInvoice('after_payment');

    $props = $this->actingAs($contact, 'portal')->get("/galerien/{$gallery->public_id}")->viewData('page')['props'];

    expect($props['openInvoice'])->toBeNull()->and($props['payUrl'])->toBeNull();
});

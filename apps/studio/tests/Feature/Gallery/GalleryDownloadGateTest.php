<?php

use App\Crm\Models\ClientCase;
use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Support\GalleryDownloadGate;
use App\Models\User;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function invoiceOn(ClientCase $case, bool $paid): Invoice
{
    static $number = 0;

    $invoice = Invoice::query()->forceCreate(['number' => 'R-'.++$number, 'case_id' => $case->id, 'issued_at' => now()]);
    $plan = PaymentPlan::query()->firstOrCreate(['case_id' => $case->id], ['total' => 0]);
    $plan->update(['total' => $plan->total + 1000]);
    PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 1000,
        'invoice_id' => $invoice->id,
        'status' => $paid ? PaymentInstallmentStatus::Paid : PaymentInstallmentStatus::Invoiced,
    ]);

    return $invoice;
}

it('opens downloads for the open rule and closes them for off', function () {
    $gallery = Gallery::factory()->create(['download_rule' => 'open']);
    expect(GalleryDownloadGate::allows($gallery))->toBeTrue();

    $gallery->update(['download_rule' => 'off']);
    expect(GalleryDownloadGate::allows($gallery))->toBeFalse()
        ->and($gallery->downloads_enabled)->toBeFalse();
});

it('holds an after_payment gallery shut until the chosen invoice is paid', function () {
    $gallery = Gallery::factory()->create(['download_rule' => 'after_payment']);
    $open = invoiceOn($gallery->case, paid: false);
    $paid = invoiceOn($gallery->case, paid: true);

    $gallery->update(['download_invoice_id' => $open->id]);
    expect(GalleryDownloadGate::allows($gallery->fresh()))->toBeFalse()
        ->and(GalleryDownloadGate::invoiceToPay($gallery->fresh())->is($open))->toBeTrue();

    $gallery->update(['download_invoice_id' => $paid->id]);
    expect(GalleryDownloadGate::allows($gallery->fresh()))->toBeTrue();
});

it('needs every invoice of the project paid when none is chosen, and at least one to exist', function () {
    $gallery = Gallery::factory()->create(['download_rule' => 'after_payment']);
    expect(GalleryDownloadGate::allows($gallery))->toBeFalse();

    invoiceOn($gallery->case, paid: true);
    expect(GalleryDownloadGate::allows($gallery->fresh()))->toBeTrue();

    $late = invoiceOn($gallery->case, paid: false);
    expect(GalleryDownloadGate::allows($gallery->fresh()))->toBeFalse();

    $late->forceFill(['cancelled_at' => now()])->save();
    expect(GalleryDownloadGate::allows($gallery->fresh()))->toBeTrue();
});

function unbilledRate(ClientCase $case): PaymentInstallment
{
    $plan = PaymentPlan::query()->firstOrCreate(['case_id' => $case->id], ['total' => 0]);

    return PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 2500,
        'invoice_id' => null,
        'status' => PaymentInstallmentStatus::Scheduled,
    ]);
}

it('keeps an after_payment gallery shut while a plan rate has no invoice, even with every issued invoice paid', function () {
    $gallery = Gallery::factory()->create(['download_rule' => 'after_payment']);
    invoiceOn($gallery->case, paid: true);
    $rest = unbilledRate($gallery->case);

    expect(GalleryDownloadGate::allows($gallery->fresh()))->toBeFalse()
        ->and(GalleryDownloadGate::invoiceToPay($gallery->fresh()))->toBeNull()
        ->and(GalleryDownloadGate::unbilled($gallery->fresh())->is($rest))->toBeTrue();

    $rest->update(['status' => PaymentInstallmentStatus::Paid]);
    expect(GalleryDownloadGate::allows($gallery->fresh()))->toBeTrue()
        ->and(GalleryDownloadGate::unbilled($gallery->fresh()))->toBeNull();
});

it('answers 403 on the guest download request while payment is outstanding', function () {
    useSurface(Surface::API);
    $gallery = Gallery::factory()->create(['download_rule' => 'after_payment']);
    GalleryVersion::factory()->for($gallery)->create();
    invoiceOn($gallery->case, paid: false);

    $payload = ['email' => 'anna@example.test', 'size' => 'web'];

    $this->postJson("/api/galleries/{$gallery->public_id}/download/link", $payload)->assertForbidden();

    Invoice::query()->where('case_id', $gallery->case_id)->get()
        ->each(fn (Invoice $invoice) => $invoice->installments()->update(['status' => PaymentInstallmentStatus::Paid]));

    $this->postJson("/api/galleries/{$gallery->public_id}/download/link", $payload)->assertStatus(202);
});

it('refuses an invoice of another project and an empty size list', function () {
    $this->actingAs(User::factory()->withMfa()->create(['role' => StaffRole::Admin]), 'staff');
    $gallery = Gallery::factory()->create();
    $foreign = invoiceOn(Gallery::factory()->create()->case, paid: false);

    $this->patch("/galerien/{$gallery->public_id}", ['download_invoice_id' => $foreign->public_id])->assertSessionHasErrors('download_invoice_id');
    $this->patch("/galerien/{$gallery->public_id}", ['download_sizes' => []])->assertSessionHasErrors('download_sizes');
});

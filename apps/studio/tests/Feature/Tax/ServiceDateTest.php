<?php

use App\Crm\Models\ClientCase;
use App\Crm\Models\Shoot;
use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Notifications\InvoiceSent;
use App\Payments\Support\InvoiceDocument;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Payments\Support\ServiceDate;
use App\Settings\Actions\UpdateStudioSetting;
use App\Tax\Enums\TaxCategory;
use App\Tax\Models\TaxRate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    app()->bind(ServiceDate::class, ServiceDate::class);
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

function datedInvoice(ClientCase $project, array $attributes = []): Invoice
{
    return app(IssueInvoice::class)->positions($project->primaryContact(), $project, [
        ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 10_000],
    ], '2026-09-01', $attributes)->fresh(['items', 'installments', 'case', 'contact']);
}

function withShoot(ClientCase $project, string $date): void
{
    Shoot::query()->where('case_id', $project->id)->delete();
    Shoot::factory()->create(['case_id' => $project->id, 'date' => $date, 'is_primary' => true]);
}

function withDelivery(ClientCase $project, string $date): void
{
    $gallery = Gallery::factory()->create(['case_id' => $project->id, 'shoot_id' => null]);
    $gallery->versions()->create(['version' => 1, 'assets' => [], 'published_at' => $date]);
}

it('dates the service by the delivery, then the shoot', function () {
    $delivered = anotherBookedProject();
    withShoot($delivered, '2026-07-01');
    withDelivery($delivered, '2026-08-05 12:00:00');
    $shot = anotherBookedProject();
    withShoot($shot, '2026-07-02');
    $bare = anotherBookedProject();
    Shoot::query()->where('case_id', $bare->id)->delete();

    expect(datedInvoice($delivered)->service_on->toDateString())->toBe('2026-08-05')
        ->and(datedInvoice($shot)->service_on->toDateString())->toBe('2026-07-02')
        ->and(fn () => datedInvoice($bare))->toThrow(ValidationException::class)
        ->and(datedInvoice($bare, ['service_on' => '2026-08-12'])->service_on->toDateString())->toBe('2026-08-12');
});

it('asks for the date of service on a rate and on a free invoice', function () {
    [$rate] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    Shoot::query()->where('case_id', $rate->plan->case_id)->delete();
    $admin = staffMember(StaffRole::Admin);

    $this->actingAs($admin, 'staff')->post("/raten/{$rate->public_id}/rechnung")->assertSessionHasErrors('service_on');
    $this->post('/rechnungen', [
        'contact_id' => $rate->plan->case->primaryContact()->public_id,
        'due_on' => '2026-09-01',
        'items' => [['title' => 'Druck', 'quantity' => 1, 'unit_price' => 10_000]],
    ])->assertSessionHasErrors('service_on');
    expect(Invoice::query()->count())->toBe(0);

    $this->post("/raten/{$rate->public_id}/rechnung", ['service_on' => '2026-09-12'])->assertSessionHasNoErrors();

    expect(Invoice::query()->sole()->service_on->toDateString())->toBe('2026-09-12');
});

it('lets the studio set the date of service and prints it', function () {
    $project = anotherBookedProject();
    withShoot($project, '2026-07-01');

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post('/rechnungen', [
        'case_id' => $project->public_id,
        'service_on' => '2026-08-10',
        'due_on' => '2026-09-01',
        'items' => [['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 10_000]],
    ])->assertSessionHasNoErrors();

    $invoice = Invoice::query()->latest('id')->firstOrFail();

    expect($invoice->service_on->toDateString())->toBe('2026-08-10')
        ->and(app(InvoiceMergeData::class)->forInvoice($invoice)['invoice']['servicePeriod'])->toBe('10.08.2026');
});

it('takes the rate of the date of service, not of the shoot', function () {
    TaxRate::create(['category' => TaxCategory::Standard, 'rate' => 1900, 'valid_from' => '1970-01-01']);
    TaxRate::create(['category' => TaxCategory::Standard, 'rate' => 2100, 'valid_from' => '2026-08-01']);
    $project = anotherBookedProject();
    withShoot($project, '2026-07-01');
    withDelivery($project, '2026-08-05 12:00:00');

    expect(InvoiceFigures::forInvoice(datedInvoice($project))->rates[0]['rate'])->toBe(2100)
        ->and(InvoiceFigures::forInvoice(datedInvoice($project, ['service_on' => '2026-07-31']))->rates[0]['rate'])->toBe(1900);
});

it('prints no date of service in a preview while the field is empty', function () {
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');

    $html = $this->post('/rechnungen/vorschau', [
        'issued_on' => '2026-08-20',
        'contact' => ['name' => 'Lena Vogt'],
        'items' => [['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 10_000]],
    ])->assertOk()->getContent();

    expect(preg_match('/Leistungszeitraum.{0,200}20\.08\.2026/s', $html))->toBe(0);
});

it('hands the form the date of service of a project picked in the search', function () {
    $project = anotherBookedProject();
    withShoot($project, '2026-07-02');
    $project->paymentPlan?->delete();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get("/rechnungen/neu?projekt={$project->public_id}")
        ->assertInertia(fn ($page) => $page->where("serviceDates.{$project->public_id}", '2026-07-02'));
});

it('prints the payment day only on an invoice written ahead of the service', function (int $rate, string $serviceOn, ?string $paidOn, string $label, string $printed) {
    $rates = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    if ($paidOn !== null) {
        $rates[$rate]->forceFill(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => $paidOn])->save();
    }
    if ($rate === 1) {
        app(IssueInvoice::class)($rates[0], null, ['service_on' => $serviceOn]);
    }
    $invoice = app(IssueInvoice::class)($rates[$rate]->fresh(), null, ['service_on' => $serviceOn])
        ->fresh(['items', 'installments', 'case', 'contact']);
    $data = app(InvoiceMergeData::class)->forInvoice($invoice);
    $rows = InvoiceDocument::forInvoice($invoice, $data)->metaRows;

    expect($rows)->toContain([$label, $printed])
        ->and(array_column($rows, 0))->not->toContain($label === 'Zahlungseingang' ? 'Leistungszeitraum' : 'Zahlungseingang');
})->with([
    'deposit paid before the service' => [0, '2026-09-12', '2026-08-10', 'Zahlungseingang', '10.08.2026'],
    'deposit paid after the service' => [0, '2026-08-01', '2026-08-10', 'Leistungszeitraum', '01.08.2026'],
    'final rate paid after the service' => [1, '2026-08-01', '2026-08-10', 'Leistungszeitraum', '01.08.2026'],
    'paid on the day of the invoice' => [0, '2026-09-12', '2026-08-20', 'Leistungszeitraum', '12.09.2026'],
    'unpaid' => [0, '2026-09-12', null, 'Leistungszeitraum', '12.09.2026'],
]);

it('keeps the label of a snapshot taken without one', function () {
    $invoice = datedInvoice(anotherBookedProject(), ['service_on' => '2026-08-10']);
    $data = app(InvoiceMergeData::class)->forInvoice($invoice);
    unset($data['invoice']['receivedOn']);

    expect(InvoiceDocument::forInvoice($invoice, $data)->metaRows)->toContain(['Leistungszeitraum', '10.08.2026']);
});

it('dates a credit note by the date of service of its invoice', function () {
    $project = anotherBookedProject();
    $invoice = datedInvoice($project, ['service_on' => '2026-08-10']);
    Shoot::query()->where('case_id', $project->id)->delete();
    $note = CreditNote::create(['invoice_id' => $invoice->id, 'number' => 'GS-1', 'amount' => 100, 'reason' => 'x', 'issued_at' => now()]);

    expect(app(InvoiceMergeData::class)->forInvoice($invoice, $note)['creditNote']['servicePeriod'])->toBe('10.08.2026');
});

it('keeps the date of service in the merge field when the header prints the payment day', function () {
    [$rate] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    $rate->forceFill(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => '2026-08-10'])->save();
    $invoice = app(IssueInvoice::class)($rate->fresh(), null, ['service_on' => '2026-09-12', 'intro' => 'Leistungszeitraum: {{ invoice.servicePeriod }}'])
        ->fresh(['items', 'installments', 'case', 'contact']);

    $document = InvoiceDocument::forInvoice($invoice, app(InvoiceMergeData::class)->forInvoice($invoice));

    expect($document->intro)->toContain('Leistungszeitraum: 12.09.2026')
        ->and($document->metaRows)->toContain(['Zahlungseingang', '10.08.2026'])
        ->and(InvoiceSent::mergeData($invoice)['invoice']['servicePeriod'])->toBe('12.09.2026');
});

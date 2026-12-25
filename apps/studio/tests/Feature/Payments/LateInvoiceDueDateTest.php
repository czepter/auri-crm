<?php

use App\Automation\Models\AutomationRun;
use App\Automation\Support\WorkflowAnchors;
use App\Automation\Support\WorkflowPlaceholders;
use App\Documents\Support\DocumentMergeData;
use App\Enums\StaffRole;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Data\PortalPaymentPlanData;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\InvoiceMergeData;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Bus::fake();
    Storage::fake('documents');
    $this->travelTo('2026-08-01 10:00:00');
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    $this->admin = staffMember(StaffRole::Admin);
    $this->actingAs($this->admin, 'staff');
    // Due 2026-09-01.
    $this->rate = invoiceablePlan();
});

function issueRate(PaymentInstallment $rate, array $body = []): Invoice
{
    test()->post('/rechnungen', [
        'case_id' => $rate->plan->case->public_id,
        'items' => [['title' => 'Anzahlung', 'installment_id' => $rate->public_id]],
        ...$body,
    ])->assertSessionHasNoErrors();

    return $rate->fresh()->invoice;
}

it('pays a rate billed after its date by the payment term from the invoice date, and keeps its date otherwise', function (string $issuedOn, string $payableOn) {
    $this->travelTo("{$issuedOn} 10:00:00");

    $invoice = app(IssueInvoice::class)($this->rate);
    $rate = $this->rate->fresh();

    expect($rate->due_on->toDateString())->toBe('2026-09-01')
        ->and($rate->payableOn()->toDateString())->toBe($payableOn)
        ->and($invoice->fresh()->dueOn()->toDateString())->toBe($payableOn)
        ->and($rate->isLate())->toBeFalse()
        ->and($invoice->fresh()->status())->toBe('open');
})->with([
    'rate after the invoice date' => ['2026-08-28', '2026-09-01'],
    'rate on the invoice date' => ['2026-09-01', '2026-09-01'],
    'rate before the invoice date' => ['2026-09-05', '2026-09-19'],
]);

it('reads the studio\'s own payment term', function () {
    app(UpdateStudioSetting::class)('payment_term_days', 30, null);
    $this->travelTo('2026-09-05 10:00:00');

    app(IssueInvoice::class)($this->rate);

    expect($this->rate->fresh()->payableOn()->toDateString())->toBe('2026-10-05');
});

it('gives a late rate and a rate before the new date on the same invoice the later date together', function () {
    $this->travelTo('2026-09-25 10:00:00');
    $second = $this->rate->plan->installments()->where('id', '!=', $this->rate->id)->sole();

    $invoice = issueRate($this->rate, ['items' => [
        ['title' => 'Anzahlung', 'installment_id' => $this->rate->public_id],
        ['title' => 'Restzahlung', 'installment_id' => $second->public_id],
    ]]);

    expect($this->rate->fresh()->payableOn()->toDateString())->toBe('2026-10-09')
        ->and($second->fresh()->payableOn()->toDateString())->toBe('2026-10-09')
        ->and($invoice->dueOn()->toDateString())->toBe('2026-10-09');
});

it('takes the date the studio enters, never one before the invoice date', function () {
    $this->travelTo('2026-09-05 10:00:00');

    $this->post('/rechnungen', [
        'case_id' => $this->rate->plan->case->public_id,
        'issued_on' => '2026-09-05',
        'due_on' => '2026-09-04',
        'items' => [['title' => 'Anzahlung', 'installment_id' => $this->rate->public_id]],
    ])->assertSessionHasErrors(['due_on' => 'Frühestens am Rechnungsdatum']);

    expect(Invoice::count())->toBe(0);

    issueRate($this->rate, ['issued_on' => '2026-09-05', 'due_on' => '2026-09-05']);

    expect($this->rate->fresh()->payableOn()->toDateString())->toBe('2026-09-05');
});

it('checks a draft\'s date against the invoice date it is issued with', function () {
    $this->travelTo('2026-09-10 10:00:00');

    $this->post('/rechnungen', [
        'case_id' => $this->rate->plan->case->public_id,
        'contact' => ['name' => 'Jonas Gast'],
        'issued_on' => '2026-09-10',
        'due_on' => '2026-09-08',
        'items' => [['title' => 'Abzüge', 'quantity' => 1, 'unit_price' => 2_000]],
    ])->assertSessionHasErrors('due_on');

    expect(Invoice::count())->toBe(0);
});

it('names the same date on the PDF, in the mail, in the portal, on the project and in the list', function () {
    $this->travelTo('2026-09-05 10:00:00');
    $project = $this->rate->plan->case;
    $body = ['case_id' => $project->public_id, 'items' => [['title' => 'Anzahlung', 'installment_id' => $this->rate->public_id]]];

    $this->post('/rechnungen/vorschau', [...$body, 'format' => 'mail'])->assertOk()->assertSee('zahlbar bis 19.09.2026');

    $invoice = issueRate($this->rate);

    expect(app(InvoiceMergeData::class)->forInvoice($invoice)['invoice']['paymentTerm'])->toBe('Zahlbar bis 19.09.2026 ohne Abzug.')
        ->and(props("/rechnungen/{$invoice->public_id}/versenden")['invoice']['statusLabel'])->toBe('Offen')
        ->and(props("/rechnungen/{$invoice->public_id}/versenden")['mailHtml'])->toContain('zahlbar bis 19.09.2026');

    $portal = PortalPaymentPlanData::forCase($project->fresh())->installments[0];
    expect($portal->payableOn)->toBe('2026-09-19')
        ->and($portal->portalState)->toBe('open');

    $row = props("/auftraege/{$project->public_id}")['header']['paymentPlan']['installments'][0];
    expect($row['payableOn'])->toBe('2026-09-19')
        ->and($row['dueOn'])->toBe('2026-09-01')
        ->and($row['isLate'])->toBeFalse();

    $listed = props('/rechnungen')['invoices'][0];
    expect($listed['dueOn'])->toBe('2026-09-19')
        ->and($listed['status'])->toBe('open')
        ->and(props('/')['payments']['overdue'])->toBe(0);
});

it('counts arrears and reminders from the new date', function () {
    $this->rate->plan->case->update(['portal_visible' => true]);
    $this->travelTo('2026-09-05 10:00:00');
    issueRate($this->rate);

    $this->travelTo('2026-09-19 10:00:00');
    expect($this->rate->fresh()->isLate())->toBeFalse()
        ->and(PaymentInstallment::query()->late()->exists())->toBeFalse();

    $this->travelTo('2026-09-20 10:00:00');
    expect($this->rate->fresh()->isLate())->toBeTrue()
        ->and(PaymentInstallment::query()->late()->exists())->toBeTrue()
        ->and(props('/')['payments']['overdueSinceDays'])->toBe(1);

    $this->artisan('payments:detect-overdue-installments');
    $this->travelTo('2026-09-21 10:00:00');
    $this->artisan('payments:detect-overdue-installments');

    expect(AutomationRun::count())->toBe(0);

    $this->travelTo('2026-09-22 10:00:00');
    $this->artisan('payments:detect-overdue-installments');

    expect(AutomationRun::sole()->body)->toContain('war am 19.09.2026 fällig')
        ->and($this->rate->fresh()->client_reminders_sent)->toBe(1);
});

it('names in a workflow mail the rate and date the payment wait is anchored on', function (string $issuedOn, string $payableOn, string $named) {
    $this->travelTo("{$issuedOn} 10:00:00");
    issueRate($this->rate);
    $project = $this->rate->plan->case->fresh();

    [$text] = app(WorkflowPlaceholders::class)->fill('{Fälligkeit} {Betrag}', $project, null);

    expect($text)->toBe($named.' '.DocumentMergeData::money($this->rate->amount))
        ->and(app(WorkflowAnchors::class)->date('installment_due', $project)->toDateString())->toBe($payableOn);
})->with([
    'rate billed before its date' => ['2026-08-28', '2026-09-01', '01.09.2026'],
    'rate billed after its date' => ['2026-09-05', '2026-09-19', '19.09.2026'],
]);

it('leaves an invoice issued before the rule on its rate\'s date', function () {
    $this->travelTo('2026-09-05 10:00:00');
    $rate = invoiced($this->rate);

    expect($rate->invoice->due_on)->toBeNull()
        ->and($rate->payableOn()->toDateString())->toBe('2026-09-01')
        ->and($rate->isLate())->toBeTrue()
        ->and($rate->owedFrom()->toDateString())->toBe('2026-09-05')
        ->and(app(InvoiceMergeData::class)->forInvoice($rate->invoice)['invoice']['dueOn'])->toBe('01.09.2026');
});

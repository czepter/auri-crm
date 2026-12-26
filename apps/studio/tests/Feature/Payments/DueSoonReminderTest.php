<?php

use App\Crm\Models\Contact;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Documents\Support\StarterBlockSerializer;
use App\Documents\Support\StarterTemplateCatalog;
use App\Payments\Actions\DetectOverdueInstallments;
use App\Payments\Actions\ImportInvoice;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Notifications\PaymentReminder;
use App\Payments\Notifications\Studio\InstallmentDueSoon;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Number;

uses(RefreshDatabase::class);

function dueIn(int $days, PaymentInstallmentStatus $status = PaymentInstallmentStatus::Invoiced): PaymentInstallment
{
    return PaymentInstallment::factory()->create([
        'payment_plan_id' => PaymentPlan::factory(),
        'due_on' => now()->addDays($days)->toDateString(),
        'status' => $status,
    ]);
}

it('tells the studio three days before an issued rate falls due', function () {
    Notification::fake();
    $staff = staffMember();

    $installment = dueIn(3);

    app(DetectOverdueInstallments::class)();

    Notification::assertSentTo($staff, InstallmentDueSoon::class);
    expect($installment->fresh()->before_due_reminder_sent_at)->not->toBeNull();
});

it('says it once', function () {
    Notification::fake();
    $staff = staffMember();

    dueIn(3);

    app(DetectOverdueInstallments::class)();
    app(DetectOverdueInstallments::class)();

    Notification::assertSentToTimes($staff, InstallmentDueSoon::class, 1);
});

it('stays quiet four days out', function () {
    Notification::fake();
    $staff = staffMember();

    dueIn(4);

    app(DetectOverdueInstallments::class)();

    Notification::assertNotSentTo($staff, InstallmentDueSoon::class);
});

// Ein geplanter Termin im Plan ist keine Forderung: der Kunde hat nichts in
// der Hand, das er bezahlen könnte.
it('stays quiet for a rate nobody has issued', function () {
    Notification::fake();
    $staff = staffMember();

    dueIn(3, PaymentInstallmentStatus::Scheduled);

    app(DetectOverdueInstallments::class)();

    Notification::assertNotSentTo($staff, InstallmentDueSoon::class);
});

it('writes the reminder in the studio’s own wording, merge fields resolved', function () {
    $this->travelTo('2026-08-20 10:00:00');
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    mailDefault('payment_reminder', 'Erinnerung {{ reminder.invoiceNumber }}', 'Hallo {{ contact.name }}, {{ reminder.amount }} sind seit {{ reminder.dueOn }} offen.');

    $installment = invoiceablePlan();
    $invoice = app(IssueInvoice::class)($installment);
    $installment->refresh();

    $draft = (new PaymentReminder($installment))->draft($installment->plan->case->primaryContact());

    expect($draft['subject'])->toBe("Erinnerung {$invoice->number}")
        ->and($draft['body'])->toContain('sind seit '.$installment->due_on->format('d.m.Y').' offen');
});

it('leaves the rate of an imported invoice alone', function () {
    Notification::fake();
    $staff = staffMember();

    app(ImportInvoice::class)(
        ['number' => '2019-0114', 'issued_on' => '2019-06-21', 'due_on' => now()->addDays(3)->toDateString(), 'total' => 119_000, 'vat_rate' => 1900],
        Contact::factory()->create(),
        null,
        null,
    );

    app(DetectOverdueInstallments::class)();

    Notification::assertNotSentTo($staff, InstallmentDueSoon::class);
});

it('fills the invoice fields of a saved reminder template from the rate it reminds of', function (string $rate, int $paid) {
    $this->travelTo('2026-08-20 10:00:00');
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    $starter = StarterTemplateCatalog::find('mail-payment-reminder');
    $template = DocumentTemplate::createFirstVersion([
        'type' => DocumentTemplateType::Mail->value,
        'name' => $starter['name'],
        'subject' => 'Rechnung {{ invoice.number }}: {{ invoice.gross }} seit {{ invoice.dueOn }}',
        'body' => StarterBlockSerializer::toHtml($starter['blocks']),
        'blocks' => $starter['blocks'],
    ]);
    app(UpdateStudioSetting::class)('mail_defaults', ['payment_reminder' => $template->family_id], null);

    $first = invoiceablePlan();
    $rates = $first->plan->installments()->orderBy('sort_order')->get();
    $installment = $rate === 'first' ? $rates->first() : $rates->last();
    foreach ($rates as $each) {
        app(IssueInvoice::class)($each->refresh());
    }
    $installment->refresh()->update(['paid_amount' => $paid]);
    $number = $installment->invoice->number;
    $amount = Number::currency(($installment->amount - $paid) / 100, in: 'EUR', locale: 'de');
    $dueOn = $installment->payableOn()->format('d.m.Y');

    $draft = (new PaymentReminder($installment))->draft($installment->plan->case->primaryContact());

    expect($rates->first()->refresh()->invoice->number)->not->toBe($rates->last()->refresh()->invoice->number)
        ->and($draft['subject'])->toBe("Rechnung {$number}: {$amount} seit {$dueOn}")
        ->and($draft['body'])->toContain("die Rechnung {$number} über {$amount} war am {$dueOn} fällig");
})->with([
    'partly paid rate' => ['first', 20_000],
    'second rate of the plan' => ['last', 0],
]);

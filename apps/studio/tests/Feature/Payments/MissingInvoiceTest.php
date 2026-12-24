<?php

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Models\User;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\DetectOverdueInstallments;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\ReadPaymentColumn;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Notifications\Studio\InstallmentOverdue;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->staff = staffMember();
    $this->actingAs($this->staff, 'staff');
    $this->travelTo('2027-03-10 10:00:00');
});

function plannedRate(string $dueOn, array $attributes = []): PaymentInstallment
{
    $project = ClientCase::factory()->create(['name' => 'Berg', 'portal_visible' => true]);
    $project->attachContact(Contact::factory()->create(), CaseContactRole::Primary);

    return PaymentInstallment::factory()->create([
        'payment_plan_id' => PaymentPlan::factory()->create(['case_id' => markBooked($project)->id]),
        'amount' => 50000,
        'due_on' => $dueOn,
        ...$attributes,
    ]);
}

function studioHint(User $staff): ?InstallmentOverdue
{
    return Notification::sent($staff, InstallmentOverdue::class)->last();
}

it('tells the studio nothing before the date', function () {
    plannedRate('2027-03-11');

    app(DetectOverdueInstallments::class)();

    Notification::assertNothingSent();
    expect(app(ReadPaymentColumn::class)())->toBeEmpty();
});

it('tells the studio on the date that the invoice is missing, with the way to issue it', function (string $dueOn) {
    $rate = plannedRate($dueOn);

    app(DetectOverdueInstallments::class)();

    $hint = studioHint($this->staff);
    $project = $rate->plan->case;

    expect($hint->title())->toBe('Rechnung fehlt')
        ->and($hint->lines())->toBe([
            'Berg — 500,00 €, fällig am '.$rate->due_on->format('d.m.Y').' (Rechnung fehlt)',
            'Zahlungserinnerungen an Kunden laufen erst, wenn die Rechnung ausgestellt ist.',
        ])
        ->and($hint->url())->toBe("/rechnungen/neu?projekt={$project->public_id}")
        ->and($hint->actionLabel())->toBe('Rechnung ausstellen');

    $row = app(ReadPaymentColumn::class)()->sole();

    expect($row->who)->toBe('Berg')
        ->and($row->what)->toBe('Rechnung fehlt')
        ->and($row->whatTail)->toBe(' · fällig am '.$rate->due_on->format('d.m.Y')." · 500\u{00a0}€")
        ->and($row->action->kind)->toBe('link')
        ->and($row->action->target)->toBe("/rechnungen/neu?projekt={$project->public_id}");
})->with(['on the date' => '2027-03-10', 'after the date' => '2027-03-01']);

it('keeps the old message for a late rate with an invoice', function () {
    $rate = invoiced(plannedRate('2027-03-01'), now()->subDays(20));

    app(DetectOverdueInstallments::class)();

    $hint = studioHint($this->staff);

    expect($hint->title())->toBe('Offene Raten')
        ->and($hint->lines())->toBe(['Berg — 500,00 €, fällig am 01.03.2027 (Frist überschritten)'])
        ->and($hint->url())->toBe("/auftraege/{$rate->plan->case->public_id}")
        ->and(app(ReadPaymentColumn::class)())->toBeEmpty();
});

it('says nothing about a paid rate or one on a settled plan', function () {
    plannedRate('2027-03-01', ['status' => PaymentInstallmentStatus::Paid]);
    plannedRate('2027-03-01')->plan->update(['settled_at' => now()]);

    app(DetectOverdueInstallments::class)();

    Notification::assertNothingSent();
    expect(app(ReadPaymentColumn::class)())->toBeEmpty();
});

it('names what is left of a partly paid rate without an invoice', function () {
    plannedRate('2027-03-01', ['paid_amount' => 20000, 'status' => PaymentInstallmentStatus::Partial]);

    app(DetectOverdueInstallments::class)();

    expect(studioHint($this->staff)->lines()[0])->toBe('Berg — 300,00 €, fällig am 01.03.2027 (Rechnung fehlt)')
        ->and(app(ReadPaymentColumn::class)()->sole()->whatTail)->toContain('300');
});

it('drops the hint once the invoice is issued or the rate is paid', function () {
    $issued = plannedRate('2027-03-01');
    $paid = plannedRate('2027-03-01');

    app(DetectOverdueInstallments::class)();
    expect(app(ReadPaymentColumn::class)())->toHaveCount(2);

    invoiced($issued);
    $paid->update(['status' => PaymentInstallmentStatus::Paid]);

    expect(app(ReadPaymentColumn::class)())->toBeEmpty();

    $this->travelTo('2027-03-14 10:00:00');
    app(DetectOverdueInstallments::class)();

    expect(studioHint($this->staff)->title())->toBe('Offene Raten')
        ->and(studioHint($this->staff)->lines())->not->toContain('Zahlungserinnerungen an Kunden laufen erst, wenn die Rechnung ausgestellt ist.');
});

it('repeats the hint on the ladder like any overdue rate', function () {
    plannedRate('2027-03-10');

    app(DetectOverdueInstallments::class)();
    $this->travelTo('2027-03-12 10:00:00');
    app(DetectOverdueInstallments::class)();
    Notification::assertSentToTimes($this->staff, InstallmentOverdue::class, 1);

    $this->travelTo('2027-03-13 10:00:00');
    app(DetectOverdueInstallments::class)();
    Notification::assertSentToTimes($this->staff, InstallmentOverdue::class, 2);
});

it('hints at the replacement rate of a Korrektur once its date comes, and at nothing after a Wegfall', function (CancellationKind $kind, bool $hint) {
    $this->travelTo('2026-08-01 10:00:00');
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    Storage::fake('documents');
    $rate = invoiceablePlan();
    app(IssueInvoice::class)($rate);
    app(CancelInvoice::class)($rate->fresh()->invoice, $kind, 'Falscher Empfänger');

    app(DetectOverdueInstallments::class)();
    Notification::assertNothingSent();

    $this->travelTo('2026-09-01 10:00:00');
    app(DetectOverdueInstallments::class)();

    expect(studioHint($this->staff)?->title())->toBe($hint ? 'Rechnung fehlt' : null);
})->with([
    'Korrektur' => [CancellationKind::Correction, true],
    'Wegfall' => [CancellationKind::Void, false],
]);

it('drafts no payment reminder for a rate without an invoice, and starts the ladder from a late invoice', function () {
    $rate = plannedRate('2027-03-01');

    $this->artisan('payments:detect-overdue-installments');
    $this->travelTo('2027-03-20 10:00:00');
    $this->artisan('payments:detect-overdue-installments');

    expect(AutomationRun::count())->toBe(0);

    invoiced($rate);
    $this->artisan('payments:detect-overdue-installments');
    $this->travelTo('2027-03-22 10:00:00');
    $this->artisan('payments:detect-overdue-installments');

    expect(AutomationRun::count())->toBe(0);

    $this->travelTo('2027-03-23 10:00:00');
    $this->artisan('payments:detect-overdue-installments');

    expect(AutomationRun::sole()->status)->toBe(AutomationRunStatus::AwaitingApproval)
        ->and($rate->fresh()->client_reminders_sent)->toBe(1);
});

it('holds a reminder draft written for a rate without an invoice until the invoice is issued', function () {
    $rate = plannedRate('2027-03-01');
    $draft = AutomationRun::create([
        'anchorable_type' => $rate->getMorphClass(),
        'anchorable_id' => $rate->id,
        'fired_at' => now(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Erinnerung',
        'body' => 'Text',
        'contact_ids' => [$rate->plan->case->primaryContact()->id],
        'idempotency_key' => 'bestand',
    ]);
    $manager = staffMember(StaffRole::Manager);

    expect(AutomationRun::awaitingFor($manager))->toHaveCount(0);
    $this->actingAs($manager, 'staff')
        ->post("/posteingang/entwuerfe/{$draft->public_id}/versenden", ['subject' => 'Erinnerung', 'message' => 'Text'])
        ->assertForbidden();
    expect($draft->fresh()->status)->toBe(AutomationRunStatus::AwaitingApproval);

    invoiced($rate);

    expect(AutomationRun::awaitingFor($manager))->toHaveCount(1);
});

<?php

use App\Crm\Models\ClientCase;
use App\Models\User;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->withMfa()->create(), 'staff');
});

function billedRate(ClientCase $case, string $number, array $attributes): PaymentInstallment
{
    $plan = $case->paymentPlan()->first() ?? PaymentPlan::factory()->for($case, 'case')->create(['total' => 119_000]);
    $invoice = Invoice::create(['number' => $number, 'issued_at' => now()->subMonth(), 'case_id' => $case->id]);

    return PaymentInstallment::factory()->for($plan, 'plan')->create([
        'invoice_id' => $invoice->id,
        'amount' => 119_000,
        'status' => PaymentInstallmentStatus::Invoiced,
        ...$attributes,
    ]);
}

it('shows one status, due date and open amount on every screen', function (string $status, int $daysAgo, PaymentInstallmentStatus $rateStatus, int $paid, int $open) {
    $case = markBooked(ClientCase::factory()->create());
    $due = today()->subDays($daysAgo)->toDateString();
    $rate = billedRate($case, 'RE-2026-1', ['status' => $rateStatus, 'paid_amount' => $paid, 'due_on' => $due]);
    if ($status === 'cancelled') {
        $rate->invoice->update(['cancelled_at' => now()]);
        $rate->update(['cancelled_at' => now()]);
    }

    $late = $status === 'overdue';
    $owedDue = $open > 0 ? $due : null;
    $label = __("payments.invoiceStatus.{$status}");

    $dashboard = props('/')['payments'];
    expect($dashboard['open'])->toBe($open)
        ->and($dashboard['overdue'])->toBe($late ? $open : 0)
        ->and($dashboard['overdueSinceDays'])->toBe($late ? $daysAgo : null)
        ->and($dashboard['nextDueOn'])->toBe($late ? null : $owedDue)
        ->and($dashboard['overdueItems'])->toBe($late ? [['label' => 'RE-2026-1', 'href' => '/rechnungen/'.$rate->invoice->public_id, 'amount' => $open]] : []);

    $project = props("/auftraege/{$case->public_id}")['header']['paymentPlan']['installments'][0];
    $owed = in_array($project['status'], array_column(PaymentInstallmentStatus::open(), 'value'), true) ? $project['remaining'] : 0;
    expect($project['invoiceStatus'])->toBe($status)
        ->and($project['invoiceStatusLabel'])->toBe($label)
        ->and($project['invoiceDueOn'] ?? $project['dueOn'])->toBe($due)
        ->and($owed)->toBe($open);

    foreach ([
        props("/auftraege/{$case->public_id}/rechnungen")['invoices'][0],
        props("/rechnungen/{$rate->invoice->public_id}")['invoice']['row'],
    ] as $row) {
        expect($row['status'])->toBe($status)
            ->and($row['statusLabel'])->toBe($label)
            ->and($row['dueOn'])->toBe($owedDue)
            ->and($row['openAmount'])->toBe($open)
            ->and($row['overdueAmount'])->toBe($late ? $open : 0);
    }

    expect(PaymentInstallment::query()->late()->exists())->toBe($rate->fresh()->isLate())->toBe($late);
})->with([
    'due today' => ['open', 0, PaymentInstallmentStatus::Invoiced, 0, 119_000],
    'due yesterday' => ['overdue', 1, PaymentInstallmentStatus::Invoiced, 0, 119_000],
    'partly paid, due yesterday' => ['overdue', 1, PaymentInstallmentStatus::Partial, 19_000, 100_000],
    'paid, due yesterday' => ['paid', 1, PaymentInstallmentStatus::Paid, 119_000, 0],
    'cancelled, due yesterday' => ['cancelled', 1, PaymentInstallmentStatus::Cancelled, 0, 0],
]);

it('names only the late one of two invoices over the same amount', function () {
    $case = markBooked(ClientCase::factory()->create());
    $late = billedRate($case, 'RE-2026-1', ['due_on' => today()->subDay()->toDateString()]);
    billedRate($case, 'RE-2026-2', ['due_on' => today()->addWeek()->toDateString()]);

    expect(props('/')['payments']['overdueItems'])
        ->toBe([['label' => 'RE-2026-1', 'href' => '/rechnungen/'.$late->invoice->public_id, 'amount' => 119_000]]);
});

it('drops a flagged rate from overdue once its due date is moved ahead', function () {
    $case = markBooked(ClientCase::factory()->create());
    billedRate($case, 'RE-2026-1', [
        'status' => PaymentInstallmentStatus::Scheduled,
        'due_on' => today()->addWeek()->toDateString(),
        'overdue_notified_at' => now()->subDays(9),
    ]);

    expect(PaymentInstallment::query()->overdue()->exists())->toBeFalse()
        ->and(props('/')['dunning'])->toBe([]);
});

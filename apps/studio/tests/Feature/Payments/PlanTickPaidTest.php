<?php

use App\Crm\Models\ClientCase;
use App\Documents\Support\DocumentMergeData;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Actions\UndoInstallmentPayment;
use App\Payments\Actions\UpdatePaymentPlan;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Data\InvoiceRowData;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Data\PortalPaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\InvoiceMergeData;
use App\Payments\Support\MergeDataSnapshot;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

/** @return array{ClientCase, PaymentPlan} 1.190,00 € in 357,00 / 357,00 / 476,00 */
function tickPlan(): array
{
    $project = bookedContactProject();
    $quote = auric444cQuote($project, 100_000);
    $plan = app(CreatePaymentPlan::class)($project, 119_000, array_fill(0, 3, '2026-09-01'));

    foreach ($plan->installments()->get() as $index => $row) {
        $row->update(['amount' => [35_700, 35_700, 47_600][$index], 'quote_id' => $quote->id]);
    }

    return [$project, $plan->fresh()];
}

function tickRow(PaymentPlan $plan, int $position): PaymentInstallment
{
    return $plan->installments()->get()[$position];
}

/** The dialog's save with the given positions ticked or unticked. */
function tickInPlan(PaymentPlan $plan, array $statuses, ?string $paidOn = '2026-08-20')
{
    $rows = $plan->installments()->get()->map(fn (PaymentInstallment $row, int $index) => [
        'public_id' => $row->public_id,
        'amount' => (int) $row->amount,
        'due_on' => $row->due_on->toDateString(),
        'status' => $row->isInvoiced() ? null : ($statuses[$index] ?? ($row->status === PaymentInstallmentStatus::Paid ? 'paid' : 'scheduled')),
        'paid_on' => ($statuses[$index] ?? null) === 'paid' ? $paidOn : null,
    ]);

    return test()->actingAs(staffMember(StaffRole::Admin), 'staff')->from('/')
        ->patch("/zahlungsplaene/{$plan->public_id}", ['total' => $plan->total, 'installments' => $rows->all()]);
}

/** @return array<string, list<string>> the year's export by invoice number */
function exportedRows(): array
{
    $csv = test()->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get('/einstellungen/rechnungen/export?jahr=2026')->assertOk()->streamedContent();

    return collect(explode("\n", trim(substr($csv, 3))))->skip(1)
        ->map(fn (string $line) => str_getcsv($line, ';', '"', '\\'))->keyBy(0)->all();
}

function paidSums(ClientCase $project): array
{
    $plan = $project->paymentPlan()->sole()->load('installments');
    $portal = PortalPaymentPlanData::forCase($project->fresh());

    return [
        'studioPaid' => $plan->total - PaymentPlanData::fromModel($plan)->openTotal,
        'portalPaid' => $portal->paidTotal,
    ];
}

it('saves status, amount and date of a ticked rate together', function (string $vatMode) {
    [$project, $plan] = tickPlan();
    app(UpdateStudioSetting::class)('vat_mode', $vatMode, null);

    tickInPlan($plan, ['paid'])->assertSessionHasNoErrors();

    $row = tickRow($plan, 0);
    expect([$row->status, $row->paid_amount, $row->paid_on->toDateString(), $row->settled_via])
        ->toBe([PaymentInstallmentStatus::Paid, 35_700, '2026-08-20', null])
        ->and(paidSums($project))->toBe(['studioPaid' => 35_700, 'portalPaid' => 35_700]);

    $invoice = app(IssueInvoice::class)(tickRow($plan, 0))->fresh();

    expect(exportedRows()[$invoice->number][8])->toBe('20.08.2026')
        ->and(InvoiceRowData::fromModel($invoice)->paidAmount)->toBe(35_700)
        ->and(app(InvoiceMergeData::class)->forInvoice($invoice)['invoice']['servicePeriod'])->toBe('20.08.2026');
})->with(['standard', 'small_business']);

it('exports every invoice when a rate was ticked before dates were stored, and leaves the date empty', function () {
    [, $plan] = tickPlan();
    tickRow($plan, 0)->update(['status' => PaymentInstallmentStatus::Paid]);
    $legacy = app(IssueInvoice::class)(tickRow($plan, 0))->fresh();
    $open = app(IssueInvoice::class)(tickRow($plan, 1))->fresh();

    tickInPlan($plan, [])->assertSessionHasNoErrors();
    $rows = exportedRows();

    expect(array_keys($rows))->toBe([$legacy->number, $open->number])
        ->and($rows[$legacy->number][8])->toBe('')
        ->and(tickRow($plan, 0)->paid_on)->toBeNull();
});

it('takes its own tick back and leaves recorded and Stripe payments alone', function (SettledVia $method) {
    [$project, $plan] = tickPlan();
    app(MarkInstallmentPaid::class)(
        tickRow($plan, 0),
        $method,
        '2026-08-10',
        'ref-1',
        checkoutSessionId: $method === SettledVia::Stripe ? 'cs_tick_stripe_1' : null,
    );
    tickInPlan($plan, [1 => 'paid'])->assertSessionHasNoErrors();

    tickInPlan($plan, [1 => 'scheduled'])->assertSessionHasNoErrors();
    expect(tickRow($plan, 1)->only(['paid_amount', 'paid_on']))->toBe(['paid_amount' => 0, 'paid_on' => null])
        ->and(paidSums($project)['studioPaid'])->toBe(35_700);

    tickInPlan($plan, [0 => 'scheduled'])->assertSessionHasErrors('installments');
    expect(tickRow($plan, 0)->only(['paid_amount', 'settled_via', 'payment_reference']))
        ->toBe(['paid_amount' => 35_700, 'settled_via' => $method, 'payment_reference' => 'ref-1']);
})->with([SettledVia::Transfer, SettledVia::Manual, SettledVia::Stripe]);

it('keeps a part payment as it is when the plan is saved', function () {
    [$project, $plan] = tickPlan();
    app(MarkInstallmentPaid::class)(tickRow($plan, 0), SettledVia::Transfer, '2026-08-10', null, amount: 10_000);

    tickInPlan($plan, ['paid'])->assertSessionHasNoErrors();

    expect(tickRow($plan, 0)->status)->toBe(PaymentInstallmentStatus::Partial)
        ->and(tickRow($plan, 0)->paid_amount)->toBe(10_000)
        ->and(paidSums($project)['studioPaid'])->toBe(10_000);
});

it('counts ticked deposits on the Schlussrechnung', function () {
    [$project, $plan] = tickPlan();
    tickInPlan($plan, ['paid', 'paid'])->assertSessionHasNoErrors();

    app(IssueInvoice::class)(tickRow($plan, 0));
    app(IssueInvoice::class)(tickRow($plan, 1));
    $final = app(IssueInvoice::class)(tickRow($plan, 2))->fresh();
    tickInPlan($plan, [])->assertSessionHasNoErrors();

    expect($final->was_final)->toBeTrue()
        ->and(paidSums($project))->toBe(['studioPaid' => 71_400, 'portalPaid' => 71_400])
        ->and(exportedRows())->toHaveCount(3);
});

it('refuses the Storno of a ticked invoice until the tick is taken back', function () {
    [, $plan] = tickPlan();
    tickInPlan($plan, ['paid'])->assertSessionHasNoErrors();
    $invoice = app(IssueInvoice::class)(tickRow($plan, 0))->fresh();

    expect(fn () => app(CancelInvoice::class)($invoice, CancellationKind::Void, 'Fehler'))
        ->toThrow(ValidationException::class);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->delete('/raten/'.tickRow($plan, 0)->public_id.'/bezahlt')->assertSessionHasNoErrors();
    app(CancelInvoice::class)($invoice->fresh(), CancellationKind::Void, 'Fehler');

    expect(exportedRows())->toHaveKey($invoice->number)
        ->and(exportedRows()[$invoice->number][8])->toBe('');
});

it('ticks only the rate of the quote it belongs to with two accepted quotes', function () {
    [$project, $plan] = tickPlan();
    $second = auric444cQuote($project, 50_000, 700);
    $plan->update(['total' => 172_500]);
    $plan->installments()->create(['amount' => 53_500, 'due_on' => '2026-09-01', 'sort_order' => 3, 'quote_id' => $second->id]);
    $plan = $plan->fresh();

    tickInPlan($plan, [3 => 'paid'])->assertSessionHasNoErrors();
    $invoice = app(IssueInvoice::class)(tickRow($plan, 3))->fresh();

    expect(paidSums($project))->toBe(['studioPaid' => 53_500, 'portalPaid' => 53_500])
        ->and($plan->installments()->where('paid_amount', '>', 0)->pluck('quote_id')->all())->toBe([$second->id])
        ->and(exportedRows()[$invoice->number][8])->toBe('20.08.2026');
});

it('gives a rate ticked without a date its amount and date when the tick is set again', function (int $stored) {
    [$project, $plan] = tickPlan();
    tickRow($plan, 0)->update(['status' => PaymentInstallmentStatus::Paid, 'paid_amount' => $stored]);

    tickInPlan($plan, ['scheduled'])->assertSessionHasNoErrors();
    expect(tickRow($plan, 0)->only(['paid_amount', 'paid_on']))->toBe(['paid_amount' => 0, 'paid_on' => null]);

    tickInPlan($plan, ['paid'])->assertSessionHasNoErrors();

    expect(tickRow($plan, 0)->paid_amount)->toBe(35_700)
        ->and(tickRow($plan, 0)->paid_on->toDateString())->toBe('2026-08-20')
        ->and(paidSums($project)['studioPaid'])->toBe(35_700);
})->with(['ticked after the backfill' => 0, 'backfilled with the full amount' => 35_700]);

it('takes the date of a new tick from the form and never assumes today', function () {
    [, $plan] = tickPlan();

    tickInPlan($plan, ['paid'], null)->assertSessionHasErrors('installments.0.paid_on');
    tickInPlan($plan, ['paid'], '2026-08-21')->assertSessionHasErrors('installments.0.paid_on');
    expect(tickRow($plan, 0)->status)->toBe(PaymentInstallmentStatus::Scheduled);

    tickInPlan($plan, ['paid'], '2026-08-03')->assertSessionHasNoErrors();
    expect(tickRow($plan, 0)->paid_on->toDateString())->toBe('2026-08-03');
});

it('takes the date for an undated tick on a settled plan and an issued rate', function (bool $issued) {
    [$project, $plan] = tickPlan();
    tickRow($plan, 0)->update(['status' => PaymentInstallmentStatus::Paid, 'paid_amount' => 35_700]);
    $invoice = $issued ? app(IssueInvoice::class)(tickRow($plan, 0))->fresh() : null;
    // Settled before an undated tick held the settlement back.
    $plan->forceFill(['settled_at' => now()])->save();
    $url = '/raten/'.tickRow($plan, 0)->public_id.'/eingang';
    $admin = staffMember(StaffRole::Admin);

    $this->actingAs($admin, 'staff')->from('/')->patch($url, ['paid_on' => '2026-08-21'])->assertSessionHasErrors('paid_on');
    $this->actingAs($admin, 'staff')->from('/')->patch($url, ['paid_on' => '2026-07-14'])->assertSessionHasNoErrors();

    expect(tickRow($plan, 0)->paid_on->toDateString())->toBe('2026-07-14')
        ->and(tickRow($plan, 0)->paid_amount)->toBe(35_700)
        ->and(paidSums($project)['studioPaid'])->toBe(35_700);
    if ($issued) {
        expect(exportedRows()[$invoice->number][8])->toBe('14.07.2026')
            ->and(exportedRows()[$invoice->number][12])->toBe('');
    }
    // AURIC-777: dated tick can also be corrected afterwards, even on a settled plan or issued invoice.
    $this->actingAs($admin, 'staff')->patch($url, ['paid_on' => '2026-07-15'])->assertSessionHasNoErrors();
    expect(tickRow($plan, 0)->paid_on->toDateString())->toBe('2026-07-15');
    if ($issued) {
        expect(exportedRows()[$invoice->number][8])->toBe('15.07.2026');
    }
})->with(['not billed' => false, 'billed' => true]);

it('flags an undated tick in the export and leaves the date empty', function () {
    [, $plan] = tickPlan();
    tickRow($plan, 0)->update(['status' => PaymentInstallmentStatus::Paid]);
    $legacy = app(IssueInvoice::class)(tickRow($plan, 0))->fresh();
    $open = app(IssueInvoice::class)(tickRow($plan, 1))->fresh();

    $rows = exportedRows();

    expect([$rows[$legacy->number][8], $rows[$legacy->number][12]])->toBe(['', 'Ohne Eingangsdatum'])
        ->and($rows[$open->number][12])->toBe('')
        ->and(InvoiceDetailData::fromModel($legacy)->undatedTickId)->toBe(tickRow($plan, 0)->public_id);
});

it('keeps a recorded payment out of the date form', function () {
    [, $plan] = tickPlan();
    app(MarkInstallmentPaid::class)(tickRow($plan, 0), SettledVia::Transfer, '2026-08-10', null);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch('/raten/'.tickRow($plan, 0)->public_id.'/eingang', ['paid_on' => '2026-07-14'])->assertSessionHasErrors('installment');

    expect(tickRow($plan, 0)->paid_on->toDateString())->toBe('2026-08-10');
});

it('refuses to settle a plan with undated ticks and keeps every rate once they are dated', function (int $stored) {
    [$project, $plan] = tickPlan();
    foreach ([0, 1] as $position) {
        tickRow($plan, $position)->update(['status' => PaymentInstallmentStatus::Paid, 'paid_amount' => $stored]);
    }
    $invoice = app(IssueInvoice::class)(tickRow($plan, 0))->fresh();
    $admin = staffMember(StaffRole::Admin);
    $settle = fn () => $this->actingAs($admin, 'staff')->from('/')->post("/zahlungsplaene/{$plan->public_id}/abwickeln");

    $amount = DocumentMergeData::money(35_700);
    $settle()->assertSessionHasErrors([
        'plan' => "Erst „Datum nachtragen“: Anzahlung {$amount} ({$invoice->number}), 2. Rate {$amount}",
    ]);

    expect($plan->installments()->pluck('status')->all())->toBe([PaymentInstallmentStatus::Paid, PaymentInstallmentStatus::Paid, PaymentInstallmentStatus::Scheduled])
        ->and($invoice->fresh()->isCancelled())->toBeFalse()
        ->and($plan->fresh()->settled_at)->toBeNull();

    foreach ([0, 1] as $position) {
        $this->actingAs($admin, 'staff')->patch('/raten/'.tickRow($plan, $position)->public_id.'/eingang', ['paid_on' => '2026-07-14'])->assertSessionHasNoErrors();
    }

    $settle()->assertSessionHasNoErrors();

    expect($plan->installments()->pluck('status')->all())->toBe([PaymentInstallmentStatus::Paid, PaymentInstallmentStatus::Paid])
        ->and($invoice->fresh()->isCancelled())->toBeFalse()
        ->and($plan->fresh()->settled_at)->not->toBeNull()
        ->and(paidSums($project)['studioPaid'])->toBe(71_400);
})->with(['ticked after the backfill' => 0, 'backfilled with the full amount' => 35_700]);

it('refuses the Storno of an invoice with an undated tick and points to dating it', function (int $stored) {
    [, $plan] = tickPlan();
    $rate = tickRow($plan, 0);
    $rate->update(['status' => PaymentInstallmentStatus::Paid, 'paid_amount' => $stored]);
    $invoice = app(IssueInvoice::class)($rate->fresh())->fresh();
    $admin = staffMember(StaffRole::Admin);

    expect(InvoiceRowData::fromModel($invoice)->hasUndatedTick)->toBeTrue()
        ->and(InvoiceDetailData::fromModel($invoice)->undatedTickId)->toBe($rate->public_id);

    $this->actingAs($admin, 'staff')->from('/')
        ->post("/rechnungen/{$invoice->public_id}/storno", ['kind' => 'void', 'reason' => 'Fehler'])
        ->assertSessionHasErrors(['kind' => __('payments.cancelUndatedRefused')]);

    expect(__('payments.cancelUndatedRefused'))->toContain('Datum nachtragen')
        ->and($invoice->fresh()->isCancelled())->toBeFalse()
        ->and($rate->fresh()->isCancelled())->toBeFalse()
        ->and($plan->fresh()->total)->toBe(119_000)
        ->and($plan->installments()->count())->toBe(3);

    $this->actingAs($admin, 'staff')
        ->patch("/raten/{$rate->public_id}/eingang", ['paid_on' => '2026-07-14'])
        ->assertSessionHasNoErrors();

    expect(InvoiceRowData::fromModel($invoice->fresh())->hasUndatedTick)->toBeFalse();

    expect(fn () => app(CancelInvoice::class)($invoice->fresh(), CancellationKind::Void, 'Fehler'))
        ->toThrow(ValidationException::class, __('payments.cancelPaidRefused'));
})->with(['ticked after the backfill' => 0, 'backfilled with the full amount' => 35_700]);

it('refuses Storno when an undated tick lands on a multi-rate or already-loaded invoice', function () {
    [, $plan] = tickPlan();
    $first = tickRow($plan, 0);
    $second = tickRow($plan, 1);
    $invoice = app(IssueInvoice::class)(collect([$first, $second]))->fresh()->load('installments');

    PaymentInstallment::whereKey($first->id)->update(['status' => PaymentInstallmentStatus::Paid, 'paid_amount' => 0]);

    expect(fn () => app(CancelInvoice::class)($invoice, CancellationKind::Correction, 'Korrektur'))
        ->toThrow(ValidationException::class, __('payments.cancelUndatedRefused'));

    expect($invoice->fresh()->isCancelled())->toBeFalse()
        ->and($plan->installments()->count())->toBe(3)
        ->and($plan->fresh()->total)->toBe(119_000);
});

it('refuses a new paid tick without a date over API and MCP and keeps undated legacy ticks readable', function () {
    [$project, $plan] = tickPlan();

    expect(fn () => app(UpdatePaymentPlan::class)($plan->fresh(), 119_000, [
        ['amount' => 119_000, 'due_on' => '2026-09-01', 'status' => 'paid'],
    ]))->toThrow(ValidationException::class);

    useSurface(Surface::API);
    $token = ApiToken::factory()->withScopes(Capability::ManageContracts)->create();
    $bearer = 'Bearer '.bearerToken($token);

    foreach (['missing' => [], 'null' => ['paid_on' => null]] as $label => $extra) {
        $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', "tick-no-date-{$label}")
            ->patchJson("/api/payment-plans/{$plan->public_id}", [
                'total' => 119_000,
                'installments' => [
                    ['amount' => 119_000, 'due_on' => '2026-09-01', 'status' => 'paid', ...$extra],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['installments.0.paid_on' => __('validation.required', ['attribute' => __('payments.paidOn')])]);
    }

    expect($plan->fresh()->installments()->where('status', PaymentInstallmentStatus::Paid)->count())->toBe(0);

    request()->headers->set('Authorization', $bearer);
    $updateTool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'update_payment_plan'));

    CrmServer::tool($updateTool, [
        'payment_plan' => $plan->public_id,
        'total' => 119_000,
        'installments' => [
            ['amount' => 119_000, 'due_on' => '2026-09-01', 'status' => 'paid'],
        ],
    ])->assertHasErrors()->assertSee(__('payments.paidOn'));

    expect($plan->fresh()->installments()->where('status', PaymentInstallmentStatus::Paid)->count())->toBe(0);

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'tick-with-date')
        ->patchJson("/api/payment-plans/{$plan->public_id}", [
            'total' => 119_000,
            'installments' => [
                ['amount' => 35_700, 'due_on' => '2026-09-01', 'status' => 'paid', 'paid_on' => '2026-08-15'],
                ['amount' => 83_300, 'due_on' => '2026-10-01', 'status' => 'scheduled'],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.installments.0.paidOn', '2026-08-15')
        ->assertJsonPath('data.installments.0.paidAmount', 35_700);

    // Legacy undated tick stays readable via API and MCP.
    $legacyRate = $plan->fresh()->installments()->orderBy('sort_order')->first();
    $legacyRate->update(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => null, 'paid_amount' => 0, 'settled_via' => null]);
    $invoice = app(IssueInvoice::class)($legacyRate->fresh())->fresh();

    $this->withHeader('Authorization', $bearer)
        ->getJson("/api/cases/{$project->public_id}/money")
        ->assertOk()
        ->assertJsonPath('data.paymentPlan.installments.0.status', 'paid')
        ->assertJsonPath('data.paymentPlan.installments.0.paidOn', null);

    $this->withHeader('Authorization', $bearer)
        ->getJson("/api/invoices/{$invoice->public_id}")
        ->assertOk()
        ->assertJsonPath('data.undatedTickId', $legacyRate->public_id)
        ->assertJsonPath('data.row.hasUndatedTick', true);

    $moneyTool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'get_case_money'));
    CrmServer::tool($moneyTool, ['case' => $project->public_id])
        ->assertOk()
        ->assertSee('"paidOn":null');
});

it('keeps an existing undated tick unchanged when editing another rate over API and MCP', function (bool $invoiced) {
    [, $plan] = tickPlan();
    $legacy = tickRow($plan, 0);
    $second = tickRow($plan, 1);
    $third = tickRow($plan, 2);
    $legacy->update(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => null, 'paid_amount' => 0, 'settled_via' => null]);

    if ($invoiced) {
        app(IssueInvoice::class)($legacy->fresh());
    }

    useSurface(Surface::API);
    $token = ApiToken::factory()->withScopes(Capability::ManageContracts)->create();
    $bearer = 'Bearer '.bearerToken($token);

    $rows = fn (string $secondDue) => [
        ['public_id' => $legacy->public_id, 'amount' => 35_700, 'due_on' => '2026-09-01', 'status' => 'paid', 'paid_on' => null],
        ['public_id' => $second->public_id, 'amount' => 35_700, 'due_on' => $secondDue, 'status' => 'scheduled', 'paid_on' => null],
        ['public_id' => $third->public_id, 'amount' => 47_600, 'due_on' => '2026-09-01', 'status' => 'scheduled', 'paid_on' => null],
    ];

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'keep-legacy-api-'.($invoiced ? 'inv' : 'plan'))
        ->patchJson("/api/payment-plans/{$plan->public_id}", [
            'total' => 119_000,
            'installments' => $rows('2026-10-15'),
        ])
        ->assertOk()
        ->assertJsonPath('data.installments.0.status', 'paid')
        ->assertJsonPath('data.installments.0.paidOn', null)
        ->assertJsonPath('data.installments.1.dueOn', '2026-10-15');

    expect($legacy->fresh()->paid_on)->toBeNull()
        ->and($second->fresh()->due_on->toDateString())->toBe('2026-10-15');

    request()->headers->set('Authorization', $bearer);
    $updateTool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'update_payment_plan'));

    CrmServer::tool($updateTool, [
        'payment_plan' => $plan->public_id,
        'total' => 119_000,
        'installments' => $rows('2026-11-01'),
    ])->assertOk();

    expect($legacy->fresh()->paid_on)->toBeNull()
        ->and($second->fresh()->due_on->toDateString())->toBe('2026-11-01');
})->with(['not invoiced' => false, 'invoiced' => true]);

it('refuses ticking an open invoiced rate without a date in action, API and MCP', function () {
    [, $plan] = tickPlan();
    $first = tickRow($plan, 0);
    $second = tickRow($plan, 1);
    $third = tickRow($plan, 2);
    app(IssueInvoice::class)($first->fresh());

    $payload = [
        ['public_id' => $first->public_id, 'amount' => 35_700, 'due_on' => '2026-09-01', 'status' => 'paid', 'paid_on' => null],
        ['public_id' => $second->public_id, 'amount' => 35_700, 'due_on' => '2026-09-01', 'status' => 'scheduled', 'paid_on' => null],
        ['public_id' => $third->public_id, 'amount' => 47_600, 'due_on' => '2026-09-01', 'status' => 'scheduled', 'paid_on' => null],
    ];

    expect(fn () => app(UpdatePaymentPlan::class)($plan->fresh(), 119_000, $payload))
        ->toThrow(ValidationException::class);

    useSurface(Surface::API);
    $token = ApiToken::factory()->withScopes(Capability::ManageContracts)->create();
    $bearer = 'Bearer '.bearerToken($token);

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'tick-invoiced-open-no-date')
        ->patchJson("/api/payment-plans/{$plan->public_id}", [
            'total' => 119_000,
            'installments' => $payload,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['installments.0.paid_on' => __('validation.required', ['attribute' => __('payments.paidOn')])]);

    request()->headers->set('Authorization', $bearer);
    $updateTool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'update_payment_plan'));

    CrmServer::tool($updateTool, [
        'payment_plan' => $plan->public_id,
        'total' => 119_000,
        'installments' => $payload,
    ])->assertHasErrors()->assertSee(__('payments.paidOn'));

    expect($first->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and($first->fresh()->paid_on)->toBeNull();
});

it('refuses a duplicate public_id on a dated paid rate across action, studio, API and MCP', function () {
    [, $plan] = tickPlan();
    $first = tickRow($plan, 0);
    $third = tickRow($plan, 2);

    tickInPlan($plan, ['paid'], '2026-08-10')->assertSessionHasNoErrors();
    expect($first->fresh()->paid_on?->toDateString())->toBe('2026-08-10');

    $payload = [
        ['public_id' => $first->public_id, 'amount' => 35_700, 'due_on' => '2026-09-01', 'status' => 'paid', 'paid_on' => '2026-08-10'],
        ['public_id' => $first->public_id, 'amount' => 35_700, 'due_on' => '2026-09-01', 'status' => 'paid', 'paid_on' => null],
        ['public_id' => $third->public_id, 'amount' => 47_600, 'due_on' => '2026-09-01', 'status' => 'scheduled', 'paid_on' => null],
    ];

    expect(fn () => app(UpdatePaymentPlan::class)($plan->fresh(), 119_000, $payload))
        ->toThrow(ValidationException::class);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->from('/')
        ->patch("/zahlungsplaene/{$plan->public_id}", ['total' => 119_000, 'installments' => $payload])
        ->assertSessionHasErrors('installments.1.public_id');

    useSurface(Surface::API);
    $token = ApiToken::factory()->withScopes(Capability::ManageContracts)->create();
    $bearer = 'Bearer '.bearerToken($token);

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'dup-paid-public-id')
        ->patchJson("/api/payment-plans/{$plan->public_id}", [
            'total' => 119_000,
            'installments' => $payload,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('installments.1.public_id');

    request()->headers->set('Authorization', $bearer);
    $updateTool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'update_payment_plan'));

    CrmServer::tool($updateTool, [
        'payment_plan' => $plan->public_id,
        'total' => 119_000,
        'installments' => $payload,
    ])->assertHasErrors();

    expect($plan->fresh()->installments()->count())->toBe(3)
        ->and($plan->fresh()->installments()->where('status', PaymentInstallmentStatus::Paid)->whereNull('paid_on')->count())->toBe(0);
});

it('refuses a duplicate public_id on an invoiced rate with 422 instead of 500', function () {
    [, $plan] = tickPlan();
    $first = tickRow($plan, 0);
    $third = tickRow($plan, 2);
    app(IssueInvoice::class)($first->fresh());

    $payload = [
        ['public_id' => $first->public_id, 'amount' => 35_700, 'due_on' => '2026-09-01', 'status' => 'scheduled'],
        ['public_id' => $first->public_id, 'amount' => 10_000, 'due_on' => '2026-09-01', 'status' => 'scheduled'],
        ['public_id' => $third->public_id, 'amount' => 47_600, 'due_on' => '2026-09-01', 'status' => 'scheduled'],
    ];

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->from('/')
        ->patch("/zahlungsplaene/{$plan->public_id}", ['total' => 119_000, 'installments' => $payload])
        ->assertSessionHasErrors('installments.1.public_id');

    useSurface(Surface::API);
    $token = ApiToken::factory()->withScopes(Capability::ManageContracts)->create();
    $bearer = 'Bearer '.bearerToken($token);

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'dup-invoiced-public-id')
        ->patchJson("/api/payment-plans/{$plan->public_id}", [
            'total' => 119_000,
            'installments' => $payload,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('installments.1.public_id');

    expect($plan->fresh()->installments()->count())->toBe(3)
        ->and($first->fresh()->amount)->toBe(35_700);
});

it('allows multiple new rates without public_id in studio and API', function () {
    [, $plan] = tickPlan();
    $first = tickRow($plan, 0);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->from('/')
        ->patch("/zahlungsplaene/{$plan->public_id}", [
            'total' => 119_000,
            'installments' => [
                ['public_id' => $first->public_id, 'amount' => 35_700, 'due_on' => '2026-09-01', 'status' => 'scheduled'],
                ['public_id' => null, 'amount' => 40_000, 'due_on' => '2026-10-01', 'status' => 'scheduled'],
                ['public_id' => null, 'amount' => 43_300, 'due_on' => '2026-11-01', 'status' => 'scheduled'],
            ],
        ])
        ->assertSessionHasNoErrors();

    expect($plan->fresh()->installments()->pluck('amount')->all())->toBe([35_700, 40_000, 43_300]);

    useSurface(Surface::API);
    $token = ApiToken::factory()->withScopes(Capability::ManageContracts)->create();
    $bearer = 'Bearer '.bearerToken($token);

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'two-new-rates-without-id')
        ->patchJson("/api/payment-plans/{$plan->public_id}", [
            'total' => 119_000,
            'installments' => [
                ['public_id' => $first->public_id, 'amount' => 35_700, 'due_on' => '2026-09-01', 'status' => 'scheduled'],
                ['amount' => 30_000, 'due_on' => '2026-10-15', 'status' => 'scheduled'],
                ['amount' => 53_300, 'due_on' => '2026-11-15', 'status' => 'scheduled'],
            ],
        ])
        ->assertOk();

    expect($plan->fresh()->installments()->pluck('amount')->all())->toBe([35_700, 30_000, 53_300]);
});

it('words a future payment date without technical field paths in Studio, API and MCP', function () {
    [, $plan] = tickPlan();
    $first = tickRow($plan, 0);
    $future = '2026-08-21';

    // Studio plan update
    $studioErrors = tickInPlan($plan, ['paid'], $future)
        ->assertSessionHasErrors('installments.0.paid_on')
        ->getSession()->get('errors')->get('installments.0.paid_on');

    expect($studioErrors[0])->toContain('Bezahlt am')
        ->and($studioErrors[0])->not->toContain('installments.0.paid_on');

    // Studio markPaid
    $markErrors = $this->actingAs(staffMember(StaffRole::Admin), 'staff')->from('/')
        ->post("/raten/{$first->public_id}/bezahlt", ['paid_on' => $future, 'method' => 'transfer'])
        ->assertSessionHasErrors('paid_on')
        ->getSession()->get('errors')->get('paid_on');

    expect($markErrors[0])->toContain('Bezahlt am')
        ->and($markErrors[0])->not->toContain('paid_on');

    // API + MCP update_payment_plan
    useSurface(Surface::API);
    $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
    $payload = [
        'total' => 119_000,
        'installments' => [
            ['public_id' => $first->public_id, 'amount' => 119_000, 'due_on' => '2026-09-01', 'status' => 'paid', 'paid_on' => $future],
        ],
    ];

    $apiMessage = $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'auric-785-future-api')
        ->patchJson("/api/payment-plans/{$plan->public_id}", $payload)
        ->assertUnprocessable()
        ->json('errors.installments\.0\.paid_on.0')
        ?? $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', 'auric-785-future-api-2')
            ->patchJson("/api/payment-plans/{$plan->public_id}", $payload)
            ->json('message');

    expect($apiMessage)->toContain('Bezahlt am')
        ->and($apiMessage)->not->toContain('installments.0.paid_on');

    request()->headers->set('Authorization', $bearer);
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'update_payment_plan'));

    CrmServer::tool($tool, ['payment_plan' => $plan->public_id, ...$payload])
        ->assertHasErrors()
        ->assertSee('Bezahlt am')
        ->assertDontSee('installments.0.paid_on');
});

it('edits paid_on of a dated tick across settled plan, issued Schlussrechnung, Storno, Teilzahlung, §19/USt and two quotes without rewriting frozen PDFs or Stripe', function (string $vatMode) {
    app(UpdateStudioSetting::class)('vat_mode', $vatMode, null);
    [$project, $plan] = tickPlan();
    $secondQuote = auric444cQuote($project, $vatMode === 'small_business' ? 53_500 : 50_000, $vatMode === 'small_business' ? 0 : 700);
    $plan->update(['total' => 172_500]);
    $extra = $plan->installments()->create(['amount' => 53_500, 'due_on' => '2026-09-01', 'sort_order' => 3, 'quote_id' => $secondQuote->id]);
    $plan = $plan->fresh('installments');

    // Rate 0: dated tick (issued) -> editable. Rate 1: Stripe payment -> NOT editable.
    // Rate 2: dated tick Schlussrechnung -> editable. Extra: partial -> NOT editable, and another voided -> NOT editable.
    tickInPlan($plan, [0 => 'paid', 2 => 'paid'], '2026-08-10')->assertSessionHasNoErrors();
    $r0 = tickRow($plan, 0);
    $r1 = tickRow($plan, 1);
    $r2 = tickRow($plan, 2);

    $inv0 = app(IssueInvoice::class)($r0->fresh())->fresh();
    $inv1 = app(IssueInvoice::class)($r1->fresh())->fresh();
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Stripe, '2026-08-12', 'pi_stripe_777', checkoutSessionId: 'cs_stripe_777');
    $inv2 = app(IssueInvoice::class)($r2->fresh())->fresh(); // Schlussrechnung
    $invExtra = app(IssueInvoice::class)($extra->fresh())->fresh();
    app(MarkInstallmentPaid::class)($extra->fresh(), SettledVia::Transfer, '2026-08-13', null, amount: 10_000); // Teilzahlung

    // Freeze PDF + snapshot for inv0 (simulating sent/rendered PDF).
    $pdfPath = "invoices/{$inv0->tenant_id}/{$inv0->public_id}.pdf";
    app(RenderInvoicePdf::class)->forInvoice($inv0->fresh(), snapshotPath: $pdfPath);
    Storage::disk('documents')->put($pdfPath, '%PDF-1.4 frozen-777');
    $inv0->update(['pdf_path' => $pdfPath, 'sent_at' => now()]);
    $frozenSnapshot = Storage::disk('documents')->get(MergeDataSnapshot::pathFor($pdfPath));
    $frozenPdf = Storage::disk('documents')->get($pdfPath);
    $beforeItems = $inv0->items()->get()->map->only(['title', 'unit_price', 'vat_rate'])->all();

    // Settle plan so we verify settled plan still allows editing dated ticks.
    $plan->forceFill(['settled_at' => now()])->save();

    $admin = staffMember(StaffRole::Admin);

    // Edit paid_on on issued Anzahlung (inv0) and issued Schlussrechnung (inv2).
    $this->actingAs($admin, 'staff')->patch("/raten/{$r0->public_id}/eingang", ['paid_on' => '2026-08-05'])->assertSessionHasNoErrors();
    $this->actingAs($admin, 'staff')->patch("/raten/{$r2->public_id}/eingang", ['paid_on' => '2026-08-06'])->assertSessionHasNoErrors();

    // Stripe and Partial payments must be refused.
    $this->actingAs($admin, 'staff')->patch("/raten/{$r1->public_id}/eingang", ['paid_on' => '2026-08-01'])->assertSessionHasErrors('installment');
    $this->actingAs($admin, 'staff')->patch("/raten/{$extra->public_id}/eingang", ['paid_on' => '2026-08-01'])->assertSessionHasErrors('installment');

    // Amount, invoice number, tax, positions and frozen PDF/snapshot are unchanged.
    expect($r0->fresh()->paid_on->toDateString())->toBe('2026-08-05')
        ->and((int) $r0->fresh()->amount)->toBe(35_700)
        ->and($inv0->fresh()->number)->toBe($inv0->number)
        ->and($inv0->items()->get()->map->only(['title', 'unit_price', 'vat_rate'])->all())->toBe($beforeItems)
        ->and(Storage::disk('documents')->get($pdfPath))->toBe($frozenPdf)
        ->and(Storage::disk('documents')->get(MergeDataSnapshot::pathFor($pdfPath)))->toBe($frozenSnapshot)
        ->and($inv2->was_final)->toBeTrue()
        ->and($r2->fresh()->paid_on->toDateString())->toBe('2026-08-06');

    // CSV reflects corrected dates.
    $rows = exportedRows();
    expect($rows[$inv0->number][8])->toBe('05.08.2026')
        ->and($rows[$inv2->number][8])->toBe('06.08.2026')
        ->and($rows[$inv1->number][8])->toBe('12.08.2026');

    // Visible Studio invoice page shows corrected date in settledOn and editableTicks.
    $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$inv0->public_id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.row.settledOn', '2026-08-05')
            ->where('invoice.editableTicks', [[
                'id' => $r0->public_id,
                'label' => 'Anzahlung',
                'paidOn' => '2026-08-05',
            ]]));

    // Visible Studio project page shows corrected paidOn on the settled plan.
    $this->actingAs($admin, 'staff')
        ->get("/auftraege/{$project->public_id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('header.paymentPlan.installments.0.paidOn', '2026-08-05')
            ->where('header.paymentPlan.installments.2.paidOn', '2026-08-06'));
})->with(['standard', 'small_business']);

it('exposes every dated tick on a Sammelrechnung and lets each be edited independently', function () {
    [, $plan] = tickPlan();
    $r0 = tickRow($plan, 0);
    $r1 = tickRow($plan, 1);
    $r2 = tickRow($plan, 2);

    tickInPlan($plan, [0 => 'paid'], '2026-08-04')->assertSessionHasNoErrors();
    $r1->update([
        'status' => PaymentInstallmentStatus::Paid,
        'paid_on' => '2026-08-08',
        'paid_amount' => 35_700,
        'settled_via' => null,
    ]);

    $invoice = app(IssueInvoice::class)(collect([$r0->fresh(), $r1->fresh(), $r2->fresh()]))->fresh();
    app(MarkInstallmentPaid::class)($r2->fresh(), SettledVia::Transfer, '2026-08-07', 'UEB-SAMMEL-777');

    $admin = staffMember(StaffRole::Admin);

    $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.editableTicks', [
                ['id' => $r0->public_id, 'label' => 'Anzahlung', 'paidOn' => '2026-08-04'],
                ['id' => $r1->public_id, 'label' => '2. Rate', 'paidOn' => '2026-08-08'],
            ]));

    $this->actingAs($admin, 'staff')->patch("/raten/{$r0->public_id}/eingang", ['paid_on' => '2026-08-02'])->assertSessionHasNoErrors();
    $this->actingAs($admin, 'staff')->patch("/raten/{$r1->public_id}/eingang", ['paid_on' => '2026-08-11'])->assertSessionHasNoErrors();
    $this->actingAs($admin, 'staff')->patch("/raten/{$r2->public_id}/eingang", ['paid_on' => '2026-08-01'])->assertSessionHasErrors('installment');

    expect($r0->fresh()->paid_on->toDateString())->toBe('2026-08-02')
        ->and($r1->fresh()->paid_on->toDateString())->toBe('2026-08-11')
        ->and($r2->fresh()->paid_on->toDateString())->toBe('2026-08-07');

    $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.row.settledOn', '2026-08-11')
            ->where('invoice.editableTicks', [
                ['id' => $r0->public_id, 'label' => 'Anzahlung', 'paidOn' => '2026-08-02'],
                ['id' => $r1->public_id, 'label' => '2. Rate', 'paidOn' => '2026-08-11'],
            ]));

    expect(exportedRows()[$invoice->number][8])->toBe('11.08.2026');
});

it('locks date editing on rates cancelled via CancelInvoice while keeping live dated ticks editable', function () {
    [$project, $plan] = tickPlan();
    $r0 = tickRow($plan, 0);
    $r1 = tickRow($plan, 1);
    $r2 = tickRow($plan, 2);

    tickInPlan($plan, [0 => 'paid', 1 => 'paid'], '2026-08-10')->assertSessionHasNoErrors();
    $inv0 = app(IssueInvoice::class)($r0->fresh())->fresh();
    $inv1 = app(IssueInvoice::class)($r1->fresh())->fresh();
    $inv2 = app(IssueInvoice::class)($r2->fresh())->fresh();

    // Paid dated tick refuses Storno directly.
    expect(fn () => app(CancelInvoice::class)($inv0->fresh(), CancellationKind::Void, 'Fehler'))
        ->toThrow(ValidationException::class, __('payments.cancelPaidRefused'));

    // Real Storno (Correction) after Undo on a previously dated tick, plus real Storno (Void) on an open rate.
    app(UndoInstallmentPayment::class)($r1->fresh());
    app(CancelInvoice::class)($inv1->fresh(), CancellationKind::Correction, 'Falscher Empfänger');
    app(CancelInvoice::class)($inv2->fresh(), CancellationKind::Void, 'Entfällt');

    $admin = staffMember(StaffRole::Admin);

    foreach ([$r1, $r2] as $cancelledRate) {
        $this->actingAs($admin, 'staff')
            ->patch("/raten/{$cancelledRate->public_id}/eingang", ['paid_on' => '2026-08-05'])
            ->assertSessionHasErrors('installment');

        expect($cancelledRate->fresh()->paid_on)->toBeNull()
            ->and($cancelledRate->fresh()->status)->toBe(PaymentInstallmentStatus::Cancelled);
    }

    foreach ([$inv1, $inv2] as $cancelledInvoice) {
        $this->actingAs($admin, 'staff')
            ->get("/rechnungen/{$cancelledInvoice->public_id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('invoice.row.status', 'cancelled')
                ->where('invoice.editableTicks', []));
    }

    // Live dated tick on the same plan stays editable even after Storno and settlement.
    $plan->forceFill(['settled_at' => now()])->save();

    $this->actingAs($admin, 'staff')
        ->patch("/raten/{$r0->public_id}/eingang", ['paid_on' => '2026-08-04'])
        ->assertSessionHasNoErrors();

    $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$inv0->public_id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.row.settledOn', '2026-08-04')
            ->where('invoice.editableTicks', [[
                'id' => $r0->public_id,
                'label' => 'Anzahlung',
                'paidOn' => '2026-08-04',
            ]]));

    $rows = exportedRows();
    expect($rows[$inv0->number][8])->toBe('04.08.2026')
        ->and($rows[$inv1->number][8])->toBe('')
        ->and($rows[$inv1->number][9])->toBe('Storniert')
        ->and($rows[$inv2->number][8])->toBe('')
        ->and($rows[$inv2->number][9])->toBe('Storniert');
});

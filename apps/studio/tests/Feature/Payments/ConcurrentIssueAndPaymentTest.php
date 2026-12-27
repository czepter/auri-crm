<?php

use App\Crm\Models\ClientCase;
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
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Data\InvoiceRowData;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Data\PortalPaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

/** @return array{ClientCase, PaymentPlan} */
function auric787Plan(array $amounts = [35_700, 83_300], string $vatMode = 'standard'): array
{
    app(UpdateStudioSetting::class)('vat_mode', $vatMode, null);
    $project = bookedContactProject();
    $quote = auric444cQuote($project, $vatMode === 'small_business' ? array_sum($amounts) : (int) round(array_sum($amounts) / 1.19));
    $plan = app(CreatePaymentPlan::class)($project, array_sum($amounts), array_fill(0, count($amounts), '2026-09-01'));

    foreach ($plan->installments()->get() as $index => $row) {
        $row->update(['amount' => $amounts[$index], 'quote_id' => $quote->id]);
    }

    return [$project->fresh(), $plan->fresh('installments')];
}

/** Forces IssueInvoice to commit right after route-model binding loads the rate. */
function raceIssueDuringLoad(PaymentInstallment $rate): void
{
    $fired = false;

    Event::listen('eloquent.retrieved: '.PaymentInstallment::class, function (PaymentInstallment $loaded) use ($rate, &$fired) {
        if ($fired || $loaded->id !== $rate->id || $loaded->isInvoiced()) {
            return;
        }

        $fired = true;
        app(IssueInvoice::class)(PaymentInstallment::findOrFail($rate->id));
    });
}

it('keeps full and partial payments when Studio markPaid overlaps with issuing the rate', function (?int $amount, PaymentInstallmentStatus $expectedStatus, int $expectedPaid) {
    [$project, $plan] = auric787Plan();
    $rate = $plan->installments->first();

    raceIssueDuringLoad($rate);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->from('/')
        ->post("/raten/{$rate->public_id}/bezahlt", array_filter([
            'paid_on' => '2026-08-19',
            'method' => 'transfer',
            'reference' => 'UEB-787',
            'amount' => $amount,
        ], fn ($value) => $value !== null))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $fresh = $rate->fresh('invoice');

    expect($fresh->isInvoiced())->toBeTrue()
        ->and($fresh->status)->toBe($expectedStatus)
        ->and((int) $fresh->paid_amount)->toBe($expectedPaid)
        ->and($fresh->paid_on?->toDateString())->toBe('2026-08-19')
        ->and($fresh->settled_via)->toBe(SettledVia::Transfer)
        ->and(PaymentPlanData::fromModel($plan->fresh('installments'))->openTotal)->toBe(119_000 - $expectedPaid)
        ->and(PortalPaymentPlanData::forCase($project->fresh())->paidTotal)->toBe($expectedPaid);
})->with([
    'full payment' => [null, PaymentInstallmentStatus::Paid, 35_700],
    'partial payment' => [15_000, PaymentInstallmentStatus::Partial, 15_000],
]);

it('keeps payment when API and MCP record_payment overlap with issuing the rate', function (string $channel) {
    [, $plan] = auric787Plan();
    $rate = $plan->installments->first();

    useSurface(Surface::API);
    $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());

    raceIssueDuringLoad($rate);

    if ($channel === 'api') {
        $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', 'auric-787-api')
            ->postJson("/api/payment-installments/{$rate->public_id}/paid", [
                'paid_on' => '2026-08-19',
                'method' => 'transfer',
                'reference' => 'API-787',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.paidAmount', 35_700)
            ->assertJsonPath('data.paidOn', '2026-08-19');
    } else {
        request()->headers->set('Authorization', $bearer);
        $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'record_payment'));

        CrmServer::tool($tool, [
            'installment' => $rate->public_id,
            'paid_on' => '2026-08-19',
            'method' => 'transfer',
            'reference' => 'MCP-787',
        ])->assertOk()->assertSee('"paidAmount":35700');
    }

    $fresh = $rate->fresh();
    expect($fresh->isInvoiced())->toBeTrue()
        ->and($fresh->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $fresh->paid_amount)->toBe(35_700)
        ->and($fresh->paid_on?->toDateString())->toBe('2026-08-19');
})->with(['api', 'mcp']);

it('keeps payment when Schlussrechnung issue overlaps with MarkInstallmentPaid', function () {
    [$project, $plan] = auric787Plan();
    [$deposit, $final] = $plan->installments->all();
    app(IssueInvoice::class)($deposit);

    raceIssueDuringLoad($final);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->from('/')
        ->post("/raten/{$final->public_id}/bezahlt", [
            'paid_on' => '2026-08-19',
            'method' => 'transfer',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $fresh = $final->fresh('invoice');
    expect($fresh->isInvoiced())->toBeTrue()
        ->and($fresh->invoice->was_final)->toBeTrue()
        ->and($fresh->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $fresh->paid_amount)->toBe(83_300)
        ->and(PortalPaymentPlanData::forCase($project->fresh())->paidTotal)->toBe(83_300)
        ->and(PortalPaymentPlanData::forCase($project->fresh())->openTotal)->toBe(35_700);
});

it('refuses with a clear error when Tab B issues a rate and Tab A saves Bezahlt in Studio, API and MCP', function (string $channel) {
    [, $plan] = auric787Plan();
    [$first, $second] = $plan->installments->all();

    // Tab B issues the first rate after Tab A loaded the payment plan dialog.
    app(IssueInvoice::class)($first->fresh());

    $payload = [
        'total' => 119_000,
        'installments' => [
            ['public_id' => $first->public_id, 'amount' => 35_700, 'due_on' => '2026-09-01', 'status' => 'paid', 'paid_on' => '2026-08-19'],
            ['public_id' => $second->public_id, 'amount' => 83_300, 'due_on' => '2026-09-01', 'status' => 'scheduled', 'paid_on' => null],
        ],
    ];

    if ($channel === 'studio') {
        $this->actingAs(staffMember(StaffRole::Admin), 'staff')
            ->from('/')
            ->patch("/zahlungsplaene/{$plan->public_id}", $payload)
            ->assertSessionHasErrors('installments.0.status');
    } elseif ($channel === 'api') {
        useSurface(Surface::API);
        $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());

        $this->withHeader('Authorization', $bearer)
            ->withHeader('Idempotency-Key', 'auric-787-tab-api')
            ->patchJson("/api/payment-plans/{$plan->public_id}", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('installments.0.status');
    } else {
        useSurface(Surface::API);
        $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
        request()->headers->set('Authorization', $bearer);
        $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'update_payment_plan'));

        CrmServer::tool($tool, ['payment_plan' => $plan->public_id, ...$payload])
            ->assertHasErrors();
    }

    expect($first->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and((int) $first->fresh()->paid_amount)->toBe(0);
})->with(['studio', 'api', 'mcp']);

it('keeps Studio, Portal and PDF consistent across Storno, §19/USt and two quotes after concurrent issue and payment', function (string $vatMode) {
    [$project, $plan] = auric787Plan([35_700, 83_300], $vatMode);
    $secondQuote = auric444cQuote($project, $vatMode === 'small_business' ? 53_500 : 50_000, $vatMode === 'small_business' ? 0 : 700);
    $plan->update(['total' => 172_500]);
    $third = $plan->installments()->create([
        'amount' => 53_500,
        'due_on' => '2026-09-01',
        'sort_order' => 2,
        'quote_id' => $secondQuote->id,
    ]);
    $plan = $plan->fresh('installments');
    [$first, $second] = $plan->installments->all();

    // Concurrent issue + partial payment on first rate.
    raceIssueDuringLoad($first);
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post("/raten/{$first->public_id}/bezahlt", [
            'paid_on' => '2026-08-19',
            'method' => 'transfer',
            'amount' => 15_000,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    // Issue and void the second quote's rate.
    $voided = app(IssueInvoice::class)($third->fresh());
    app(CancelInvoice::class)($voided, CancellationKind::Void, 'Entfällt');

    $firstInvoice = $first->fresh('invoice')->invoice;
    $studioPlan = PaymentPlanData::fromModel($plan->fresh('installments'));
    $portalPlan = PortalPaymentPlanData::forCase($project->fresh());
    $invoiceRow = InvoiceRowData::fromModel($firstInvoice->fresh(['installments', 'creditNotes', 'views']));
    $invoiceDetail = InvoiceDetailData::fromModel($firstInvoice->fresh());
    $pdfHtml = app(RenderInvoicePdf::class)->forInvoice($firstInvoice->fresh(['items.installment', 'installments', 'contact', 'case']));

    expect($studioPlan->total)->toBe(119_000)
        ->and($studioPlan->openTotal)->toBe(104_000)
        ->and($portalPlan->total)->toBe(119_000)
        ->and($portalPlan->paidTotal)->toBe(15_000)
        ->and($portalPlan->openTotal)->toBe(20_700)
        ->and($invoiceRow->status)->toBe('partial')
        ->and($invoiceRow->paidAmount)->toBe(15_000)
        ->and($invoiceRow->openAmount)->toBe(20_700)
        ->and($invoiceDetail->gross)->toBe(35_700)
        ->and($pdfHtml)->toContain($firstInvoice->number)
        ->and($pdfHtml)->toContain('357,00');

    // Visible Studio invoice page renders matching status and amounts.
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get("/rechnungen/{$firstInvoice->public_id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.row.status', 'partial')
            ->where('invoice.row.paidAmount', 15_000)
            ->where('invoice.row.openAmount', 20_700));

    // Visible Portal plan and invoice page render matching status and amounts.
    $project->update(['portal_visible' => true]);
    app(UpdateStudioSetting::class)('portal_payment_status_enabled', true, null);
    useSurface(Surface::PORTAL);
    $this->actingAs($project->primaryContact(), 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('plan.total', 119_000)
            ->where('plan.paidTotal', 15_000)
            ->where('plan.openTotal', 20_700)
            ->where('plan.installments.0.status', 'partial')
            ->where('plan.installments.0.paidAmount', 15_000));

    $this->actingAs($project->primaryContact(), 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$firstInvoice->public_id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.number', $firstInvoice->number)
            ->where('invoice.status', 'partial')
            ->where('invoice.statusLabel', 'Teilzahlung'));
})->with(['standard', 'small_business']);

<?php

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
use App\Payments\Actions\UpdatePaymentPlan;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Data\PortalPaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\Invoice;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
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

it('requires positive amount and date to mark a rate paid in Studio and API', function () {
    $project = bookedContactProject();
    $quote = auric444cQuote($project, 100_000);
    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01', '2026-10-01']);
    [$first, $second] = $plan->installments()->get()->all();
    $first->update(['amount' => 0, 'quote_id' => $quote->id]);
    $second->update(['amount' => 119_000, 'quote_id' => $quote->id]);

    $admin = staffMember(StaffRole::Admin);

    // Studio plan tick: 0-cent rate cannot be marked paid.
    $this->actingAs($admin, 'staff')->from('/')
        ->patch("/zahlungsplaene/{$plan->public_id}", [
            'total' => 119_000,
            'installments' => [
                ['public_id' => $first->public_id, 'amount' => 0, 'due_on' => '2026-09-01', 'status' => 'paid', 'paid_on' => '2026-08-19'],
                ['public_id' => $second->public_id, 'amount' => 119_000, 'due_on' => '2026-10-01', 'status' => 'scheduled', 'paid_on' => null],
            ],
        ])
        ->assertSessionHasErrors('installments.0.amount');

    // Studio markPaid: 0-cent remaining cannot be marked paid.
    $this->actingAs($admin, 'staff')->from('/')
        ->post("/raten/{$first->public_id}/bezahlt", [
            'paid_on' => '2026-08-19',
            'method' => 'transfer',
        ])
        ->assertSessionHasErrors('amount');

    // API plan tick + markPaid: 0-cent rate cannot be marked paid.
    useSurface(Surface::API);
    $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'auric-788-zero-plan')
        ->patchJson("/api/payment-plans/{$plan->public_id}", [
            'total' => 119_000,
            'installments' => [
                ['public_id' => $first->public_id, 'amount' => 0, 'due_on' => '2026-09-01', 'status' => 'paid', 'paid_on' => '2026-08-19'],
                ['public_id' => $second->public_id, 'amount' => 119_000, 'due_on' => '2026-10-01', 'status' => 'scheduled', 'paid_on' => null],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('installments.0.amount');

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'auric-788-zero-paid')
        ->postJson("/api/payment-installments/{$first->public_id}/paid", [
            'paid_on' => '2026-08-19',
            'method' => 'transfer',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');

    expect($first->fresh()->status)->toBe(PaymentInstallmentStatus::Scheduled);
});

it('rejects a 0-cent rate with manual method=stripe in Studio, API and MCP', function () {
    $project = bookedContactProject();
    $quote = auric444cQuote($project, 100_000);
    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01', '2026-10-01']);
    [$first, $second] = $plan->installments()->get()->all();
    $first->update(['amount' => 0, 'quote_id' => $quote->id]);
    $second->update(['amount' => 119_000, 'quote_id' => $quote->id]);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->from('/')
        ->post("/raten/{$first->public_id}/bezahlt", [
            'paid_on' => '2026-08-19',
            'method' => 'stripe',
        ])
        ->assertSessionHasErrors('amount');

    useSurface(Surface::API);
    $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'auric-788-zero-stripe-api')
        ->postJson("/api/payment-installments/{$first->public_id}/paid", [
            'paid_on' => '2026-08-19',
            'method' => 'stripe',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');

    request()->headers->set('Authorization', $bearer);
    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'record_payment'));

    CrmServer::tool($tool, [
        'installment' => $first->public_id,
        'paid_on' => '2026-08-19',
        'method' => 'stripe',
    ])->assertHasErrors();

    expect($first->fresh()->status)->toBe(PaymentInstallmentStatus::Scheduled)
        ->and((int) $first->fresh()->paid_amount)->toBe(0)
        ->and($first->fresh()->paid_on)->toBeNull();
});

it('counts undated legacy ticks in Portal and Studio sums across Schlussrechnung, Storno, Teilzahlung, §19/USt and two quotes', function (string $vatMode) {
    app(UpdateStudioSetting::class)('vat_mode', $vatMode, null);
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    app(UpdateStudioSetting::class)('portal_payment_status_enabled', true, null);

    $quoteA = auric444cQuote($project, $vatMode === 'small_business' ? 119_000 : 100_000, $vatMode === 'small_business' ? 0 : 1900);
    $quoteB = auric444cQuote($project, $vatMode === 'small_business' ? 53_500 : 50_000, $vatMode === 'small_business' ? 0 : 700);

    $plan = app(CreatePaymentPlan::class)($project, 172_500, ['2026-09-01', '2026-10-01', '2026-11-01', '2026-12-01']);
    [$r1, $r2, $r3, $r4] = $plan->installments()->get()->all();
    $r1->update(['amount' => 35_700, 'quote_id' => $quoteA->id]);
    $r2->update(['amount' => 40_000, 'quote_id' => $quoteA->id]);
    $r3->update(['amount' => 43_300, 'quote_id' => $quoteA->id]);
    $r4->update(['amount' => 53_500, 'quote_id' => $quoteB->id]);

    // r1: legacy undated tick with paid_amount = 0.
    $r1->update(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => null, 'paid_amount' => 0, 'settled_via' => null]);
    $inv1 = app(IssueInvoice::class)($r1->fresh())->fresh();

    // r2: invoiced with partial payment 150 EUR.
    $inv2 = app(IssueInvoice::class)($r2->fresh())->fresh();
    app(MarkInstallmentPaid::class)($r2->fresh(), SettledVia::Transfer, '2026-08-18', null, amount: 15_000);

    // r3: Schlussrechnung for quote A, invoiced and open.
    $inv3 = app(IssueInvoice::class)($r3->fresh())->fresh();

    // r4: quote B, invoiced then voided (Storno).
    $inv4 = app(IssueInvoice::class)($r4->fresh())->fresh();
    app(CancelInvoice::class)($inv4, CancellationKind::Void, 'Entfällt');

    $studio = PaymentPlanData::fromModel($plan->fresh('installments'));
    $portal = PortalPaymentPlanData::forCase($project->fresh());

    // Live total: 119_000 (r4 voided). Paid: 35_700 (undated r1) + 15_000 (partial r2) = 50_700.
    // Open: 25_000 (r2 remainder) + 43_300 (r3 Schlussrechnung) = 68_300.
    expect($inv3->was_final)->toBeTrue()
        ->and($studio->total)->toBe(119_000)
        ->and($studio->openTotal)->toBe(68_300)
        ->and($portal->total)->toBe(119_000)
        ->and($portal->paidTotal)->toBe(50_700)
        ->and($portal->openTotal)->toBe(68_300)
        ->and($portal->paidTotal + $portal->openTotal)->toBe($portal->total);

    // Portal page and PDF agree on amounts.
    $pdfHtml = app(RenderInvoicePdf::class)->forInvoice($inv3->fresh(['items.installment', 'installments', 'contact', 'case']));
    expect($pdfHtml)->toContain($inv3->number)
        ->and($pdfHtml)->toContain('433,00');

    // CSV export succeeds, marks undated legacy tick without inventing a date.
    $csv = $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get('/einstellungen/rechnungen/export?jahr=2026')
        ->assertOk()
        ->streamedContent();

    $rows = collect(explode("\n", trim(substr($csv, 3))))->skip(1)
        ->map(fn (string $line) => str_getcsv($line, ';', '"', '\\'))->keyBy(0)->all();

    expect(array_keys($rows))->toBe([$inv1->number, $inv2->number, $inv3->number, $inv4->number])
        ->and($rows[$inv1->number][8])->toBe('')
        ->and($rows[$inv1->number][12])->toBe(__('payments.tickUndated'))
        ->and($rows[$inv2->number][9])->toBe('Teilzahlung')
        ->and($rows[$inv4->number][9])->toBe('Storniert');

    // Portal screen shows consistent sums.
    useSurface(Surface::PORTAL);
    $this->actingAs($project->primaryContact(), 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('plan.total', 119_000)
            ->where('plan.paidTotal', 50_700)
            ->where('plan.openTotal', 68_300));
})->with(['standard', 'small_business']);

it('flags an amountless dated legacy tick in CSV and allows backfilling it on a settled plan', function () {
    $project = bookedContactProject();
    $quote = auric444cQuote($project, 100_000);
    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01']);
    $rate = $plan->installments()->sole();
    $rate->update(['quote_id' => $quote->id, 'status' => PaymentInstallmentStatus::Paid, 'paid_on' => '2026-07-10', 'paid_amount' => 0, 'settled_via' => null]);
    $invoice = app(IssueInvoice::class)($rate->fresh())->fresh();
    $plan->forceFill(['settled_at' => now()])->save();

    $admin = staffMember(StaffRole::Admin);
    $csv = $this->actingAs($admin, 'staff')
        ->get('/einstellungen/rechnungen/export?jahr=2026')
        ->assertOk()
        ->streamedContent();

    $rows = collect(explode("\n", trim(substr($csv, 3))))->skip(1)
        ->map(fn (string $line) => str_getcsv($line, ';', '"', '\\'))->keyBy(0)->all();

    expect($rows[$invoice->number][8])->toBe('10.07.2026')
        ->and($rows[$invoice->number][12])->toBe(__('payments.tickAmountless'));

    $this->actingAs($admin, 'staff')
        ->patch("/raten/{$rate->public_id}/eingang", ['paid_on' => '2026-07-10'])
        ->assertSessionHasNoErrors();

    expect((int) $rate->fresh()->paid_amount)->toBe(119_000);
});

it('aborts the CSV export completely with a visible error naming the failing invoice', function () {
    Exceptions::fake();
    $project = bookedContactProject();
    $quote = auric444cQuote($project, 100_000);
    $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01']);
    $rate = $plan->installments()->sole();
    $rate->update(['quote_id' => $quote->id]);
    app(IssueInvoice::class)($rate->fresh());

    // Broken imported invoice with empty tax_lines triggers an error during export.
    $broken = Invoice::create([
        'number' => 'RE-2026-BROKEN',
        'issued_at' => '2026-08-15 10:00:00',
        'contact_id' => $project->primaryContact()->id,
        'case_id' => $project->id,
    ]);
    $broken->forceFill(['imported_at' => now(), 'tax_lines' => []])->save();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->from('/rechnungen')
        ->get('/einstellungen/rechnungen/export?jahr=2026')
        ->assertRedirect('/rechnungen')
        ->assertSessionHasErrors(['export' => __('payments.exportFailed', ['number' => 'RE-2026-BROKEN'])]);
});

it('refuses lowering an already-paid unissued rate to 0 EUR in UpdatePaymentPlan', function () {
    $project = bookedContactProject();
    auric444cQuote($project, 100_000);
    $plan = app(CreatePaymentPlan::class)($project, 100_000, ['2026-09-01', '2026-10-01']);
    [$first, $second] = $plan->installments()->orderBy('sort_order')->get()->all();

    // Mark first rate paid with valid amount and date.
    app(UpdatePaymentPlan::class)($plan->fresh(), 100_000, [
        ['public_id' => $first->public_id, 'due_on' => '2026-09-01', 'amount' => 50_000, 'status' => 'paid', 'paid_on' => '2026-08-15'],
        ['public_id' => $second->public_id, 'due_on' => '2026-10-01', 'amount' => 50_000, 'status' => 'scheduled'],
    ]);

    // Lowering the paid rate to 0 EUR must be rejected.
    expect(fn () => app(UpdatePaymentPlan::class)($plan->fresh(), 100_000, [
        ['public_id' => $first->public_id, 'due_on' => '2026-09-01', 'amount' => 0, 'status' => 'paid', 'paid_on' => '2026-08-15'],
        ['public_id' => $second->public_id, 'due_on' => '2026-10-01', 'amount' => 100_000, 'status' => 'scheduled'],
    ]))->toThrow(ValidationException::class);

    expect((int) $first->fresh()->amount)->toBe(50_000)
        ->and((int) $first->fresh()->paid_amount)->toBe(50_000);
});

it('lists both notes in CSV export when a multi-rate invoice has an undated and an amountless tick', function () {
    $project = bookedContactProject();
    auric444cQuote($project, 100_000);
    $plan = app(CreatePaymentPlan::class)($project, 100_000, ['2026-09-01', '2026-10-01']);
    [$first, $second] = $plan->installments()->orderBy('sort_order')->get()->all();

    $first->update(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => null, 'paid_amount' => 50_000, 'settled_via' => null]);
    $second->update(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => '2026-07-10', 'paid_amount' => 0, 'settled_via' => null]);
    $invoice = app(IssueInvoice::class)(collect([$first->fresh(), $second->fresh()]))->fresh();

    $csv = $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get('/einstellungen/rechnungen/export?jahr=2026')
        ->assertOk()
        ->streamedContent();

    $rows = collect(explode("\n", trim(substr($csv, 3))))->skip(1)
        ->map(fn (string $line) => str_getcsv($line, ';', '"', '\\'))->keyBy(0)->all();

    expect($rows[$invoice->number][12])
        ->toBe(__('payments.tickUndated').', '.__('payments.tickAmountless'));
});

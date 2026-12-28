<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Support\DocumentMergeData;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Payments\Actions\AddQuoteInstallments;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Data\PortalPaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\SettledVia;
use App\Payments\Http\Controllers\InvoiceController as AdminInvoiceController;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

/** @return array{0: ClientCase, 1: Quote, 2: Invoice, 3: PaymentInstallment} */
function partlyBilledQuoteScenario(bool $withAnzahlung = false): array
{
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['email' => fake()->unique()->safeEmail()]);
    $project->attachContact($contact, CaseContactRole::Primary);
    markBooked($project);

    // Earlier quote owns the plan so AddQuoteInstallments can attach Quote B's open rate.
    $firstQuote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft, 'number' => 'AN-770-A']);
    $firstQuote->items()->create(['title' => 'Basis', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900, 'sort_order' => 0]);
    $firstQuote->recalculateTotal();
    $firstQuote->refresh()->snapshotVat();
    $firstQuote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft, 'number' => 'AN-770']);
    $item1 = $quote->items()->create(['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 50_000, 'vat_rate' => 1900, 'sort_order' => 0]);
    $item2 = $quote->items()->create(['title' => 'Album', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900, 'sort_order' => 1]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    // Free invoice billing Pos 1 (595,00 €).
    $freeInvoice = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        AdminInvoiceController::positions([
            'case_id' => $project->public_id,
            'items' => [[
                'title' => $item1->title,
                'quantity' => 1,
                'unit_price' => 50_000,
                'vat_rate' => 1900,
                'quote_item_id' => $item1->public_id,
            ]],
        ], strict: true),
        '2026-09-01',
    )->fresh();

    if ($withAnzahlung) {
        $plan = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01', '2026-10-01']);
        $plan->installments()->update(['quote_id' => $quote->id]);
        [$anzahlung, $final] = $plan->installments()->orderBy('sort_order')->get()->all();
        app(IssueInvoice::class)($anzahlung);

        return [$project, $quote, $freeInvoice->fresh(), $final->fresh()];
    }

    $plan = app(CreatePaymentPlan::class)($project, $firstQuote->gross(), ['2026-09-01']);
    $plan->installments()->update(['quote_id' => $firstQuote->id]);

    app(AddQuoteInstallments::class)($project, $quote, null);
    $final = PaymentInstallment::query()->where('quote_id', $quote->id)->sole();

    return [$project, $quote, $freeInvoice->fresh(), $final];
}

it('renders only remaining unbilled items on a partial free-billed Schlussrechnung across Studio, API and MCP without re-listing free-billed items', function (string $channel) {
    [$project, $quote, $freeInvoice, $final] = partlyBilledQuoteScenario();
    $admin = staffMember(StaffRole::Admin);

    if ($channel === 'studio') {
        $this->actingAs($admin, 'staff')
            ->post("/raten/{$final->public_id}/rechnung")
            ->assertSessionHasNoErrors()
            ->assertRedirect();
    } elseif ($channel === 'api') {
        $token = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
        useSurface(Surface::API);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->withHeader('Idempotency-Key', 'api-final-smart-render')
            ->postJson("/api/payment-installments/{$final->public_id}/invoice")
            ->assertOk()
            ->assertJsonPath('warnings', []);
    } else {
        $token = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
        useSurface(Surface::API);
        request()->headers->set('Authorization', 'Bearer '.$token);
        $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_invoice'));

        CrmServer::tool($tool, ['installment' => $final->public_id])->assertOk();
    }

    $issued = $final->fresh()->invoice->fresh(['items.installment', 'installments', 'contact', 'case']);
    $merge = app(InvoiceMergeData::class)->forInvoice($issued)['invoice'];
    $figures = InvoiceFigures::forInvoice($issued);
    $pdf = app(RenderInvoicePdf::class)->forInvoice($issued);

    expect($issued->was_final)->toBeTrue()
        ->and($issued->amount())->toBe(119_000)
        ->and($figures->net)->toBe(100_000)
        ->and($figures->vat)->toBe(19_000)
        ->and(array_column($merge['lines'], 'title'))->toBe(['Album'])
        ->and($merge['totalGross'])->toBe(DocumentMergeData::money(119_000))
        ->and($merge['deviation'])->toBe('')
        ->and($pdf)->toContain('Album')
        ->and($pdf)->not->toContain('Reportage')
        ->and(PortalPaymentPlanData::forCase($project->fresh())->total)->toBe(11_900 + $quote->gross())
        ->and($freeInvoice->fresh()->isCancelled())->toBeFalse();
})->with(['studio', 'api', 'mcp']);

it('deducts an earlier plan Anzahlung and excludes already free-billed items on Schlussrechnung', function () {
    [$project, $quote, $freeInvoice, $final] = partlyBilledQuoteScenario(withAnzahlung: true);
    $admin = staffMember(StaffRole::Admin);
    app(MarkInstallmentPaid::class)($freeInvoice->installments()->sole(), SettledVia::Transfer, '2026-08-20', 'REF-FREE', $admin);

    $issued = app(IssueInvoice::class)($final->fresh(), $admin)->fresh(['items.installment', 'installments', 'contact', 'case']);
    $merge = app(InvoiceMergeData::class)->forInvoice($issued)['invoice'];
    $figures = InvoiceFigures::forInvoice($issued);

    expect($issued->was_final)->toBeTrue()
        ->and(array_column($merge['lines'], 'title'))->toBe(['Album'])
        ->and($merge['deposits'])->toHaveCount(1)
        ->and($merge['totalGross'])->toBe(DocumentMergeData::money(119_000))
        ->and($merge['deviation'])->toBe('')
        ->and($figures->gross)->toBe((int) $final->amount)
        ->and(PortalPaymentPlanData::forCase($project->fresh())->total)->toBe($quote->gross());
});

it('includes all quote items again once a free invoice is cancelled before issuing Schlussrechnung', function () {
    [, , $freeInvoice, $final] = partlyBilledQuoteScenario();
    $admin = staffMember(StaffRole::Admin);

    app(CancelInvoice::class)($freeInvoice->fresh(), CancellationKind::Void, 'Über Zahlungsplan abrechnen', $admin);
    $issued = app(IssueInvoice::class)($final->fresh(), $admin)->fresh(['items.installment', 'installments', 'contact', 'case']);
    $merge = app(InvoiceMergeData::class)->forInvoice($issued)['invoice'];

    expect($issued->was_final)->toBeTrue()
        ->and(array_column($merge['lines'], 'title'))->toBe(['Reportage', 'Album']);
});

it('keeps normal Schlussrechnungen possible: with allowed deviation, with unrelated free invoice, and after full credit note', function () {
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['email' => fake()->unique()->safeEmail()]);
    $project->attachContact($contact, CaseContactRole::Primary);
    markBooked($project);

    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft]);
    $quote->items()->create(['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    app(IssueInvoice::class)->positions(
        $contact,
        $project,
        [['title' => 'Extra-Print', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900]],
        '2026-09-01',
    );

    $plan = app(CreatePaymentPlan::class)($project, 130_000, ['2026-09-01', '2026-10-01']);
    [$first, $second] = $plan->installments()->orderBy('sort_order')->get()->all();
    app(IssueInvoice::class)($first);
    $finalInvoice = app(IssueInvoice::class)($second->fresh())->fresh();

    expect($finalInvoice->was_final)->toBeTrue()
        ->and($finalInvoice->amount())->toBe((int) $second->amount);

    [, , $freeInvoice2, $final2] = partlyBilledQuoteScenario();
    $admin = staffMember(StaffRole::Admin);
    app(MarkInstallmentPaid::class)($freeInvoice2->installments()->sole(), SettledVia::Transfer, '2026-08-20', 'REF-2', $admin);
    app(IssueCreditNote::class)($freeInvoice2->fresh(), $freeInvoice2->amount(), 'Vollständig erstattet', $admin);

    $unblocked = app(IssueInvoice::class)($final2->fresh(), $admin)->fresh(['items.installment', 'installments', 'contact', 'case']);
    $merge = app(InvoiceMergeData::class)->forInvoice($unblocked)['invoice'];

    expect($unblocked->was_final)->toBeTrue()
        ->and(array_column($merge['lines'], 'title'))->toBe(['Reportage', 'Album']);
});

it('never re-lists already free-billed items when all quote lines stand on a partially credited free invoice', function () {
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['email' => fake()->unique()->safeEmail()]);
    $project->attachContact($contact, CaseContactRole::Primary);
    markBooked($project);

    $firstQuote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft, 'number' => 'AN-770-U1']);
    $firstQuote->items()->create(['title' => 'Basis', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900, 'sort_order' => 0]);
    $firstQuote->recalculateTotal();
    $firstQuote->refresh()->snapshotVat();
    $firstQuote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft, 'number' => 'AN-770-U2']);
    $onlyItem = $quote->items()->create(['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $freeInvoice = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        AdminInvoiceController::positions([
            'case_id' => $project->public_id,
            'items' => [[
                'title' => $onlyItem->title,
                'quantity' => 1,
                'unit_price' => 100_000,
                'vat_rate' => 1900,
                'quote_item_id' => $onlyItem->public_id,
            ]],
        ], strict: true),
        '2026-09-01',
    )->fresh();

    $admin = staffMember(StaffRole::Admin);
    app(MarkInstallmentPaid::class)($freeInvoice->installments()->sole(), SettledVia::Transfer, '2026-08-20', 'REF-FULL', $admin);
    app(IssueCreditNote::class)($freeInvoice->fresh(), 20_000, 'Teilgutschrift', $admin);

    $plan = app(CreatePaymentPlan::class)($project, $firstQuote->gross(), ['2026-09-01']);
    $plan->installments()->update(['quote_id' => $firstQuote->id]);
    app(AddQuoteInstallments::class)($project, $quote, null);
    $final = PaymentInstallment::query()->where('quote_id', $quote->id)->sole();

    $issued = app(IssueInvoice::class)($final->fresh(), $admin)->fresh(['items.installment', 'installments', 'contact', 'case']);
    $merge = app(InvoiceMergeData::class)->forInvoice($issued)['invoice'];

    expect($issued->amount())->toBe(20_000)
        ->and($merge['lines'])->toBe([])
        ->and(InvoiceFigures::forInvoice($issued)->rate)->toBe(1900);
});

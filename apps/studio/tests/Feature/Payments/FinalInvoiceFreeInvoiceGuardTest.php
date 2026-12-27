<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Numbering\Enums\DocumentType;
use App\Numbering\Models\NumberCounter;
use App\Payments\Actions\AddQuoteInstallments;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\UpdatePaymentPlan;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\SettledVia;
use App\Payments\Http\Controllers\InvoiceController as AdminInvoiceController;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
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

function nextInvoiceSequence(): int
{
    return NumberCounter::query()
        ->where('document_type', DocumentType::Invoice->value)
        ->count();
}

it('blocks Schlussrechnung for unpaid free invoice across Studio, API and MCP without drawing a number, and unblocks after Storno', function () {
    [$project, , $freeInvoice, $final] = partlyBilledQuoteScenario();
    $admin = staffMember(StaffRole::Admin);
    $expected = __('payments.finalBlockedFreeInvoiceCancel', ['numbers' => $freeInvoice->number]);

    $invoicesBefore = Invoice::query()->count();
    $nextBefore = nextInvoiceSequence();

    // 1. Studio rate endpoint
    $this->actingAs($admin, 'staff')
        ->from('/')
        ->post("/raten/{$final->public_id}/rechnung")
        ->assertSessionHasErrors(['items' => $expected]);

    // 2. Studio invoice builder endpoint
    $this->actingAs($admin, 'staff')
        ->from('/rechnungen/neu')
        ->post('/rechnungen', [
            'case_id' => $project->public_id,
            'items' => [['title' => 'Restbetrag', 'installment_id' => $final->public_id]],
        ])
        ->assertSessionHasErrors(['items' => $expected]);

    expect(Invoice::query()->count())->toBe($invoicesBefore)
        ->and(nextInvoiceSequence())->toBe($nextBefore);

    // 3. API endpoints (installment invoice + invoice from items)
    $token = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
    useSurface(Surface::API);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->withHeader('Idempotency-Key', 'api-final-rate-block')
        ->postJson("/api/payment-installments/{$final->public_id}/invoice")
        ->assertUnprocessable()
        ->assertJsonPath('errors.items.0', $expected);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->withHeader('Idempotency-Key', 'api-final-items-block')
        ->postJson('/api/invoices', [
            'case_id' => $project->public_id,
            'items' => [['title' => 'Restbetrag', 'installment_id' => $final->public_id]],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.items.0', $expected);

    // 4. MCP tools (issue_invoice + issue_invoice_from_items)
    request()->headers->set('Authorization', 'Bearer '.$token);
    $mcpRateTool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_invoice'));
    CrmServer::tool($mcpRateTool, ['installment' => $final->public_id])
        ->assertHasErrors()
        ->assertSee($freeInvoice->number)
        ->assertSee('Storniere zuerst');

    $mcpItemsTool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'issue_invoice_from_items'));
    CrmServer::tool($mcpItemsTool, [
        'case_id' => $project->public_id,
        'items' => [['title' => 'Restbetrag', 'installment_id' => $final->public_id]],
    ])->assertHasErrors()
        ->assertSee($freeInvoice->number)
        ->assertSee('Storniere zuerst');

    // No invoice and no sequence number consumed across all 6 refused calls.
    expect(Invoice::query()->count())->toBe($invoicesBefore)
        ->and(nextInvoiceSequence())->toBe($nextBefore)
        ->and($final->fresh()->invoice_id)->toBeNull();

    // Verify the named next step actually works: cancel the unpaid free invoice, then issue Schlussrechnung.
    app(CancelInvoice::class)($freeInvoice->fresh(), CancellationKind::Void, 'Über Zahlungsplan abrechnen', $admin);
    $issued = app(IssueInvoice::class)($final->fresh(), $admin)->fresh();

    expect($issued->was_final)->toBeTrue()
        ->and($final->fresh()->invoice_id)->toBe($issued->id);
});

it('directs paid free invoice without earlier plan invoice to Neue Rechnung, and Neue Rechnung succeeds', function () {
    [$project, $quote, $freeInvoice, $final] = partlyBilledQuoteScenario();
    $admin = staffMember(StaffRole::Admin);
    app(MarkInstallmentPaid::class)($freeInvoice->installments()->sole(), SettledVia::Transfer, '2026-08-20', 'REF-FREE', $admin);

    $expected = __('payments.finalBlockedFreeInvoiceNew', ['numbers' => $freeInvoice->number]);
    $invoicesBefore = Invoice::query()->count();
    $nextBefore = nextInvoiceSequence();

    $this->actingAs($admin, 'staff')
        ->from('/')
        ->post("/raten/{$final->public_id}/rechnung")
        ->assertSessionHasErrors(['items' => $expected]);

    expect($expected)->toContain($freeInvoice->number)
        ->and($expected)->toContain('Neue Rechnung')
        ->and($expected)->not->toContain('Storniere')
        ->and(Invoice::query()->count())->toBe($invoicesBefore)
        ->and(nextInvoiceSequence())->toBe($nextBefore);

    // Verify the named next step actually works: bill the open quote item via Neue Rechnung.
    $openItem = $quote->items()->where('title', 'Album')->sole();
    $this->actingAs($admin, 'staff')
        ->post('/rechnungen', [
            'case_id' => $project->public_id,
            'contact_id' => $project->primaryContact()->public_id,
            'due_on' => '2026-09-15',
            'items' => [[
                'title' => $openItem->title,
                'quantity' => 1,
                'unit_price' => 100_000,
                'vat_rate' => 1900,
                'quote_item_id' => $openItem->public_id,
            ]],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(Invoice::query()->count())->toBe($invoicesBefore + 1);
});

it('blocks without promising Storno or Neue Rechnung when both a paid free invoice and an earlier plan invoice exist', function () {
    [, , $freeInvoice, $final] = partlyBilledQuoteScenario(withAnzahlung: true);
    $admin = staffMember(StaffRole::Admin);
    app(MarkInstallmentPaid::class)($freeInvoice->installments()->sole(), SettledVia::Transfer, '2026-08-20', 'REF-FREE', $admin);

    $expected = __('payments.finalBlockedFreeInvoiceManual', ['numbers' => $freeInvoice->number]);
    $invoicesBefore = Invoice::query()->count();
    $nextBefore = nextInvoiceSequence();

    $this->actingAs($admin, 'staff')
        ->from('/')
        ->post("/raten/{$final->public_id}/rechnung")
        ->assertSessionHasErrors(['items' => $expected]);

    expect($expected)->toContain($freeInvoice->number)
        ->and($expected)->not->toContain('Storniere')
        ->and($expected)->not->toContain('Neue Rechnung')
        ->and(Invoice::query()->count())->toBe($invoicesBefore)
        ->and(nextInvoiceSequence())->toBe($nextBefore);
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

    // Unrelated ad-hoc free invoice on the same project (no quote_item_id) must NOT block Schlussrechnung.
    app(IssueInvoice::class)->positions(
        $contact,
        $project,
        [['title' => 'Extra-Print', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900]],
        '2026-09-01',
    );

    // Payment plan with intentional deviation from quote (1.300 € instead of 1.190 €).
    $plan = app(CreatePaymentPlan::class)($project, 130_000, ['2026-09-01', '2026-10-01']);
    [$first, $second] = $plan->installments()->orderBy('sort_order')->get()->all();
    app(IssueInvoice::class)($first);
    $finalInvoice = app(IssueInvoice::class)($second->fresh())->fresh();

    expect($finalInvoice->was_final)->toBeTrue()
        ->and($finalInvoice->amount())->toBe((int) $second->amount);

    // Also verify a fully credited free invoice no longer blocks Schlussrechnung.
    [, , $freeInvoice2, $final2] = partlyBilledQuoteScenario();
    $admin = staffMember(StaffRole::Admin);
    app(MarkInstallmentPaid::class)($freeInvoice2->installments()->sole(), SettledVia::Transfer, '2026-08-20', 'REF-2', $admin);
    app(IssueCreditNote::class)($freeInvoice2->fresh(), $freeInvoice2->amount(), 'Vollständig erstattet', $admin);

    $unblocked = app(IssueInvoice::class)($final2->fresh(), $admin)->fresh();
    expect($unblocked->was_final)->toBeTrue();
});

it('does not recommend Neue Rechnung when no unbilled quote lines exist (partial credit note or rateUnknown slider)', function () {
    // Case A: all items of Quote B billed on a paid free invoice with a partial credit note -> unbilled() is empty.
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

    $invoicesBefore = Invoice::query()->count();
    $nextBefore = nextInvoiceSequence();

    $this->actingAs($admin, 'staff')
        ->from('/')
        ->post("/raten/{$final->public_id}/rechnung")
        ->assertSessionHasErrors(['items' => __('payments.finalBlockedFreeInvoiceManual', ['numbers' => $freeInvoice->number])]);

    expect(__('payments.finalBlockedFreeInvoiceManual', ['numbers' => $freeInvoice->number]))
        ->toContain($freeInvoice->number)
        ->not->toContain('Neue Rechnung')
        ->not->toContain('Storniere')
        ->and(Invoice::query()->count())->toBe($invoicesBefore)
        ->and(nextInvoiceSequence())->toBe($nextBefore);

    // Case B: slider quote B with items on paid free invoice, time still open, plus an issued legacy rate without quote_id (belonging to quote A -> rateUnknown).
    $project2 = ClientCase::factory()->create();
    $contact2 = Contact::factory()->create(['email' => fake()->unique()->safeEmail()]);
    $project2->attachContact($contact2, CaseContactRole::Primary);
    markBooked($project2);

    $quoteA = Quote::factory()->create(['case_id' => $project2->id, 'status' => QuoteStatus::Draft, 'number' => 'AN-770-OLD']);
    $quoteA->items()->create(['title' => 'Basis', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900, 'sort_order' => 0]);
    $quoteA->recalculateTotal();
    $quoteA->refresh()->snapshotVat();
    $quoteA->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $sliderQuote = Quote::factory()->create([
        'case_id' => $project2->id,
        'status' => QuoteStatus::Draft,
        'number' => 'AN-770-SLIDER',
        'pricing_mode' => 'choice',
        'hourly_rate' => 10_000,
        'min_hours' => 2,
        'max_hours' => 6,
        'hours' => 4,
    ]);
    $sliderItem = $sliderQuote->items()->create(['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000, 'vat_rate' => 1900, 'sort_order' => 0]);
    $sliderQuote->recalculateTotal();
    $sliderQuote->refresh()->snapshotVat();
    $sliderQuote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    // Legacy plan rate without quote_id, already issued -> triggers rateUnknown for sliderQuote.
    $plan2 = app(CreatePaymentPlan::class)($project2, 10_000, ['2026-09-01']);
    $plan2->installments()->update(['quote_id' => null]);
    app(IssueInvoice::class)($plan2->installments()->sole(), $admin);

    $freeSlider = app(IssueInvoice::class)->positions(
        $contact2,
        $project2,
        AdminInvoiceController::positions([
            'case_id' => $project2->public_id,
            'items' => [[
                'title' => $sliderItem->title,
                'quantity' => 1,
                'unit_price' => 50_000,
                'vat_rate' => 1900,
                'quote_item_id' => $sliderItem->public_id,
            ]],
        ], strict: true),
        '2026-09-01',
    )->fresh();
    app(MarkInstallmentPaid::class)($freeSlider->installments()->sole(), SettledVia::Transfer, '2026-08-20', 'REF-SLIDER', $admin);

    app(AddQuoteInstallments::class)($project2, $sliderQuote, null);
    $finalSlider = PaymentInstallment::query()->where('quote_id', $sliderQuote->id)->sole();

    $this->actingAs($admin, 'staff')
        ->from('/')
        ->post("/raten/{$finalSlider->public_id}/rechnung")
        ->assertSessionHasErrors(['items' => __('payments.finalBlockedFreeInvoiceManual', ['numbers' => $freeSlider->number])]);
});

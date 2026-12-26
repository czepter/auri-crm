<?php

use App\Crm\Models\ClientCase;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\CancellationKind;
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
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// AURIC-444: Raten, Schlussform und Anzahlungen je Angebot.

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

function auric444bQuote(ClientCase $project, string $title, int $net, int $rate): Quote
{
    app(UpdateStudioSetting::class)('vat_rate', $rate, null);

    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft]);
    $quote->items()->create(['title' => $title, 'quantity' => 1, 'unit_price' => $net, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    return $quote->fresh();
}

/**
 * Angebot A (1.190,00 € mit 19 %) und B (535,00 € mit 7 %), Raten abwechselnd: A, B, A, B.
 *
 * @return array{ClientCase, Quote, Quote, array<int, PaymentInstallment>}
 */
function auric444bTwoQuotes(bool $assigned = true): array
{
    $project = bookedContactProject();
    $a = auric444bQuote($project, 'Position A', 100_000, 1900);
    $b = auric444bQuote($project, 'Position B', 50_000, 700);

    $plan = app(CreatePaymentPlan::class)($project, 172_500, ['2026-09-01', '2026-09-02', '2026-09-03', '2026-09-04']);
    $rates = $plan->installments()->orderBy('sort_order')->get()->all();

    foreach ([[35_700, $a], [16_050, $b], [83_300, $a], [37_450, $b]] as $index => [$amount, $quote]) {
        $rates[$index]->update(['amount' => $amount, 'quote_id' => $assigned ? $quote->id : null]);
    }

    return [$project, $a, $b, array_map(fn ($rate) => $rate->fresh(), $rates)];
}

function auric444bMerge(Invoice $invoice): array
{
    return app(InvoiceMergeData::class)->forInvoice($invoice->fresh())['invoice'];
}

it('taxes each rate by its own quote', function () {
    [, , , [$a1, $b1]] = auric444bTwoQuotes();

    $first = InvoiceFigures::forInvoice(app(IssueInvoice::class)($a1)->fresh());
    $second = InvoiceFigures::forInvoice(app(IssueInvoice::class)($b1)->fresh());

    expect([$first->rate, $first->vat])->toBe([1900, 5_700])
        ->and([$second->rate, $second->vat])->toBe([700, 1_050]);
});

it('closes each quote with its own lines and deposits', function () {
    [, , , [$a1, $b1, $a2, $b2]] = auric444bTwoQuotes();
    $depositA = app(IssueInvoice::class)($a1);
    $depositB = app(IssueInvoice::class)($b1);

    $finalA = app(IssueInvoice::class)($a2);
    $merge = auric444bMerge($finalA);

    expect($finalA->fresh()->was_final)->toBeTrue()
        ->and(array_column($merge['lines'], 'title'))->toBe(['Position A'])
        ->and(array_column($merge['deposits'], 'number'))->toBe([$depositA->number]);

    $finalB = app(IssueInvoice::class)($b2->fresh());
    $merge = auric444bMerge($finalB);

    expect($finalB->fresh()->was_final)->toBeTrue()
        ->and(array_column($merge['lines'], 'title'))->toBe(['Position B'])
        ->and(array_column($merge['deposits'], 'number'))->toBe([$depositB->number]);
});

it('refuses rates of two quotes on one invoice', function (string $surface) {
    [$project, , , [$a1, $b1]] = auric444bTwoQuotes();
    $body = [
        'case_id' => $project->public_id,
        'contact_id' => $project->primaryContact()->public_id,
        'due_on' => '2026-12-01',
        'items' => [
            ['title' => 'A', 'installment_id' => $a1->public_id],
            ['title' => 'B', 'installment_id' => $b1->public_id],
        ],
    ];

    if ($surface === 'api') {
        useSurface(Surface::API);
        $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()))
            ->withHeader('Idempotency-Key', 'auric444b');
    } else {
        $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    }

    $this->postJson($surface === 'api' ? '/api/invoices' : '/rechnungen', $body)
        ->assertStatus(422)
        ->assertJsonPath('errors.items.0', 'Raten verschiedener Angebote gehen nur auf getrennte Rechnungen.');

    expect(Invoice::count())->toBe(0);
})->with(['studio', 'api']);

it('keeps the form an invoice was issued with', function () {
    $project = bookedContactProject();
    auric444bQuote($project, 'Position A', 100_000, 1900);
    [$deposit, $last] = app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01', '2026-10-01'])->installments()->orderBy('sort_order')->get();

    $first = app(IssueInvoice::class)($deposit);
    app(CancelInvoice::class)(app(IssueInvoice::class)($last), CancellationKind::Void, 'Leistung entfallen');

    expect(auric444bMerge($first)['lines'])->toBe([]);
});

it('names a rate unclear when several quotes could be meant', function () {
    [$project, $a, , [$a1]] = auric444bTwoQuotes(assigned: false);
    $a1->update(['quote_id' => $a->id]);

    [$assigned, $unclear] = PaymentPlanData::fromModel($project->paymentPlan()->first())->installments;

    expect([$assigned->quoteNumber, $assigned->unclear])->toBe([$a->number, false])
        ->and([$unclear->quoteNumber, $unclear->unclear])->toBe([null, true]);
});

it('gives a rate without a quote to the only accepted one', function () {
    $project = bookedContactProject();
    $quote = auric444bQuote($project, 'Position A', 100_000, 1900);
    app(CreatePaymentPlan::class)($project, 119_000, ['2026-09-01'])->installments()->update(['quote_id' => null]);

    [$rate] = PaymentPlanData::fromModel($project->paymentPlan()->first())->installments;

    expect([$rate->quoteNumber, $rate->unclear])->toBe([$quote->number, false]);
});

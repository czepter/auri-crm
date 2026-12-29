<?php

use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Models\StudioSettings;
use App\Payments\Actions\AssignInstallmentQuote;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\SettledVia;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Payments\Support\MergeDataSnapshot;
use App\Payments\Support\QuoteLines;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\GotenbergClient;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

// AURIC-79: eine Rate mit unklarer Zuordnung nennt keine Angebotsnummer.

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    Cache::store('redis')->flush();
    StudioSettings::query()->update(['portal_payment_status_enabled' => true]);
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    $this->project = bookedContactProject();
    $this->project->update(['portal_visible' => true]);
});

function auric79uQuote($test, string $number, int $net, int $rate): Quote
{
    app(UpdateStudioSetting::class)('vat_rate', $rate, null);
    $quote = Quote::factory()->create(['case_id' => $test->project->id, 'status' => QuoteStatus::Draft, 'number' => $number]);
    $quote->items()->create(['title' => "Position {$number}", 'quantity' => 1, 'unit_price' => $net, 'sort_order' => 0]);
    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
    $test->travel(1)->minutes();

    return $quote->fresh();
}

/** @return array<int, PaymentInstallment> Raten über 357,00 € und 833,00 € aus Angebot A */
function auric79uPlan($test, Quote $a, bool $assigned): array
{
    $plan = app(CreatePaymentPlan::class)($test->project, 119_000, ['2026-09-01', '2026-09-02']);
    $rates = $plan->installments()->orderBy('sort_order')->get()->all();

    foreach ([35_700, 83_300] as $index => $amount) {
        $rates[$index]->update(['amount' => $amount, 'quote_id' => $assigned ? $a->id : null]);
    }

    return array_map(fn (PaymentInstallment $rate) => $rate->fresh(), $rates);
}

function auric79uStoredTitle(Invoice $invoice): string
{
    return (string) DB::table('invoice_items')->where('invoice_id', $invoice->id)->value('title');
}

function auric79uRender(Invoice $invoice): Invoice
{
    test()->mock(GotenbergClient::class)->shouldReceive('htmlToPdf')->andReturn('%PDF-1.4 fake');
    app()->call([new RenderInvoiceJob($invoice), 'handle']);

    return $invoice->fresh();
}

function auric79uPrinted(Invoice $invoice): string
{
    return json_encode(app(InvoiceMergeData::class)->forInvoice($invoice->fresh())['invoice'], JSON_UNESCAPED_UNICODE);
}

/** @return array{int, int, int, int} */
function auric79uFigures(Invoice $invoice): array
{
    $figures = InvoiceFigures::forInvoice($invoice->fresh());

    return [$figures->gross, $figures->net, $figures->vat, $figures->rate];
}

function auric79uAdmin($test)
{
    return $test->actingAs(staffMember(StaffRole::Admin), 'staff');
}

function auric79uBody($test, PaymentInstallment $rate): array
{
    return [
        'case_id' => $test->project->public_id,
        'contact_id' => $test->project->primaryContact()->public_id,
        'due_on' => '2026-12-01',
        'items' => [['title' => 'x', 'installment_id' => $rate->public_id]],
    ];
}

dataset('auric79u issue paths', ['plan', 'studio', 'api']);

function auric79uIssue($test, PaymentInstallment $rate, string $path): Invoice
{
    if ($path === 'plan') {
        return app(IssueInvoice::class)($rate->fresh());
    }

    if ($path === 'api') {
        useSurface(Surface::API);
        $test->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()))
            ->withHeader('Idempotency-Key', "auric79u-{$rate->public_id}")
            ->postJson('/api/invoices', auric79uBody($test, $rate))->assertCreated();
    } else {
        auric79uAdmin($test)->post('/rechnungen', auric79uBody($test, $rate))->assertSessionHasNoErrors();
    }

    return $rate->fresh()->invoice;
}

// AURIC-541: jede unzugeordnete Rate bei mehreren Angeboten wird vor der Ausstellung abgelehnt.
it('refuses issuing an interim invoice while the quote is unclear', function (string $path) {
    $a = auric79uQuote($this, 'AN-A', 100_000, 1900);
    auric79uQuote($this, 'AN-B', 50_000, 700);
    [$first] = auric79uPlan($this, $a, false);

    if ($path === 'plan') {
        expect(fn () => app(IssueInvoice::class)($first->fresh()))
            ->toThrow(ValidationException::class, __('payments.unclearQuoteNotIssuable'));
    } elseif ($path === 'api') {
        useSurface(Surface::API);
        $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()))
            ->withHeader('Idempotency-Key', "auric541-{$first->public_id}")
            ->postJson('/api/invoices', auric79uBody($this, $first))
            ->assertUnprocessable()
            ->assertJsonPath('errors.items.0', __('payments.unclearQuoteNotIssuable'));
    } else {
        auric79uAdmin($this)->from('/rechnungen/neu')
            ->post('/rechnungen', auric79uBody($this, $first))
            ->assertSessionHasErrors(['items' => __('payments.unclearQuoteNotIssuable')]);
    }

    expect(Invoice::count())->toBe(0)->and($first->fresh()->invoice_id)->toBeNull();
})->with('auric79u issue paths');

it('refuses issuing a final invoice while the quote is unclear', function (string $path) {
    $a = auric79uQuote($this, 'AN-A', 100_000, 1900);
    [$first, $last] = auric79uPlan($this, $a, false);
    app(IssueInvoice::class)($first);
    auric79uQuote($this, 'AN-B', 50_000, 700);

    if ($path === 'plan') {
        expect(fn () => app(IssueInvoice::class)($last->fresh()))
            ->toThrow(ValidationException::class, __('payments.unclearQuoteNotIssuable'));
    } elseif ($path === 'api') {
        useSurface(Surface::API);
        $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()))
            ->withHeader('Idempotency-Key', "auric541-final-{$last->public_id}")
            ->postJson('/api/invoices', auric79uBody($this, $last))
            ->assertUnprocessable()
            ->assertJsonPath('errors.items.0', __('payments.unclearQuoteNotIssuable'));
    } else {
        auric79uAdmin($this)->from('/rechnungen/neu')
            ->post('/rechnungen', auric79uBody($this, $last))
            ->assertSessionHasErrors(['items' => __('payments.unclearQuoteNotIssuable')]);
    }

    expect(Invoice::count())->toBe(1)->and($last->fresh()->invoice_id)->toBeNull();
})->with('auric79u issue paths');

it('names no quote in the create screen preview while the quote is unclear', function () {
    $a = auric79uQuote($this, 'AN-A', 100_000, 1900);
    auric79uQuote($this, 'AN-B', 50_000, 700);
    [$first] = auric79uPlan($this, $a, false);

    $response = auric79uAdmin($this)->post('/rechnungen/vorschau', auric79uBody($this, $first))->assertOk();

    expect($response->getContent())->toContain('Anzahlung')->not->toContain('zu Angebot');
});

/** Gestellt, als nur A angenommen war; danach kommt B dazu. */
function auric79uIssuedThenUnclear($test): Invoice
{
    $a = auric79uQuote($test, 'AN-A', 100_000, 1900);
    [$first] = auric79uPlan($test, $a, false);
    $invoice = auric79uRender(app(IssueInvoice::class)($first));
    expect(auric79uStoredTitle($invoice))->toContain(', zu Angebot AN-A, ');
    auric79uQuote($test, 'AN-B', 50_000, 700);

    return $invoice;
}

it('hides the number of an issued rate in the studio and keeps the stored documents', function () {
    $invoice = auric79uIssuedThenUnclear($this);
    $stored = fn () => [
        auric79uStoredTitle($invoice),
        Storage::disk('documents')->get(MergeDataSnapshot::pathFor($invoice->pdf_path)),
        Storage::disk('documents')->get($invoice->pdf_path),
    ];
    $before = $stored();

    $detail = InvoiceDetailData::fromModel($invoice->fresh());
    $sheet = auric79uAdmin($this)->get("/rechnungen/{$invoice->public_id}/vorschau")->assertOk()->getContent();

    expect([$detail->quoteId, $detail->quoteNumber])->toBe([null, null])
        ->and($detail->items[0]['title'])->toStartWith('Anzahlung, ')->not->toContain('zu Angebot')
        ->and($sheet)->toContain('Anzahlung')->not->toContain('AN-A')->not->toContain('AN-B')
        ->and($stored())->toBe($before)
        ->and($before[1])->toContain('zu Angebot AN-A');
});

it('hides the number of an issued rate in the portal', function (bool $frozen) {
    $invoice = auric79uIssuedThenUnclear($this);

    if (! $frozen) {
        $invoice->update(['pdf_path' => null]);
    }

    useSurface(Surface::PORTAL);
    $this->actingAs($this->project->primaryContact(), 'portal')
        ->get("/projekte/{$this->project->public_id}/zahlungen/{$invoice->public_id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('invoice.description', fn (string $description) => str_starts_with($description, 'Anzahlung, ') && ! str_contains($description, 'zu Angebot')));
})->with(['frozen print data' => true, 'live' => false]);

it('hides the number of an issued rate in the API, the mail fields and a credit note', function () {
    $invoice = auric79uIssuedThenUnclear($this);
    app(MarkInstallmentPaid::class)($invoice->installments()->first(), SettledVia::Transfer, '2026-08-20', null);
    $note = app(IssueCreditNote::class)($invoice->fresh(), 10_000, 'Nachlass');
    $merge = app(InvoiceMergeData::class)->forInvoice($invoice->fresh(), $note);

    useSurface(Surface::API);
    $api = $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()))
        ->getJson("/api/invoices/{$invoice->public_id}")->assertOk()->json('data');

    expect([$api['quoteNumber'], $api['items'][0]['title']])->sequence(
        fn ($number) => $number->toBeNull(),
        fn ($title) => $title->not->toContain('zu Angebot'),
    )
        ->and($merge['invoice']['description'])->not->toContain('zu Angebot')
        ->and($merge['creditNote']['description'])->not->toContain('zu Angebot');
});

it('keeps the number of a rate assigned to its quote', function () {
    $a = auric79uQuote($this, 'AN-A', 100_000, 1900);
    auric79uQuote($this, 'AN-B', 50_000, 700);
    [$first, $last] = auric79uPlan($this, $a, true);

    $interim = auric79uRender(app(IssueInvoice::class)($first));
    $final = app(IssueInvoice::class)($last->fresh());

    foreach ([$interim, $final] as $invoice) {
        expect(auric79uStoredTitle($invoice))->toContain(', zu Angebot AN-A, ')
            ->and(auric79uPrinted($invoice))->toContain('zu Angebot AN-A')
            ->and(InvoiceDetailData::fromModel($invoice->fresh())->quoteNumber)->toBe('AN-A');
    }

    expect(auric79uFigures($interim))->toBe([35_700, 30_000, 5_700, 1900])
        ->and(auric79uFigures($final))->toBe([83_300, 70_000, 13_300, 1900]);
});

it('keeps the number of a rate without a quote while only one is accepted', function () {
    $a = auric79uQuote($this, 'AN-A', 100_000, 1900);
    [$first] = auric79uPlan($this, $a, false);
    $invoice = auric79uRender(app(IssueInvoice::class)($first));

    expect(InvoiceDetailData::fromModel($invoice)->quoteNumber)->toBe('AN-A')
        ->and(InvoiceDetailData::fromModel($invoice)->items[0]['title'])->toContain('zu Angebot AN-A')
        ->and(auric79uAdmin($this)->get("/rechnungen/{$invoice->public_id}/vorschau")->getContent())->toContain('zu Angebot AN-A')
        ->and(auric79uFigures($invoice))->toBe([35_700, 30_000, 5_700, 1900]);

    useSurface(Surface::PORTAL);
    $this->actingAs($this->project->primaryContact(), 'portal')
        ->get("/projekte/{$this->project->public_id}/zahlungen/{$invoice->public_id}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('invoice.description', fn (string $description) => str_contains($description, 'zu Angebot AN-A')));
});

// AURIC-541 & R5: Eine unterdeckte zugeordnete Rate wird weder Schlussrechnung noch still was_final=false, solange Raten ohne Zuordnung stehen.
it('does not turn a lone assigned rate into the final invoice while other rates stay unclear', function () {
    $a = auric79uQuote($this, 'AN-A', 100_000, 1900);
    auric79uQuote($this, 'AN-B', 50_000, 700);
    [$first, $second] = auric79uPlan($this, $a, false);
    $first->update(['quote_id' => $a->id]);

    expect($first->fresh()->load('plan')->isFinal())->toBeFalse()
        ->and($second->fresh()->load('plan')->isFinal())->toBeFalse()
        ->and(fn () => app(IssueInvoice::class)($first->fresh()))
        ->toThrow(ValidationException::class, __('payments.unclearSiblingNotIssuable'));

    // Once the unclear sibling is assigned to A, $first is a regular non-final deposit and $second becomes final.
    app(AssignInstallmentQuote::class)($second->fresh(), $a);

    $invoice = app(IssueInvoice::class)($first->fresh());

    expect($invoice->was_final)->toBeFalse()
        ->and($second->fresh()->load('plan')->isFinal())->toBeTrue();
});

it('keeps an issued rate final when unclear rates exist later', function () {
    $a = auric79uQuote($this, 'AN-A', 100_000, 1900);
    [$first] = auric79uPlan($this, $a, true);
    $second = $first->plan->installments()->orderBy('sort_order')->get()->last();
    $first->plan->installments()->whereKey($second->id)->delete();
    $invoice = app(IssueInvoice::class)($first->fresh());
    $first->plan->installments()->create(['amount' => 1, 'sort_order' => 99, 'due_on' => '2026-12-01', 'status' => 'scheduled', 'quote_id' => null]);
    auric79uQuote($this, 'AN-B', 50_000, 700);

    expect($invoice->fresh()->was_final)->toBeTrue()
        ->and($first->fresh()->load('plan')->isFinal())->toBeTrue();
});

// AURIC-541 Bestandsplan (TEST ALT3): kein Raten über Titel/Zeitstempel — blockiert bis explizit zugeordnet.
it('blocks issuing while an invoiced legacy rate has no quote and issues a full final invoice once explicitly assigned', function () {
    $a = auric79uQuote($this, 'AN-A', 100_000, 1900);
    [$deposit, $rest] = auric79uPlan($this, $a, false);

    $depositInvoice = app(IssueInvoice::class)($deposit->fresh());
    expect($depositInvoice->was_final)->toBeFalse()
        ->and($deposit->fresh()->quote_id)->toBeNull();

    auric79uQuote($this, 'AN-B', 50_000, 700);
    $rest->plan->installments()->create(['amount' => 53_500, 'sort_order' => 2, 'due_on' => '2026-10-01', 'status' => 'scheduled', 'quote_id' => null]);

    app(AssignInstallmentQuote::class)($rest->fresh(), $a);

    // Before assigning the already-invoiced legacy deposit, issuing is blocked instead of guessing or skipping deposit.
    expect($rest->fresh()->load('plan')->isFinal())->toBeFalse()
        ->and(fn () => app(IssueInvoice::class)($rest->fresh()))
        ->toThrow(ValidationException::class, __('payments.unclearInvoicedSiblingNotIssuable'));

    // Explicitly assign the legacy deposit to Quote A: every calculation path now uses quote_id = A.
    app(AssignInstallmentQuote::class)($deposit->fresh(), $a);

    expect(QuoteLines::billingSummary($a->fresh())['planInvoiced'])->toBe(35_700)
        ->and($rest->fresh()->load('plan')->isFinal())->toBeTrue();

    $finalInvoice = app(IssueInvoice::class)($rest->fresh())->fresh();
    $merge = app(InvoiceMergeData::class)->forInvoice($finalInvoice)['invoice'];

    expect($finalInvoice->was_final)->toBeTrue()
        ->and($merge['lines'])->toHaveCount(1)
        ->and($merge['lines'][0]['title'])->toBe('Position AN-A')
        ->and($merge['deposits'])->toHaveCount(1)
        ->and($merge['deposits'][0]['number'])->toBe($depositInvoice->number)
        ->and(auric79uFigures($finalInvoice))->toBe([83_300, 70_000, 13_300, 1900]);
});

it('blocks credit notes on unfrozen pre-v0.28.0 unclear deposits and taxes them at the assigned quote rate once assigned', function () {
    $a = auric79uQuote($this, 'AN-7', 100_000, 700);
    $plan = app(CreatePaymentPlan::class)($this->project, 107_000, ['2026-09-01', '2026-10-01']);
    [$deposit, $rest] = $plan->installments()->orderBy('sort_order')->get()->all();
    $deposit->update(['amount' => 32_100, 'quote_id' => null]);
    $rest->update(['amount' => 74_900, 'quote_id' => null]);

    $depositInvoice = app(IssueInvoice::class)($deposit->fresh());
    // Simulate a genuine pre-v0.28.0 invoice without frozen VAT columns.
    DB::table('invoices')->where('id', $depositInvoice->id)->update([
        'vat_mode' => null,
        'vat_rate' => null,
        'tax_lines' => null,
        'was_final' => null,
    ]);
    app(MarkInstallmentPaid::class)($deposit->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-7');

    // Second quote at 19% arrives; studio settings are 19%.
    auric79uQuote($this, 'AN-19', 50_000, 1900);
    app(AssignInstallmentQuote::class)($rest->fresh(), $a);

    // Unfrozen + unclear blocks both credit note and final invoice instead of taxing at 19% StudioSettings.
    expect(fn () => app(IssueCreditNote::class)($depositInvoice->fresh(), 10_700, 'Nachlass'))
        ->toThrow(ValidationException::class, __('payments.unclearQuoteNotIssuable'))
        ->and(fn () => app(IssueInvoice::class)($rest->fresh()))
        ->toThrow(ValidationException::class, __('payments.unclearInvoicedSiblingNotIssuable'));

    // Once explicitly assigned to the 7% quote, credit note and final invoice both use 7% with zero negative 19% lines.
    app(AssignInstallmentQuote::class)($deposit->fresh(), $a);

    $note = app(IssueCreditNote::class)($depositInvoice->fresh(), 10_700, 'Nachlass');
    $noteFigures = InvoiceFigures::forInvoice($depositInvoice->fresh())->share($note->amount);
    expect($noteFigures->rate)->toBe(700)
        ->and($noteFigures->vat)->toBe(700);

    $finalInvoice = app(IssueInvoice::class)($rest->fresh())->fresh();
    $finalFigures = InvoiceFigures::forInvoice($finalInvoice);
    expect($finalInvoice->was_final)->toBeTrue()
        ->and(collect($finalFigures->rates)->pluck('rate')->all())->toBe([700])
        ->and($finalFigures->vat)->toBeGreaterThan(0);
});

it('rejects assigning an invoiced rate to a quote whose VAT contradicts the frozen invoice tax data', function () {
    $a = auric79uQuote($this, 'AN-19', 100_000, 1900);
    [$deposit] = auric79uPlan($this, $a, false);
    app(IssueInvoice::class)($deposit->fresh());

    $b = auric79uQuote($this, 'AN-7', 50_000, 700);

    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_rate', 0, null);
    $small = Quote::factory()->create(['case_id' => $this->project->id, 'status' => QuoteStatus::Draft, 'number' => 'AN-KU']);
    $small->items()->create(['title' => 'Leistung KU', 'quantity' => 1, 'unit_price' => 30_000, 'sort_order' => 0]);
    $small->recalculateTotal();
    $small->refresh()->snapshotVat();
    $small->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    expect(fn () => app(AssignInstallmentQuote::class)($deposit->fresh(), $b))
        ->toThrow(ValidationException::class, __('payments.quoteVatMismatch'))
        ->and(fn () => app(AssignInstallmentQuote::class)($deposit->fresh(), $small))
        ->toThrow(ValidationException::class, __('payments.quoteVatMismatch'));

    app(AssignInstallmentQuote::class)($deposit->fresh(), $a);

    expect($deposit->fresh()->quote_id)->toBe($a->id)
        ->and(fn () => app(AssignInstallmentQuote::class)($deposit->fresh(), $b))
        ->toThrow(ValidationException::class, __('payments.quoteAlreadyAssigned'));
});

it('keeps the remaining rate final after a partial credit note on the deposit even beside an unclear second-quote rate', function () {
    $a = auric79uQuote($this, 'AN-A', 100_000, 1900);
    auric79uQuote($this, 'AN-B', 50_000, 700);
    [$deposit, $rest] = auric79uPlan($this, $a, true);
    $deposit->plan->installments()->create(['amount' => 53_500, 'sort_order' => 2, 'due_on' => '2026-10-01', 'status' => 'scheduled', 'quote_id' => null]);

    $depositInvoice = app(IssueInvoice::class)($deposit->fresh());
    app(MarkInstallmentPaid::class)($deposit->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-1');
    app(IssueCreditNote::class)($depositInvoice->fresh(), 5_000, 'Kulanz');

    expect($rest->fresh()->load('plan')->isFinal())->toBeTrue();

    $final = app(IssueInvoice::class)($rest->fresh())->fresh();
    expect($final->was_final)->toBeTrue();
});

it('preserves the assigned quote when cancelling an invoice for correction', function () {
    $a = auric79uQuote($this, 'AN-A', 100_000, 1900);
    auric79uQuote($this, 'AN-B', 50_000, 700);
    [$deposit] = auric79uPlan($this, $a, true);
    $invoice = app(IssueInvoice::class)($deposit->fresh());

    app(CancelInvoice::class)($invoice->fresh(), CancellationKind::Correction, 'Korrektur');

    $replacement = $deposit->plan->installments()->whereNull('cancelled_at')->where('sort_order', 0)->sole();
    expect($replacement->quote_id)->toBe($a->id);
});

it('keeps a single-rate quote final even when another unclear rate sits in the plan', function () {
    $a = auric79uQuote($this, 'AN-A', 100_000, 1900);
    auric79uQuote($this, 'AN-B', 50_000, 700);

    $plan = app(CreatePaymentPlan::class)($this->project, 172_500, ['2026-09-01', '2026-10-01']);
    [$rateA, $rateUnclear] = $plan->installments()->orderBy('sort_order')->get()->all();
    $rateA->update(['amount' => 119_000, 'quote_id' => $a->id]);
    $rateUnclear->update(['amount' => 53_500, 'quote_id' => null]);

    expect($rateA->fresh()->load('plan')->isFinal())->toBeTrue();

    $invoice = app(IssueInvoice::class)($rateA->fresh())->fresh();

    expect($invoice->was_final)->toBeTrue()
        ->and(auric79uFigures($invoice))->toBe([119_000, 100_000, 19_000, 1900]);
});

// N1 Konstellation 1: Mischrechnung (#480: Alt-Rate 19 % + freie 7-%-Position) bleibt ihrem 19-%-Angebot zuordenbar.
it('allows assigning a legacy rate billed on a mixed invoice with a free position of another VAT rate', function () {
    $a = auric79uQuote($this, 'AN-19', 100_000, 1900);
    [$deposit, $rest] = auric79uPlan($this, $a, false);

    $mixed = app(IssueInvoice::class)->positions(
        $this->project->primaryContact(),
        $this->project,
        [
            ['title' => 'Anzahlung', 'installment' => $deposit->fresh()],
            ['title' => 'Fotobuch', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
        ],
        '2026-12-01',
    );
    expect(collect($mixed->tax_lines)->pluck('rate')->all())->toContain(1900, 700);

    $b = auric79uQuote($this, 'AN-7', 50_000, 700);

    // Must still refuse assigning the 19% rate to the 7% quote, while accepting the 19% quote.
    expect(fn () => app(AssignInstallmentQuote::class)($deposit->fresh(), $b))
        ->toThrow(ValidationException::class, __('payments.quoteVatMismatch'));

    app(AssignInstallmentQuote::class)($deposit->fresh(), $a);
    app(AssignInstallmentQuote::class)($rest->fresh(), $a);

    $final = app(IssueInvoice::class)($rest->fresh())->fresh();
    expect($final->was_final)->toBeTrue();
});

// N1 Konstellation 2: v0.27-Altrechnung mit abweichender StudioSettings-USt sperrt weder Zweitangebot noch nach Vollgutschrift.
it('never blocks an unrelated quote and stops blocking once a mismatched legacy invoice is 100% credited', function () {
    $a = auric79uQuote($this, 'AN-7A', 100_000, 700);
    $plan = app(CreatePaymentPlan::class)($this->project, 160_500, ['2026-09-01', '2026-10-01', '2026-11-01']);
    [$legacy, $restA, $rateB] = $plan->installments()->orderBy('sort_order')->get()->all();
    $legacy->update(['amount' => 32_100, 'quote_id' => null]);
    $restA->update(['amount' => 74_900, 'quote_id' => $a->id]);

    $b = auric79uQuote($this, 'AN-7B', 50_000, 700);
    $rateB->update(['amount' => 53_500, 'quote_id' => $b->id]);

    // Simulate a legacy v0.27 invoice that froze 19% StudioSettings VAT while both accepted quotes are 7%.
    $legacyInvoice = Invoice::create([
        'case_id' => $this->project->id,
        'contact_id' => $this->project->primaryContact()->id,
        'number' => 'RE-V27-19',
        'issued_at' => now(),
        'was_final' => false,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $legacyInvoice->forceFill(['tax_lines' => [['rate' => 1900, 'net' => 26_975, 'vat' => 5_125]]])->save();
    $legacy->update(['invoice_id' => $legacyInvoice->id, 'status' => 'invoiced']);
    app(MarkInstallmentPaid::class)($legacy->fresh(), SettledVia::Transfer, '2026-08-20', 'UEB-27');

    // Quote B's own full rate is NOT blocked by Quote A's unclear legacy invoice.
    $invoiceB = app(IssueInvoice::class)($rateB->fresh())->fresh();
    expect($invoiceB->was_final)->toBeTrue();

    // Under-covered Quote A rest IS blocked until legacy is resolved (and cannot be assigned due to 19% != 7%).
    expect(fn () => app(AssignInstallmentQuote::class)($legacy->fresh(), $a))
        ->toThrow(ValidationException::class, __('payments.quoteVatMismatch'))
        ->and(fn () => app(IssueInvoice::class)($restA->fresh()))
        ->toThrow(ValidationException::class, __('payments.unclearInvoicedSiblingNotIssuable'));

    // Studio escape hatch: 100% credit note neutralises the wrongly taxed legacy invoice and unblocks Quote A.
    app(IssueCreditNote::class)($legacyInvoice->fresh(), 32_100, 'Korrektur Altrechnung');

    $finalA = app(IssueInvoice::class)($restA->fresh())->fresh();
    expect($finalA->was_final)->toBeTrue();
});

// N1 Konstellation 3: vor-was_final-Altrechnung (was_final = null) mit quote->vat_rate (19 %) statt Einzelpositionssatz (7 %).
it('allows assigning a pre-was_final legacy invoice whose backfilled VAT matches quote->vat_rate rather than its sole line rate', function () {
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
    $a = Quote::factory()->create(['case_id' => $this->project->id, 'status' => QuoteStatus::Draft, 'number' => 'AN-PRE']);
    $a->items()->create(['title' => 'Fotobuch 7%', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 700, 'sort_order' => 0]);
    $a->recalculateTotal();
    $a->refresh()->snapshotVat();
    $a->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();
    $this->travel(1)->minutes();

    $plan = app(CreatePaymentPlan::class)($this->project, 107_000, ['2026-09-01', '2026-10-01']);
    [$deposit, $rest] = $plan->installments()->orderBy('sort_order')->get()->all();
    $deposit->update(['amount' => 32_100, 'quote_id' => null]);
    $rest->update(['amount' => 74_900, 'quote_id' => null]);

    // Pre-was_final invoice taxed at quote->vat_rate (1900), later backfilled to vat_rate=1900, tax_lines=[1900].
    $depositInvoice = Invoice::create([
        'case_id' => $this->project->id,
        'contact_id' => $this->project->primaryContact()->id,
        'number' => 'RE-PRE-WF',
        'issued_at' => now(),
        'was_final' => null,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $depositInvoice->forceFill(['tax_lines' => [['rate' => 1900, 'net' => 26_975, 'vat' => 5_125]]])->save();
    $deposit->update(['invoice_id' => $depositInvoice->id, 'status' => 'invoiced']);

    $b = auric79uQuote($this, 'AN-B7', 50_000, 700);

    // Quote B (vat_rate=700) is still rejected, while original Quote A (vat_rate=1900) is accepted.
    expect(fn () => app(AssignInstallmentQuote::class)($deposit->fresh(), $b))
        ->toThrow(ValidationException::class, __('payments.quoteVatMismatch'));

    app(AssignInstallmentQuote::class)($deposit->fresh(), $a);
    app(AssignInstallmentQuote::class)($rest->fresh(), $a);

    $final = app(IssueInvoice::class)($rest->fresh())->fresh();
    expect($final->was_final)->toBeTrue();
});

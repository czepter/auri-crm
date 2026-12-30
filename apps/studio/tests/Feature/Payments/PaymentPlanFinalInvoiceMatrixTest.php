<?php

use App\Documents\Support\DocumentMergeData;
use App\Enums\StaffRole;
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
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMergeData;
use App\Payments\Support\QuoteDeviation;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::ADMIN);
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    Cache::store('redis')->flush();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    $this->project = bookedContactProject();
});

/**
 * @param  list<array{title: string, unit_price: int, vat_rate?: int}>  $items
 */
function matrixAQuote($test, string $number, array $items, int $quoteVatRate = 1900, string $vatMode = 'standard'): Quote
{
    app(UpdateStudioSetting::class)('vat_mode', $vatMode, null);
    app(UpdateStudioSetting::class)('vat_rate', $vatMode === 'small_business' ? 0 : $quoteVatRate, null);

    $quote = Quote::factory()->create([
        'case_id' => $test->project->id,
        'status' => QuoteStatus::Draft,
        'number' => $number,
    ]);

    foreach ($items as $index => $item) {
        $quote->items()->create([
            'title' => $item['title'],
            'quantity' => 1,
            'unit_price' => $item['unit_price'],
            'vat_rate' => $item['vat_rate'] ?? null,
            'sort_order' => $index,
        ]);
    }

    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
    $test->travel(1)->minutes();

    return $quote->fresh();
}

/**
 * @param  list<array{amount: int, quote_id: ?int, due?: string}>  $spec
 * @return array{0: PaymentPlan, 1: list<PaymentInstallment>}
 */
function matrixAPlan($test, array $spec): array
{
    $total = array_sum(array_column($spec, 'amount'));
    $dates = array_map(
        fn (array $row, int $i) => $row['due'] ?? sprintf('2026-09-%02d', $i + 1),
        $spec,
        array_keys($spec),
    );
    $plan = app(CreatePaymentPlan::class)($test->project, $total, $dates);
    $rows = $plan->installments()->orderBy('sort_order')->get()->values();

    foreach ($spec as $index => $row) {
        $rows[$index]->update([
            'amount' => $row['amount'],
            'quote_id' => $row['quote_id'],
        ]);
    }

    return [$plan->fresh(), $rows->map(fn (PaymentInstallment $row) => $row->fresh())->all()];
}

// A1: quote_id gesetzt, 1 Angebot (19 %), Anzahlung gestellt (unbezahlt) -> Restrate wird Schlussrechnung
it('A1: issues final invoice with quote lines, deposit deduction, and exact VAT for single assigned quote', function () {
    $a = matrixAQuote($this, 'AN-A1', [['title' => 'Reportage', 'unit_price' => 100_000]]);
    [, [$r1, $r2]] = matrixAPlan($this, [
        ['amount' => 35_700, 'quote_id' => $a->id],
        ['amount' => 83_300, 'quote_id' => $a->id],
    ]);

    $inv1 = app(IssueInvoice::class)($r1);
    $inv2 = app(IssueInvoice::class)($r2->fresh());

    $fig1 = InvoiceFigures::forInvoice($inv1->fresh());
    $fig2 = InvoiceFigures::forInvoice($inv2->fresh());
    $merge = app(InvoiceMergeData::class)->forInvoice($inv2->fresh())['invoice'];

    expect($inv1->was_final)->toBeFalse()
        ->and($inv2->was_final)->toBeTrue()
        ->and($merge['lines'])->toHaveCount(1)
        ->and($merge['deposits'])->toHaveCount(1)
        ->and($merge['deposits'][0]['number'])->toBe($inv1->number)
        ->and($fig1->net + $fig2->net)->toBe(100_000)
        ->and($fig1->vat + $fig2->vat)->toBe(19_000);
});

// A2: quote_id gesetzt, 1 gemischtes Angebot (19 % + 7 %), Anzahlung bezahlt -> Schlussrechnung gleicht Steuersätze aus
it('A2: reconciles mixed 19% and 7% VAT lines to the cent across deposit and final invoice', function () {
    $a = matrixAQuote($this, 'AN-A2', [
        ['title' => 'Reportage', 'unit_price' => 100_000, 'vat_rate' => 1900],
        ['title' => 'Fotobuch', 'unit_price' => 50_000, 'vat_rate' => 700],
    ]);
    // 119_000 + 53_500 = 172_500 gross
    [, [$r1, $r2]] = matrixAPlan($this, [
        ['amount' => 50_000, 'quote_id' => $a->id],
        ['amount' => 122_500, 'quote_id' => $a->id],
    ]);

    $inv1 = app(IssueInvoice::class)($r1);
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-21', 'UEB-A2');
    $inv2 = app(IssueInvoice::class)($r2->fresh());

    $byRate = [];
    foreach ([InvoiceFigures::forInvoice($inv1->fresh()), InvoiceFigures::forInvoice($inv2->fresh())] as $fig) {
        foreach ($fig->rates as $line) {
            $byRate[$line['rate']]['net'] = ($byRate[$line['rate']]['net'] ?? 0) + $line['net'];
            $byRate[$line['rate']]['vat'] = ($byRate[$line['rate']]['vat'] ?? 0) + $line['vat'];
        }
    }

    expect($inv2->was_final)->toBeTrue()
        ->and($byRate[1900])->toBe(['net' => 100_000, 'vat' => 19_000])
        ->and($byRate[700])->toBe(['net' => 50_000, 'vat' => 3_500]);
});

// A3: quote_id gesetzt, Anzahlung bezahlt & teilgutgeschrieben -> Restrate bleibt Schlussrechnung mit reduziertem Abzug
it('A3: keeps final invoice after partial credit note on deposit and deducts net remaining deposit', function () {
    $a = matrixAQuote($this, 'AN-A3', [['title' => 'Reportage', 'unit_price' => 100_000]]);
    [, [$r1, $r2]] = matrixAPlan($this, [
        ['amount' => 35_700, 'quote_id' => $a->id],
        ['amount' => 83_300, 'quote_id' => $a->id],
    ]);

    $inv1 = app(IssueInvoice::class)($r1);
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-21', 'UEB-A3');
    app(IssueCreditNote::class)($inv1->fresh(), 10_000, 'Teilgutschrift');

    expect($r2->fresh()->isFinal())->toBeTrue();

    $inv2 = app(IssueInvoice::class)($r2->fresh());
    $deposits = InvoiceFigures::deposits($inv2->fresh());

    expect($inv2->was_final)->toBeTrue()
        ->and($deposits)->toHaveCount(1)
        ->and($deposits->first()['figures']->gross)->toBe(25_700)
        ->and(QuoteDeviation::difference($r2->fresh()))->toBe(-10_000);
});

// A4: quote_id gesetzt, Anzahlung bezahlt & 100 % voll gutgeschrieben -> keine 0,00-€-Geisteranzahlung auf Schlussrechnung
it('A4: omits fully credited deposit invoice from final invoice deductions', function () {
    $a = matrixAQuote($this, 'AN-A4', [['title' => 'Reportage', 'unit_price' => 100_000]]);
    [, [$r1, $r2]] = matrixAPlan($this, [
        ['amount' => 35_700, 'quote_id' => $a->id],
        ['amount' => 83_300, 'quote_id' => $a->id],
    ]);

    $inv1 = app(IssueInvoice::class)($r1);
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-21', 'UEB-A4');
    app(IssueCreditNote::class)($inv1->fresh(), 35_700, 'Vollgutschrift');

    $inv2 = app(IssueInvoice::class)($r2->fresh());
    $deposits = InvoiceFigures::deposits($inv2->fresh());
    $merge = app(InvoiceMergeData::class)->forInvoice($inv2->fresh())['invoice'];

    expect($inv2->was_final)->toBeTrue()
        ->and($deposits)->toBeEmpty()
        ->and($merge['deposits'])->toBeEmpty();
});

// A5: quote_id gesetzt, Anzahlung storniert (Korrektur) -> Restrate allein gesperrt, nach Ersatz-Anzahlung Schlussrechnung
it('A5: blocks final rate while correction replacement of cancelled deposit is uninvoiced, then deducts only the replacement', function () {
    $a = matrixAQuote($this, 'AN-A5', [['title' => 'Reportage', 'unit_price' => 100_000]]);
    [$plan, [$r1, $r2]] = matrixAPlan($this, [
        ['amount' => 35_700, 'quote_id' => $a->id],
        ['amount' => 83_300, 'quote_id' => $a->id],
    ]);

    $inv1 = app(IssueInvoice::class)($r1);
    app(CancelInvoice::class)($inv1->fresh(), CancellationKind::Correction, 'Falsche Adresse');

    expect(fn () => app(IssueInvoice::class)($r2->fresh()))
        ->toThrow(ValidationException::class);

    $replacement = $plan->fresh()->installments()
        ->whereNull('cancelled_at')
        ->where('id', '!=', $r2->id)
        ->sole();

    $inv1New = app(IssueInvoice::class)($replacement);
    $inv2 = app(IssueInvoice::class)($r2->fresh());
    $deposits = InvoiceFigures::deposits($inv2->fresh());

    expect($inv2->was_final)->toBeTrue()
        ->and($deposits)->toHaveCount(1)
        ->and($deposits->first()['invoice']->id)->toBe($inv1New->id);
});

// A6: Bestandsdaten quote_id = null, genau 1 angenommenes Angebot -> eindeutige Schlussrechnung ohne Raten
it('A6: issues final invoice cleanly for legacy null-quote rates when only one accepted quote exists', function () {
    matrixAQuote($this, 'AN-A6', [['title' => 'Reportage', 'unit_price' => 100_000]]);
    [, [$r1, $r2]] = matrixAPlan($this, [
        ['amount' => 35_700, 'quote_id' => null],
        ['amount' => 83_300, 'quote_id' => null],
    ]);

    $inv1 = app(IssueInvoice::class)($r1);
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-21', 'UEB-A6');
    $inv2 = app(IssueInvoice::class)($r2->fresh());
    $merge = app(InvoiceMergeData::class)->forInvoice($inv2->fresh())['invoice'];

    expect($inv2->was_final)->toBeTrue()
        ->and($merge['lines'])->toHaveCount(1)
        ->and($merge['deposits'])->toHaveCount(1)
        ->and($merge['deposits'][0]['number'])->toBe($inv1->number);
});

// A7: Bestandsdaten quote_id = null, >=2 Angebote -> direktes Fakturieren geblockt, Studio-Ausweg = Zuordnung
it('A7: blocks issuing an uninvoiced unclear rate when multiple accepted quotes exist and unblocks via explicit assignment', function () {
    $a = matrixAQuote($this, 'AN-A7-A', [['title' => 'Reportage', 'unit_price' => 100_000]]);
    matrixAQuote($this, 'AN-A7-B', [['title' => 'Nachtrag', 'unit_price' => 50_000]]);
    [, [$r1]] = matrixAPlan($this, [
        ['amount' => 119_000, 'quote_id' => null],
    ]);

    expect(fn () => app(IssueInvoice::class)($r1->fresh()))
        ->toThrow(ValidationException::class, __('payments.unclearQuoteNotIssuable'));

    $admin = staffMember(StaffRole::Admin);
    $this->actingAs($admin, 'staff')
        ->patch("/raten/{$r1->public_id}/angebot", ['quote_id' => $a->public_id])
        ->assertRedirect();

    $inv = app(IssueInvoice::class)($r1->fresh());
    expect($inv->was_final)->toBeTrue();
});

// A8a: Bestandsdaten >=2 Angebote, UNGESTELLTE unklare Rate VOR unterdeckter zugeordneter Rate -> blockiert bis Zuordnung
it('A8a: blocks issuing an under-covered assigned rate while an earlier uninvoiced unclear sibling exists, then issues Schlussrechnung after assignment', function () {
    $a = matrixAQuote($this, 'AN-A8-A', [['title' => 'Reportage', 'unit_price' => 100_000]]);
    matrixAQuote($this, 'AN-A8-B', [['title' => 'Nachtrag', 'unit_price' => 50_000]]);
    [, [$r1, $r2]] = matrixAPlan($this, [
        ['amount' => 35_700, 'quote_id' => null],
        ['amount' => 83_300, 'quote_id' => $a->id],
    ]);

    expect(fn () => app(IssueInvoice::class)($r2->fresh()))
        ->toThrow(ValidationException::class, __('payments.unclearSiblingNotIssuable'));

    // Studio escape hatch: assign r1 to A, invoice r1 first, then r2 becomes a real Schlussrechnung.
    app(AssignInstallmentQuote::class)($r1->fresh(), $a);
    app(IssueInvoice::class)($r1->fresh());
    $inv2 = app(IssueInvoice::class)($r2->fresh());

    expect($inv2->was_final)->toBeTrue()
        ->and(InvoiceFigures::deposits($inv2->fresh()))->toHaveCount(1);
});

// A8b: Bestandsdaten >=2 Angebote, UNGESTELLTE unklare Rate HINTER unterdeckter zugeordneter Rate -> blockiert bis Zuordnung; danach Anzahlung (was_final = false) und Restrate (was_final = true)
it('A8b: blocks under-covered assigned deposit while a later uninvoiced unclear sibling exists, then issues deposit and final once assigned', function () {
    $a = matrixAQuote($this, 'AN-A8B-A', [['title' => 'Reportage', 'unit_price' => 100_000]]);
    matrixAQuote($this, 'AN-A8B-B', [['title' => 'Nachtrag', 'unit_price' => 50_000]]);
    [, [$r1, $r2]] = matrixAPlan($this, [
        ['amount' => 35_700, 'quote_id' => $a->id],
        ['amount' => 83_300, 'quote_id' => null],
    ]);

    expect(fn () => app(IssueInvoice::class)($r1->fresh()))
        ->toThrow(ValidationException::class, __('payments.unclearSiblingNotIssuable'));

    app(AssignInstallmentQuote::class)($r2->fresh(), $a);
    $inv1 = app(IssueInvoice::class)($r1->fresh());
    expect($inv1->was_final)->toBeFalse();

    $inv2 = app(IssueInvoice::class)($r2->fresh());

    expect($inv2->was_final)->toBeTrue()
        ->and(InvoiceFigures::deposits($inv2->fresh()))->toHaveCount(1)
        ->and(InvoiceFigures::deposits($inv2->fresh())->first()['invoice']->id)->toBe($inv1->id);
});

// A9: Bestandsdaten >=2 Angebote, GESTELLTE unklare Anzahlung + unterdeckte zugeordnete Restrate -> blockiert bis Zuordnung
it('A9: blocks final rate of an under-covered quote while an unclear invoiced sibling exists, then issues Schlussrechnung after assignment', function () {
    $a = matrixAQuote($this, 'AN-A9-A', [['title' => 'Reportage', 'unit_price' => 100_000]]);
    [, [$r1, $r2]] = matrixAPlan($this, [
        ['amount' => 35_700, 'quote_id' => null],
        ['amount' => 83_300, 'quote_id' => $a->id],
    ]);

    $inv1 = app(IssueInvoice::class)($r1);
    matrixAQuote($this, 'AN-A9-B', [['title' => 'Nachtrag', 'unit_price' => 50_000]]);

    expect(fn () => app(IssueInvoice::class)($r2->fresh()))
        ->toThrow(ValidationException::class, __('payments.unclearInvoicedSiblingNotIssuable'));

    app(AssignInstallmentQuote::class)($r1->fresh(), $a);
    $inv2 = app(IssueInvoice::class)($r2->fresh());

    expect($inv2->was_final)->toBeTrue()
        ->and(InvoiceFigures::deposits($inv2->fresh())->first()['invoice']->id)->toBe($inv1->id);
});

// A10: Unklare gestellte Anzahlung blockiert weder fremde gedeckte Angebote noch Zwischenraten
it('A10: leaves covered second quote and interim rate issuable while an unclear invoiced sibling exists', function () {
    $a = matrixAQuote($this, 'AN-A10-A', [['title' => 'Reportage', 'unit_price' => 100_000]]);
    [$plan, [$rUnclear, $rA1, $rA2]] = matrixAPlan($this, [
        ['amount' => 35_700, 'quote_id' => null],
        ['amount' => 23_800, 'quote_id' => $a->id],
        ['amount' => 59_500, 'quote_id' => $a->id],
    ]);

    app(IssueInvoice::class)($rUnclear);
    $b = matrixAQuote($this, 'AN-A10-B', [['title' => 'Nachtrag', 'unit_price' => 50_000]]);
    $plan->increment('total', 59_500);
    $rB = $plan->installments()->create([
        'amount' => 59_500,
        'due_on' => '2026-09-10',
        'quote_id' => $b->id,
        'sort_order' => 3,
    ]);

    $invB = app(IssueInvoice::class)($rB->fresh());
    $invA1 = app(IssueInvoice::class)($rA1->fresh());

    expect($invB->was_final)->toBeTrue()
        ->and(InvoiceFigures::deposits($invB->fresh()))->toBeEmpty()
        ->and($invA1->was_final)->toBeFalse();
});

// A11: Unbezahlte unklare Altrechnung mit Steuerwiderspruch -> Zuordnung abgewiesen, Storno im Studio löst Blockade
it('A11: rejects mismatched assignment on unpaid unclear invoice and unblocks via CancelInvoice', function () {
    $a = matrixAQuote($this, 'AN-A11-A', [['title' => 'Klein', 'unit_price' => 100_000]], 0, 'small_business');
    [$plan, [$r1, $r2]] = matrixAPlan($this, [
        ['amount' => 30_000, 'quote_id' => null],
        ['amount' => 70_000, 'quote_id' => $a->id],
    ]);

    $inv1 = app(IssueInvoice::class)($r1);
    $inv1->forceFill(['vat_mode' => 'standard', 'vat_rate' => 1900, 'tax_lines' => [['rate' => 1900, 'net' => 25_210, 'vat' => 4_790]]])->save();
    $b = matrixAQuote($this, 'AN-A11-B', [['title' => 'Klein 2', 'unit_price' => 50_000]], 0, 'small_business');

    expect(fn () => app(AssignInstallmentQuote::class)($r1->fresh(), $a))
        ->toThrow(ValidationException::class, __('payments.quoteVatMismatch'))
        ->and(fn () => app(AssignInstallmentQuote::class)($r1->fresh(), $b))
        ->toThrow(ValidationException::class, __('payments.quoteVatMismatch'));

    app(CancelInvoice::class)($inv1->fresh(), CancellationKind::Correction, 'USt-Modus korrigieren');
    $replacement = $plan->fresh()->installments()->whereNull('cancelled_at')->where('id', '!=', $r2->id)->sole();
    app(AssignInstallmentQuote::class)($replacement, $a);
    app(IssueInvoice::class)($replacement->fresh());
    $inv2 = app(IssueInvoice::class)($r2->fresh());

    expect($inv2->was_final)->toBeTrue();
});

// A12: Mischrechnung #480 (Alt-Rate 19 % + freie Position 7 %) -> Zuordnung zu 19-%-Angebot A ok, Schlussrechnung darf NICHT das 7-%-Fotobuch abziehen!
it('A12: assigns #480 mixed invoice to matching quote and deducts only the rate portion (no negative 7% VAT line) on final invoice', function () {
    $a = matrixAQuote($this, 'AN-A12-A', [['title' => 'Reportage', 'unit_price' => 100_000]], 1900);
    [, [$r1, $r2]] = matrixAPlan($this, [
        ['amount' => 35_700, 'quote_id' => null],
        ['amount' => 83_300, 'quote_id' => $a->id],
    ]);

    // Mixed #480 invoice: 357 EUR rate (19%) + 214 EUR free photobook (7%, 200 EUR net + 14 EUR VAT) = 571 EUR
    $inv1 = app(IssueInvoice::class)->positions($this->project->primaryContact(), $this->project, [
        ['installment' => $r1, 'title' => 'Anzahlung'],
        ['title' => 'Fotobuch', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => 700],
    ], '2026-09-01');

    foreach ($inv1->fresh()->installments as $row) {
        app(MarkInstallmentPaid::class)($row, SettledVia::Transfer, '2026-08-21', 'UEB-A12');
    }

    $b = matrixAQuote($this, 'AN-A12-B', [['title' => 'Alben', 'unit_price' => 50_000]], 700);

    expect(fn () => app(AssignInstallmentQuote::class)($r1->fresh(), $b))
        ->toThrow(ValidationException::class, __('payments.quoteVatMismatch'));

    app(AssignInstallmentQuote::class)($r1->fresh(), $a);

    $inv2 = app(IssueInvoice::class)($r2->fresh());
    $deposits = InvoiceFigures::deposits($inv2->fresh());
    $fig2 = InvoiceFigures::forInvoice($inv2->fresh());
    $merge = app(InvoiceMergeData::class)->forInvoice($inv2->fresh())['invoice'];

    expect($inv2->was_final)->toBeTrue()
        ->and($deposits)->toHaveCount(1)
        ->and($deposits->first()['figures']->gross)->toBe(35_700)
        ->and($merge['deposits'][0]['title'])->toBe('Anzahlung')
        ->and($fig2->rates)->toHaveCount(1)
        ->and($fig2->rates[0]['rate'])->toBe(1900)
        ->and($fig2->net)->toBe(70_000)
        ->and($fig2->vat)->toBe(13_300);
});

// A13: v0.27-Altrechnung (bezahlt) mit abweichender StudioSettings-USt -> Vollgutschrift im Studio entblockt
it('A13: rejects mismatched assignment and cancel on paid v0.27 invoice, and unblocks after 100% credit note', function () {
    $a = matrixAQuote($this, 'AN-A13-A', [['title' => 'Klein A', 'unit_price' => 100_000]], 0, 'small_business');
    [, [$r1, $r2]] = matrixAPlan($this, [
        ['amount' => 30_000, 'quote_id' => null],
        ['amount' => 70_000, 'quote_id' => $a->id],
    ]);

    $inv1 = app(IssueInvoice::class)($r1);
    $inv1->forceFill(['vat_mode' => 'standard', 'vat_rate' => 1900, 'tax_lines' => [['rate' => 1900, 'net' => 25_210, 'vat' => 4_790]]])->save();
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-21', 'UEB-A13');

    $b = matrixAQuote($this, 'AN-A13-B', [['title' => 'Klein B', 'unit_price' => 50_000]], 0, 'small_business');

    expect(fn () => app(AssignInstallmentQuote::class)($r1->fresh(), $a))->toThrow(ValidationException::class)
        ->and(fn () => app(AssignInstallmentQuote::class)($r1->fresh(), $b))->toThrow(ValidationException::class)
        ->and(fn () => app(CancelInvoice::class)($inv1->fresh(), CancellationKind::Correction, 'Test'))->toThrow(ValidationException::class)
        ->and(fn () => app(IssueInvoice::class)($r2->fresh()))->toThrow(ValidationException::class);

    app(IssueCreditNote::class)($inv1->fresh(), 30_000, 'Vollgutschrift');

    $inv2 = app(IssueInvoice::class)($r2->fresh());
    expect($inv2->was_final)->toBeTrue()
        ->and(InvoiceFigures::deposits($inv2->fresh()))->toBeEmpty()
        ->and(QuoteDeviation::difference($r2->fresh()))->toBe(-30_000);
});

// A14: Vor-was_final-Bestandsrechnung (was_final = null) mit quote->vat_rate != einzige Positions-USt -> Zuordnung zu A gelingt
it('A14: allows assigning a pre-was_final legacy invoice taxed at quote->vat_rate back to its quote', function () {
    $a = matrixAQuote($this, 'AN-A14-A', [['title' => 'Buch', 'unit_price' => 100_000, 'vat_rate' => 700]], 1900);
    [, [$r1, $r2]] = matrixAPlan($this, [
        ['amount' => 35_700, 'quote_id' => null],
        ['amount' => 71_300, 'quote_id' => $a->id],
    ]);

    $inv1 = app(IssueInvoice::class)($r1);
    $inv1->forceFill([
        'was_final' => null,
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
        'tax_lines' => [['rate' => 1900, 'net' => 30_000, 'vat' => 5_700]],
    ])->save();
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-21', 'UEB-A14');

    matrixAQuote($this, 'AN-A14-B', [['title' => 'Buch 2', 'unit_price' => 50_000, 'vat_rate' => 700]], 700);

    app(AssignInstallmentQuote::class)($r1->fresh(), $a);
    $inv2 = app(IssueInvoice::class)($r2->fresh());
    $fig2 = InvoiceFigures::forInvoice($inv2->fresh());
    $detail = InvoiceDetailData::fromModel($inv2->fresh());
    $merge = app(InvoiceMergeData::class)->forInvoice($inv2->fresh())['invoice'];

    expect($inv2->was_final)->toBeTrue()
        ->and($fig2->net)->toBe(70_000)
        ->and($fig2->vat)->toBe(1_300)
        ->and($fig2->gross)->toBe(71_300)
        ->and($detail->net)->toBe($fig2->net)
        ->and($detail->vat)->toBe($fig2->vat)
        ->and($detail->gross)->toBe($fig2->gross)
        ->and($merge['gross'])->toBe(DocumentMergeData::money(71_300));
});

// A15: 100 % gutgeschriebene unklare Altrechnung -> keine Geisteranzahlung, klare QuoteDeviation
it('A15: treats 100%-credited unclear legacy invoice as non-blocking with zero deposit deduction', function () {
    $a = matrixAQuote($this, 'AN-A15-A', [['title' => 'Reportage', 'unit_price' => 100_000]], 1900);
    [, [$r1, $r2]] = matrixAPlan($this, [
        ['amount' => 35_700, 'quote_id' => null],
        ['amount' => 83_300, 'quote_id' => $a->id],
    ]);

    $inv1 = app(IssueInvoice::class)($r1);
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-21', 'UEB-A15');
    matrixAQuote($this, 'AN-A15-B', [['title' => 'Nachtrag', 'unit_price' => 50_000]], 1900);

    app(IssueCreditNote::class)($inv1->fresh(), 35_700, 'Vollgutschrift');

    expect($r1->fresh()->hasActiveUnclearInvoice())->toBeFalse()
        ->and($r2->fresh()->hasBlockingUnclearInvoicedSiblings())->toBeFalse();

    $inv2 = app(IssueInvoice::class)($r2->fresh());
    expect($inv2->was_final)->toBeTrue()
        ->and(InvoiceFigures::deposits($inv2->fresh()))->toBeEmpty();
});

// A16: Gestellte unklare Altrechnung OHNE eingefrorene USt -> Gutschrift blockiert bis explizite Zuordnung
it('A16: blocks credit note on an unclear legacy invoice without frozen VAT until quote is explicitly assigned', function () {
    $a = matrixAQuote($this, 'AN-A16-A', [['title' => 'Reportage', 'unit_price' => 100_000]], 1900);
    [, [$r1]] = matrixAPlan($this, [
        ['amount' => 119_000, 'quote_id' => null],
    ]);

    $inv1 = app(IssueInvoice::class)($r1);
    $inv1->forceFill(['vat_mode' => null, 'vat_rate' => null, 'tax_lines' => null])->save();
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-21', 'UEB-A16');

    matrixAQuote($this, 'AN-A16-B', [['title' => 'Buch', 'unit_price' => 50_000]], 700);

    expect(fn () => app(IssueCreditNote::class)($inv1->fresh(), 50_000, 'Teilgutschrift'))
        ->toThrow(ValidationException::class, __('payments.unclearQuoteNotIssuable'));

    app(AssignInstallmentQuote::class)($r1->fresh(), $a);
    $note = app(IssueCreditNote::class)($inv1->fresh(), 50_000, 'Teilgutschrift');

    expect($note->amount)->toBe(50_000);
});

// A17 (R1): Wechsel § 19 -> Regelbesteuerung + #480-Mischrechnung (bezahlte §-19-Altrate 0 % + unbezahlte 19-%-Freiposition)
it('A17: allows assigning a #480 mixed invoice with a 0% §19 legacy rate and an unpaid 19% free item after switching to standard VAT', function () {
    $a = matrixAQuote($this, 'AN-A17-A', [['title' => 'Reportage §19', 'unit_price' => 100_000]], 0, 'small_business');
    [, [$r1, $r2]] = matrixAPlan($this, [
        ['amount' => 30_000, 'quote_id' => null],
        ['amount' => 70_000, 'quote_id' => $a->id],
    ]);

    // Studio switched to standard 19% VAT after Quote A was accepted; mixed #480 invoice carries 0% rate + 19% free item.
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    $inv1 = app(IssueInvoice::class)->positions($this->project->primaryContact(), $this->project, [
        ['installment' => $r1, 'title' => 'Anzahlung'],
        ['title' => 'Zusatzleistung', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => 1900],
    ], '2026-09-01');

    // Only the plan rate (300 EUR) is paid; the 238 EUR free position stays unpaid.
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, '2026-08-21', 'UEB-A17');

    $b = matrixAQuote($this, 'AN-A17-B', [['title' => 'Nachtrag 19%', 'unit_price' => 50_000]], 1900, 'standard');

    // Assigning to 19% Quote B must still be refused; assigning to §19 Quote A must succeed.
    expect(fn () => app(AssignInstallmentQuote::class)($r1->fresh(), $b))
        ->toThrow(ValidationException::class, __('payments.quoteVatMismatch'));

    app(AssignInstallmentQuote::class)($r1->fresh(), $a);

    $inv2 = app(IssueInvoice::class)($r2->fresh());
    $fig2 = InvoiceFigures::forInvoice($inv2->fresh());
    $detail = InvoiceDetailData::fromModel($inv2->fresh());
    $merge = app(InvoiceMergeData::class)->forInvoice($inv2->fresh())['invoice'];

    expect($inv2->was_final)->toBeTrue()
        ->and(InvoiceFigures::deposits($inv2->fresh()))->toHaveCount(1)
        ->and(InvoiceFigures::deposits($inv2->fresh())->first()['figures']->gross)->toBe(30_000)
        ->and($fig2->vat)->toBe(0)
        ->and($fig2->gross)->toBe(70_000)
        ->and($detail->vat)->toBe(0)
        ->and($detail->gross)->toBe(70_000)
        ->and($merge['gross'])->toBe(DocumentMergeData::money(70_000))
        ->and($merge['deposits'][0]['gross'])->toBe(DocumentMergeData::money(30_000));
});

// A18: Gegenrichtung Wechsel Regelbesteuerung (19 %) -> § 19: Schlussrechnung bleibt auf 19 % (Studio == PDF)
it('A18: keeps 19% quote VAT on final invoice after switching studio to §19 small business, matching Studio and PDF', function () {
    $a = matrixAQuote($this, 'AN-A18-A', [['title' => 'Reportage 19%', 'unit_price' => 100_000]], 1900, 'standard');
    [, [$r1, $r2]] = matrixAPlan($this, [
        ['amount' => 35_700, 'quote_id' => $a->id],
        ['amount' => 83_300, 'quote_id' => $a->id],
    ]);

    app(IssueInvoice::class)($r1);

    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_rate', 0, null);

    $inv2 = app(IssueInvoice::class)($r2->fresh());
    $fig2 = InvoiceFigures::forInvoice($inv2->fresh());
    $detail = InvoiceDetailData::fromModel($inv2->fresh());
    $merge = app(InvoiceMergeData::class)->forInvoice($inv2->fresh())['invoice'];

    expect($inv2->was_final)->toBeTrue()
        ->and($fig2->smallBusiness)->toBeFalse()
        ->and($fig2->net)->toBe(70_000)
        ->and($fig2->vat)->toBe(13_300)
        ->and($detail->net)->toBe(70_000)
        ->and($detail->vat)->toBe(13_300)
        ->and($merge['net'])->toBe(DocumentMergeData::money(70_000))
        ->and($merge['vat'])->toBe(DocumentMergeData::money(13_300))
        ->and($merge['gross'])->toBe(DocumentMergeData::money(83_300));
});

// A19 (R4): #480-Mischrechnung mit Teilgutschrift -> Abweichung in Studio (QuoteDeviation) und Schlussrechnungs-PDF identisch
it('A19: matches QuoteDeviation in Studio with final invoice PDF deviation after partial credit note on #480 mixed invoice', function () {
    $a = matrixAQuote($this, 'AN-A19-A', [['title' => 'Reportage', 'unit_price' => 100_000]], 1900);
    [, [$r1, $r2]] = matrixAPlan($this, [
        ['amount' => 35_700, 'quote_id' => $a->id],
        ['amount' => 83_300, 'quote_id' => $a->id],
    ]);

    // 357 EUR rate (19%) + 214 EUR free photobook (7%) = 571 EUR
    $inv1 = app(IssueInvoice::class)->positions($this->project->primaryContact(), $this->project, [
        ['installment' => $r1, 'title' => 'Anzahlung'],
        ['title' => 'Fotobuch', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => 700],
    ], '2026-09-01');

    foreach ($inv1->fresh()->installments as $row) {
        app(MarkInstallmentPaid::class)($row, SettledVia::Transfer, '2026-08-21', 'UEB-A19');
    }

    $fotobuch = $inv1->fresh('items')->items->firstWhere('title', 'Fotobuch');
    app(IssueCreditNote::class)($inv1->fresh(), 21_400, 'Fotobuch storniert', itemIds: [$fotobuch->id]);

    $inv2 = app(IssueInvoice::class)($r2->fresh());
    $merge = app(InvoiceMergeData::class)->forInvoice($inv2->fresh())['invoice'];
    $studioDiff = QuoteDeviation::difference($r2->fresh());
    $deposits = InvoiceFigures::deposits($inv2->fresh());

    // Proportional rate credit: round(21_400 * 35_700 / 57_100) = 13_380 -> standing deposit = 22_320, deviation = -13_380
    expect($inv2->was_final)->toBeTrue()
        ->and($deposits)->toHaveCount(1)
        ->and($deposits->first()['figures']->gross)->toBe(22_320)
        ->and($studioDiff)->toBe(-13_380)
        ->and($merge['deviation'])->toBe('−'.DocumentMergeData::money(13_380));
});

// A20 (R5): Unterdeckte rabattierte letzte Rate von Angebot A vor einer späteren ungestellten unklaren Rate -> blockiert statt still was_final = false
it('A20: blocks issuing an under-covered discounted final rate while a later uninvoiced unclear sibling exists, then issues final after assignment', function () {
    $a = matrixAQuote($this, 'AN-A20-A', [['title' => 'Reportage', 'unit_price' => 100_000]], 1900);
    $b = matrixAQuote($this, 'AN-A20-B', [['title' => 'Nachtrag', 'unit_price' => 50_000]], 700);
    [, [$r0, $r1, $r2]] = matrixAPlan($this, [
        ['amount' => 35_700, 'quote_id' => $a->id],
        ['amount' => 70_000, 'quote_id' => $a->id],
        ['amount' => 53_500, 'quote_id' => null],
    ]);

    $inv0 = app(IssueInvoice::class)($r0);
    expect($inv0->was_final)->toBeFalse();

    // Must NOT silently degrade r1 to was_final = false while r2 is still unassigned.
    expect(fn () => app(IssueInvoice::class)($r1->fresh()))
        ->toThrow(ValidationException::class, __('payments.unclearSiblingNotIssuable'));

    // Studio assigns r2 to Quote B -> r1 is now unambiguously Quote A's Schlussrate with -133 EUR deviation.
    app(AssignInstallmentQuote::class)($r2->fresh(), $b);
    $inv1 = app(IssueInvoice::class)($r1->fresh());
    $merge = app(InvoiceMergeData::class)->forInvoice($inv1->fresh())['invoice'];

    expect($inv1->was_final)->toBeTrue()
        ->and(InvoiceFigures::deposits($inv1->fresh()))->toHaveCount(1)
        ->and(InvoiceFigures::deposits($inv1->fresh())->first()['invoice']->id)->toBe($inv0->id)
        ->and(QuoteDeviation::difference($r1->fresh()))->toBe(-13_300)
        ->and($merge['deviation'])->toBe('−'.DocumentMergeData::money(13_300));
});

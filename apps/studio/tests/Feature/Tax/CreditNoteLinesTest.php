<?php

use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\RecordInvoicePayment;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Support\InvoiceFigures;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

function paidMixedInvoice(): Invoice
{
    $project = anotherBookedProject();
    $invoice = app(IssueInvoice::class)->positions($project->primaryContact(), $project, [
        ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000],
        ['title' => 'Buch', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
    ], '2026-09-01');
    app(RecordInvoicePayment::class)($invoice, SettledVia::Transfer, '2026-08-20', 'ref', amount: $invoice->amount());

    return $invoice->fresh(['items', 'installments', 'case']);
}

/** @return array{amount: int, refund: int, vat: int} */
function lineSums(CreditNote $note): array
{
    $lines = $note->lines()->get();

    return [
        'amount' => (int) $lines->sum('amount'),
        'refund' => (int) $lines->sum('refund_amount'),
        'vat' => (int) $lines->flatMap(fn ($line) => $line->tax_lines)->sum('vat'),
    ];
}

it('stores a Gutschrift by position and never redistributes it', function () {
    $invoice = paidMixedInvoice();
    $first = app(IssueCreditNote::class)($invoice, 20_000, 'Kulanz', staffMember());
    $stored = $first->lines()->orderBy('id')->get()->map->only(['invoice_item_id', 'amount', 'refund_amount', 'tax_lines'])->all();

    expect(lineSums($first))->toBe([
        'amount' => 20_000,
        'refund' => 20_000,
        'vat' => (int) collect($first->tax_lines)->sum('vat'),
    ]);

    $book = $invoice->items->firstWhere('title', 'Buch');
    $second = app(IssueCreditNote::class)($invoice->fresh(), null, 'Buch zurück', staffMember(), itemIds: [$book->id]);

    expect($second->lines()->pluck('invoice_item_id')->all())->toBe([$book->id])
        ->and($first->lines()->orderBy('id')->get()->map->only(['invoice_item_id', 'amount', 'refund_amount', 'tax_lines'])->all())->toBe($stored);
});

it('carries exactly the invoiced VAT once everything is credited', function () {
    $invoice = paidMixedInvoice();
    $first = app(IssueCreditNote::class)($invoice, 33_333, 'Kulanz', staffMember());
    $rest = app(IssueCreditNote::class)($invoice->fresh(), $invoice->amount() - 33_333, 'Rest', staffMember());

    expect(lineSums($first)['vat'] + lineSums($rest)['vat'])->toBe(InvoiceFigures::forInvoice($invoice)->vat)
        ->and(lineSums($first)['amount'] + lineSums($rest)['amount'])->toBe($invoice->amount());
});

it('refuses a position line that refunds more than it credits', function () {
    $note = app(IssueCreditNote::class)(paidMixedInvoice(), 20_000, 'Kulanz', staffMember());

    expect(fn () => DB::table('credit_note_items')->where('credit_note_id', $note->id)->update(['refund_amount' => 10_000_000]))
        ->toThrow(QueryException::class);
});

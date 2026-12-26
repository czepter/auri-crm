<?php

use App\Crm\Models\Shoot;
use App\Enums\StaffRole;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Enums\CancellationKind;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\InvoiceMergeData;
use App\Quotes\Enums\QuoteStatus;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// AURIC-79: the position a rate bills names the rate, the quote and the
// Leistung with its date, and no longer the project's name.

beforeEach(function () {
    Bus::fake();
    Storage::fake('documents');
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);

    $this->rate = invoiceablePlan();
    $this->rate->update(['title' => 'Bei der Zusage']);
    $this->project = $this->rate->plan->case;
    $this->project->update(['name' => 'TEST Idazwoelf — Hochzeit', 'type' => 'wedding']);
    DB::table('quotes')->where('case_id', $this->project->id)->update(['number' => 'AN-2026-32']);
    Shoot::factory()->for($this->project, 'case')->primary()->create(['date' => '2027-07-17']);
});

function printedLine(Invoice $invoice): string
{
    return app(InvoiceMergeData::class)->forInvoice($invoice->fresh())['invoice']['description'];
}

function secondRate(PaymentInstallment $rate): PaymentInstallment
{
    return $rate->plan->installments()->orderBy('sort_order')->get()->last();
}

it('names the rate, the quote and the Leistung with its date on the first rate', function () {
    $invoice = app(IssueInvoice::class)($this->rate);

    expect($invoice->items()->sole()->title)->toBe('Bei der Zusage, zu Angebot AN-2026-32, Hochzeit am 17.07.2027')
        ->and(printedLine($invoice))->toBe('Bei der Zusage, zu Angebot AN-2026-32, Hochzeit am 17.07.2027');
});

it('names every later rate the same way', function () {
    app(IssueInvoice::class)($this->rate);
    $invoice = app(IssueInvoice::class)(secondRate($this->rate));

    expect(printedLine($invoice))->toBe('Restbetrag, zu Angebot AN-2026-32, Hochzeit am 17.07.2027');
});

it('leaves out only the date when the project has no primary shoot date', function () {
    $this->project->primaryShoot->update(['date' => null]);

    expect(printedLine(app(IssueInvoice::class)($this->rate)))->toBe('Bei der Zusage, zu Angebot AN-2026-32, Hochzeit');
});

it('leaves out only the quote when the plan has no accepted quote', function () {
    DB::table('quotes')->where('case_id', $this->project->id)->update(['status' => QuoteStatus::Sent->value]);

    expect(printedLine(app(IssueInvoice::class)($this->rate)))->toBe('Bei der Zusage, Hochzeit am 17.07.2027');
});

it('leaves out the Leistung without a stray comma when the project type is gone', function () {
    DB::table('cases')->where('id', $this->project->id)->update(['type' => 'deleted-type']);

    expect(printedLine(app(IssueInvoice::class)($this->rate->fresh())))->toBe('Bei der Zusage, zu Angebot AN-2026-32');
});

it('writes each rate its own line when several rates share one invoice', function () {
    $invoice = app(IssueInvoice::class)($this->rate->plan->installments()->orderBy('sort_order')->get());

    expect($invoice->items()->orderBy('sort_order')->pluck('title')->all())->toBe([
        'Bei der Zusage, zu Angebot AN-2026-32, Hochzeit am 17.07.2027',
        'Restbetrag, zu Angebot AN-2026-32, Hochzeit am 17.07.2027',
    ])->and(printedLine($invoice))->toBe('Bei der Zusage, zu Angebot AN-2026-32, Hochzeit am 17.07.2027; Restbetrag, zu Angebot AN-2026-32, Hochzeit am 17.07.2027');
});

it('writes the replacement rate after a Korrektur the same way', function () {
    app(CancelInvoice::class)(app(IssueInvoice::class)($this->rate), CancellationKind::Correction, 'Falscher Empfänger');
    $replacement = $this->rate->plan->installments()->whereNull('cancelled_at')->whereNull('invoice_id')->where('title', 'Bei der Zusage')->sole();
    app(IssueInvoice::class)($this->rate->plan->installments()->whereNull('invoice_id')->whereNull('cancelled_at')->whereKeyNot($replacement->id)->sole());

    expect(printedLine(app(IssueInvoice::class)($replacement)))->toBe('Bei der Zusage, zu Angebot AN-2026-32, Hochzeit am 17.07.2027');
});

it('writes the same line when the rate is picked in the invoice form, whatever title the form sent', function () {
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');

    $this->post('/rechnungen', [
        'case_id' => $this->project->public_id,
        'items' => [['title' => 'Bei der Zusage', 'installment_id' => $this->rate->public_id]],
    ])->assertSessionHasNoErrors();

    expect(printedLine($this->rate->fresh()->invoice))->toBe('Bei der Zusage, zu Angebot AN-2026-32, Hochzeit am 17.07.2027');
});

it('keeps the line of an issued invoice when the project changes afterwards', function () {
    $invoice = app(IssueInvoice::class)($this->rate);

    $this->project->primaryShoot->update(['date' => '2027-08-01']);
    DB::table('quotes')->where('case_id', $this->project->id)->update(['number' => 'AN-2026-99']);
    DB::table('payment_installments')->where('id', $this->rate->id)->update(['title' => 'Anzahlung']);

    expect(printedLine($invoice))->toBe('Bei der Zusage, zu Angebot AN-2026-32, Hochzeit am 17.07.2027');
});

it('prints an invoice issued before AURIC-79 as it always did', function () {
    $invoice = app(IssueInvoice::class)($this->rate);
    $invoice->items()->update(['title' => 'Bei der Zusage']);

    expect(printedLine($invoice))->toBe('TEST Idazwoelf — Hochzeit — Bei der Zusage');
});

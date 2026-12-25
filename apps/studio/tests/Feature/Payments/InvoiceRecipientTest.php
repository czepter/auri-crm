<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\Contact;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Notifications\Support\NotificationPreferences;
use App\Numbering\Enums\DocumentType;
use App\Numbering\Models\NumberCounter;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Enums\CancellationKind;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

// AURIC-357: an invoice for a project goes to its primary contact; without a
// usable one no number may be drawn.

beforeEach(function () {
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

function recipientTool(string $name): ApiTool
{
    return new ApiTool(collect(CrmServer::definitions())->firstWhere('name', $name));
}

function invoiceCounter(): int
{
    return (int) NumberCounter::query()->where('document_type', DocumentType::Invoice->value)->max('counter');
}

function recipientPrimary(PaymentInstallment $installment): Contact
{
    return $installment->plan->case->primaryContact();
}

$withoutPrimary = fn (PaymentInstallment $installment) => $installment->plan->case->contacts()->detach();
$erasedPrimary = fn (PaymentInstallment $installment) => recipientPrimary($installment)->forceFill(['dsgvo_erased_at' => now(), 'email' => null])->save();

dataset('unusable primary', [
    'no primary contact' => [$withoutPrimary, 'Kein Hauptkontakt im Projekt'],
    'erased primary contact' => [$erasedPrimary, 'Hauptkontakt gelöscht (DSGVO)'],
]);

it('refuses the rate in the studio, draws no number, and the next number follows on', function (Closure $break, string $message) {
    $before = app(IssueInvoice::class)->positions(Contact::factory()->create(), null, [['title' => 'Abzüge', 'unit_price' => 2_000]], now()->addMonth()->toDateString());
    $installment = invoiceablePlan();
    $break($installment);
    $counter = invoiceCounter();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post("/raten/{$installment->public_id}/rechnung")
        ->assertSessionHasErrors(['invoice' => $message]);

    expect(Invoice::count())->toBe(1)
        ->and($installment->fresh()->invoice_id)->toBeNull()
        ->and(invoiceCounter())->toBe($counter);

    $installment->plan->case->contacts()->detach();
    $installment->plan->case->attachContact(Contact::factory()->create(), CaseContactRole::Primary);

    $after = app(IssueInvoice::class)($installment->fresh());

    expect(invoiceCounter())->toBe($counter + 1)
        ->and((int) Str::afterLast($after->number, '-'))->toBe((int) Str::afterLast($before->number, '-') + 1);
})->with('unusable primary');

it('refuses a project without a usable primary on the invoice page', function (Closure $break, string $message) {
    $installment = invoiceablePlan();
    $break($installment);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post('/rechnungen', [
            'case_id' => $installment->plan->case->public_id,
            'items' => [['title' => 'Anzahlung', 'installment_id' => $installment->public_id]],
        ])
        ->assertSessionHasErrors(['invoice' => $message]);

    expect(Invoice::count())->toBe(0)->and(invoiceCounter())->toBe(0);
})->with('unusable primary');

it('answers the API with the reason and draws no number', function (Closure $break, string $message) {
    useSurface(Surface::API);
    $installment = invoiceablePlan();
    $break($installment);
    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()));

    $this->withHeader('Idempotency-Key', 'r-1')->postJson("/api/payment-installments/{$installment->public_id}/invoice")
        ->assertUnprocessable()
        ->assertJsonPath('errors.invoice.0', $message);

    // A recipient named beside the project does not stand in for its primary.
    $this->withHeader('Idempotency-Key', 'r-2')->postJson('/api/invoices', [
        'case_id' => $installment->plan->case->public_id,
        'contact_id' => Contact::factory()->create()->public_id,
        'items' => [['title' => 'Anzahlung', 'installment_id' => $installment->public_id]],
    ])->assertUnprocessable()->assertJsonPath('errors.invoice.0', $message);

    expect(Invoice::count())->toBe(0)->and(invoiceCounter())->toBe(0);
})->with('unusable primary');

it('answers the MCP tools with the reason', function (Closure $break, string $message) {
    useSurface(Surface::API);
    $installment = invoiceablePlan();
    $break($installment);
    request()->headers->set('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()));

    CrmServer::tool(recipientTool('issue_invoice'), ['installment' => $installment->public_id])->assertSee($message);
    CrmServer::tool(recipientTool('issue_invoice_from_items'), [
        'case_id' => $installment->plan->case->public_id,
        'items' => [['title' => 'Anzahlung', 'installment_id' => $installment->public_id]],
    ])->assertSee($message);

    expect(Invoice::count())->toBe(0)->and(invoiceCounter())->toBe(0);
})->with('unusable primary');

it('refuses an invoice without a project to an erased contact', function () {
    $contact = Contact::factory()->create(['dsgvo_erased_at' => now()]);

    expect(fn () => app(IssueInvoice::class)->positions($contact, null, [['title' => 'Abzüge', 'unit_price' => 2_000]], '2026-12-01'))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toBe(['invoice' => ['Empfänger gelöscht (DSGVO)']]));

    expect(invoiceCounter())->toBe(0);
});

it('issues to a primary without an e-mail address or who unsubscribed', function () {
    $installment = invoiceablePlan();
    $primary = recipientPrimary($installment);
    $primary->forceFill(['email' => null])->save();
    app(NotificationPreferences::class)->set($primary, '*', 'mail', false);

    expect(app(IssueInvoice::class)($installment)->contact_id)->toBe($primary->id);
});

it('still returns a rate already on an invoice', function (Closure $break) {
    $installment = invoiceablePlan();
    $invoice = app(IssueInvoice::class)($installment);
    $break($installment);

    expect(app(IssueInvoice::class)($installment->fresh())->is($invoice))->toBeTrue();
})->with([[$withoutPrimary], [$erasedPrimary]]);

it('voids an existing invoice whose primary is gone', function (Closure $break) {
    $installment = invoiceablePlan();
    $invoice = app(IssueInvoice::class)($installment);
    $break($installment);

    expect(app(CancelInvoice::class)($invoice, CancellationKind::Void, 'Falscher Empfänger')->isCancelled())->toBeTrue();
})->with([[$withoutPrimary], [$erasedPrimary]]);

it('credits an existing invoice whose primary is gone', function (Closure $break) {
    $paid = creditableInstallment();
    $break($paid);

    expect(app(IssueCreditNote::class)($paid->invoice, $paid->amount, 'Auftrag entfallen')->amount)->toBe($paid->amount);
})->with([[$withoutPrimary], [$erasedPrimary]]);

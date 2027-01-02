<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Numbering\Enums\DocumentType;
use App\Numbering\Models\NumberCounter;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Data\CreditNoteRowData;
use App\Payments\Data\InvoiceRowData;
use App\Payments\Enums\SettledVia;
use App\Payments\Jobs\RenderCreditNoteJob;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Payments\Models\CreditNote;
use App\Payments\Models\CreditNoteDraft;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Notifications\CreditNoteSent;
use App\Payments\Support\MergeDataSnapshot;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Quotes\Enums\DiscountType;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\GotenbergClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Stripe\ApiRequestor;
use Stripe\Exception\CardException;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-10-15 12:00:00');
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

it('allocates the number from the credit-note range, not the invoice one', function () {
    $installment = creditableInstallment();

    $note = app(IssueCreditNote::class)($installment->invoice, $installment->amount, 'Zweite Kamera nicht erbracht');

    expect($note->number)->toStartWith('GS-')
        ->and(NumberCounter::where('document_type', DocumentType::CreditNote->value)->count())->toBe(1)
        ->and(NumberCounter::where('document_type', DocumentType::Invoice->value)->count())->toBe(1);
});

it('credits the whole amount', function () {
    $installment = creditableInstallment();

    $note = app(IssueCreditNote::class)($installment->invoice, $installment->amount, 'Auftrag entfallen');

    expect($note->amount)->toBe($installment->amount)
        ->and($note->reason)->toBe('Auftrag entfallen')
        ->and($note->stripe_refund_id)->toBeNull();
});

it('credits a part, and caps the next one at what is left', function () {
    $installment = creditableInstallment();
    $issue = app(IssueCreditNote::class);

    $issue($installment->invoice, 20_000, 'Teilleistung entfallen');
    $issue($installment->fresh()->invoice, 10_000, 'Nachlass');

    expect($installment->fresh()->invoice->creditNotes)->toHaveCount(2);

    $remaining = $installment->amount - 30_000;

    expect(fn () => $issue($installment->fresh()->invoice, $remaining + 1, 'Zu viel'))
        ->toThrow(ValidationException::class);
});

it('refuses a credit that a parallel request used up after the first cap check', function () {
    $installment = creditableInstallment();
    $invoice = $installment->invoice;
    $raced = false;

    DB::listen(function ($query) use ($invoice, &$raced) {
        if ($raced || ! str_contains($query->sql, 'document_templates')) {
            return;
        }

        $raced = true;
        $invoice->creditNotes()->create([
            'number' => 'GS-RACE',
            'issued_at' => now(),
            'amount' => $invoice->paidAmount(),
            'reason' => 'Parallel',
        ]);
    });

    expect(fn () => app(IssueCreditNote::class)($invoice, $invoice->paidAmount(), 'Doppelt'))
        ->toThrow(ValidationException::class);

    expect(CreditNote::count())->toBe(1);
});

it('refuses more than was paid', function () {
    $installment = creditableInstallment();

    expect(fn () => app(IssueCreditNote::class)($installment->invoice, $installment->amount + 1, 'Zu viel'))
        ->toThrow(ValidationException::class);

    expect(CreditNote::count())->toBe(0)
        ->and(NumberCounter::where('document_type', DocumentType::CreditNote->value)->count())->toBe(0);
});

it('refuses an invoice that was never paid', function () {
    Storage::fake('documents');

    $installment = invoiceablePlan();
    app(IssueInvoice::class)($installment);

    expect(fn () => app(IssueCreditNote::class)($installment->fresh()->invoice, 10_000, 'Zu früh'))
        ->toThrow(ValidationException::class);
});

it('refunds through Stripe and stores the refund id', function () {
    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
    ]);

    $installment = creditableInstallment(SettledVia::Stripe, 'pi_test_456', 'cs_test_456');

    $fake = new FakeStripeHttpClient([[
        'status' => 200,
        'body' => ['id' => 're_test_789', 'object' => 'refund', 'amount' => 50_000, 'status' => 'succeeded'],
    ]]);
    ApiRequestor::setHttpClient($fake);

    $note = app(IssueCreditNote::class)($installment->invoice, 50_000, 'Teilleistung entfallen');

    $refundKey = $fake->requests[0]['params']['metadata']['auri_refund_key'] ?? null;

    expect($note->fresh()->stripe_refund_id)->toBe('re_test_789')
        ->and($fake->requests)->toHaveCount(1)
        ->and($refundKey)->toBeString()->not->toBeEmpty()
        ->and($fake->requests[0]['params'])->toBe([
            'payment_intent' => 'pi_test_456',
            'amount' => 50_000,
            'metadata' => ['auri_refund_key' => $refundKey],
        ])
        ->and($fake->requests[0]['headers'])->toContain('Idempotency-Key: '.$refundKey);
});

it('writes no credit note when the Stripe refund fails', function () {
    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
    ]);

    $installment = creditableInstallment(SettledVia::Stripe, 'pi_test_456', 'cs_test_456_fail');

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([[
        'status' => 402,
        'body' => ['error' => ['type' => 'card_error', 'message' => 'Charge has already been refunded.']],
    ]]));

    expect(fn () => app(IssueCreditNote::class)($installment->invoice, 50_000, 'Teilleistung entfallen'))
        ->toThrow(CardException::class);

    expect(CreditNote::count())->toBe(0)
        ->and(NumberCounter::where('document_type', DocumentType::CreditNote->value)->count())->toBe(0);
});

it('takes a Gutschrift date no earlier than the latest Gutschrift and not in the future', function () {
    $this->mock(GotenbergClient::class)->shouldReceive('htmlToPdf')->andReturn('%PDF-1.4 fake');

    $this->travelTo('2026-11-10 09:00:00');
    $paid = creditableInstallment();
    $admin = $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $url = "/rechnungen/{$paid->invoice->public_id}/gutschrift";
    $body = fn (string $issuedOn) => ['amount' => 5_000, 'reason' => 'Nachlass', 'issued_on' => $issuedOn];

    $admin->post($url, $body('2026-11-10'))->assertRedirect();

    $this->travelTo('2026-11-16 12:00:00');
    $admin->post($url, $body('2026-11-09'))->assertSessionHasErrors('issued_on');
    $admin->post($url, $body('2026-11-17'))->assertSessionHasErrors('issued_on');
    expect(CreditNote::count())->toBe(1);

    $admin->post($url, $body('2026-11-12'))->assertSessionHasNoErrors();

    expect(CreditNote::orderByDesc('id')->first()->issued_at->format('Y-m-d H:i'))->toBe('2026-11-12 12:00');
});

it('takes no Gutschrift date before its invoice', function () {
    $this->mock(GotenbergClient::class)->shouldReceive('htmlToPdf')->andReturn('%PDF-1.4 fake');

    $this->travelTo('2026-11-10 09:00:00');
    $paid = creditableInstallment();
    $paid->invoice->update(['issued_at' => '2026-11-10 09:00:00']);
    $url = "/rechnungen/{$paid->invoice->public_id}/gutschrift";
    $admin = $this->actingAs(staffMember(StaffRole::Admin), 'staff');

    $admin->post($url, ['amount' => 5_000, 'reason' => 'Nachlass', 'issued_on' => '2026-11-09'])->assertSessionHasErrors('issued_on');
    $admin->post($url, ['amount' => 5_000, 'reason' => 'Nachlass', 'issued_on' => '2026-11-10'])->assertSessionHasNoErrors();
});

it('T-F3: renders credit note PDF even without a CreditNote template, attaches it to CreditNoteSent, and exposes download links in Admin and Portal', function () {
    Storage::fake('documents');
    Notification::fake();
    $this->mock(GotenbergClient::class)->shouldReceive('htmlToPdf')->andReturn('%PDF-1.4 credit-note-bytes');

    $paid = creditableInstallment();
    $invoice = $paid->invoice;
    $contact = $invoice->contact;
    $admin = staffMember(StaffRole::Admin);

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/gutschrift", [
            'amount' => 10_000,
            'reason' => 'Nachlass ohne Vorlage',
            'send' => true,
        ])
        ->assertRedirect();

    $note = CreditNote::query()->where('invoice_id', $invoice->id)->sole();
    expect($note->pdf_path)->not->toBeNull()
        ->and(Storage::disk('documents')->exists($note->pdf_path))->toBeTrue();

    Notification::assertSentTo($contact, CreditNoteSent::class, function (CreditNoteSent $mail) use ($contact) {
        $rendered = $mail->toMail($contact);

        return count($rendered->rawAttachments) === 1
            && $rendered->rawAttachments[0]['data'] === '%PDF-1.4 credit-note-bytes';
    });

    $row = InvoiceRowData::fromModel($invoice->fresh(['installments', 'creditNotes', 'contact', 'case', 'views']));
    expect($row->creditNotes[0]['hasDocument'])->toBeTrue();

    $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}/gutschrift/{$note->public_id}")
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
});

it('T-F4: redirects to the invoice detail page after issuing a full credit note instead of returning 404 on /gutschrift/neu', function () {
    Storage::fake('documents');
    $this->mock(GotenbergClient::class)->shouldReceive('htmlToPdf')->andReturn('%PDF-1.4 full-credit');

    $paid = creditableInstallment();
    $invoice = $paid->invoice;
    $admin = staffMember(StaffRole::Admin);

    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->post("/rechnungen/{$invoice->public_id}/gutschrift", [
            'amount' => 50_000,
            'reason' => 'Vollgutschrift',
        ])
        ->assertRedirect("/rechnungen/{$invoice->public_id}");

    $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}")
        ->assertOk();
});

it('T-F5: computes discounted position grosses summing exactly to invoice gross and exposes stripeRefundable on mixed payments', function () {
    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'Rabatt Kunde', 'email' => 'rabatt@example.test']);

    $invoice = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900],
            ['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000, 'vat_rate' => 1900],
        ],
        dueOn: '2026-12-31',
        attributes: [
            'discount_type' => DiscountType::Percentage->value,
            'discount_value' => 1000,
        ],
        dispatchRender: false,
    )->fresh(['installments', 'items']);

    // Net 150.000 - 10% = 135.000; + 19% VAT = 160.650 ct (not 178.500 ct).
    expect($invoice->amount())->toBe(160_650);

    $installment = $invoice->installments()->sole();
    app(MarkInstallmentPaid::class)($installment, SettledVia::Transfer, '2026-12-20', null);
    StripeCheckoutSettlement::query()->forceCreate([
        'payment_installment_id' => $installment->id,
        'session_id' => 'cs_live_mixed_tf5',
        'payment_intent_id' => 'pi_live_mixed_tf5',
        'amount' => 40_000,
        'refunded_amount' => 0,
        'applied' => true,
    ]);

    $props = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];

    $itemGrosses = array_column($props['invoice']['items'], 'gross');
    expect(array_sum($itemGrosses))->toBe(160_650)
        ->and($itemGrosses)->toBe([107_100, 53_550])
        ->and($props['creditable'])->toBe(160_650)
        ->and($props['stripeRefundable'])->toBe(40_000);
});

it('T-F10: preserves the original invoice snapshot recipient on new credit notes after DSGVO erasure without rewriting to a new primary contact', function () {
    Storage::fake('documents');
    $this->mock(GotenbergClient::class)->shouldReceive('htmlToPdf')->andReturn('%PDF-1.4 doc-bytes');

    $admin = staffMember(StaffRole::Admin);
    $installment = creditableInstallment();
    $invoice = $installment->invoice->fresh(['contact', 'case']);
    $original = $invoice->contact;
    $original->forceFill([
        'name' => 'Max Original',
        'street' => 'Alte Straße 1',
        'postcode' => '10115',
        'city' => 'Berlin',
    ])->save();

    RenderInvoiceJob::dispatchSync($invoice->fresh());
    $invoice->refresh();
    expect(MergeDataSnapshot::stored($invoice->pdf_path)['contact']['name'] ?? null)->toBe('Max Original');

    // DSGVO-erase original contact, detach erased pivot, and attach a new primary contact to the project.
    app(EraseContactDsgvo::class)($original->fresh(), $admin);
    $invoice->case->contacts()->detach($original->id);
    $newPrimary = Contact::factory()->create(['name' => 'Elena Neu', 'email' => 'elena@example.test']);
    $invoice->case->attachContact($newPrimary, CaseContactRole::Primary);

    // 1. UI form, preview, and newly issued credit note all preserve Max Original (never Elena Neu, never [gelöscht]).
    $formProps = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}/gutschrift/neu")
        ->assertOk()
        ->viewData('page')['props'];
    expect($formProps['invoice']['recipient'])->toBe('Max Original');

    $previewHtml = $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/gutschrift/vorschau", [
            'amount' => 10_000,
            'reason' => 'Kulanz',
            'format' => 'pdf',
        ])
        ->assertOk()
        ->getContent();
    expect($previewHtml)->toContain('Max Original')
        ->and($previewHtml)->toContain('Alte Straße 1')
        ->and($previewHtml)->not->toContain('Elena Neu')
        ->and($previewHtml)->not->toContain('[gelöscht]');

    $note = app(IssueCreditNote::class)($invoice->fresh(), 10_000, 'Kulanz', $admin);
    RenderCreditNoteJob::dispatchSync($note->fresh());
    $note->refresh();
    $noteSnapshot = MergeDataSnapshot::stored($note->pdf_path);
    expect($noteSnapshot['contact']['name'] ?? null)->toBe('Max Original')
        ->and($noteSnapshot['contact']['street'] ?? null)->toBe('Alte Straße 1');

    // 2. Where NO recipient is stored anywhere (invoice without snapshot and erased contact), credit note uses [gelöscht] and never rewrites to Elena Neu.
    $noSnapshotInstallment = creditableInstallment();
    $noSnapInvoice = $noSnapshotInstallment->invoice->fresh(['contact', 'case']);
    $erasedNoSnap = $noSnapInvoice->contact;
    app(EraseContactDsgvo::class)($erasedNoSnap->fresh(), $admin);
    $noSnapInvoice->case->contacts()->detach($erasedNoSnap->id);
    $replacement = Contact::factory()->create(['name' => 'Zweiter Kontakt', 'email' => 'zweiter@example.test']);
    $noSnapInvoice->case->attachContact($replacement, CaseContactRole::Primary);
    $noSnapInvoice->forceFill(['contact_id' => null, 'pdf_path' => null])->save();

    $noSnapNote = app(IssueCreditNote::class)($noSnapInvoice->fresh(), 5_000, 'Ohne Snapshot', $admin);
    $noSnapHtml = app(RenderInvoicePdf::class)->forCreditNote($noSnapNote->fresh(['invoice.case', 'invoice.contact']));
    expect($noSnapHtml)->toContain('[gelöscht]')
        ->and($noSnapHtml)->not->toContain('Zweiter Kontakt');
});

it('L-01: computes creditNoteDrafts amount on /rechnungen using discounted position grosses and single-item rule', function () {
    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create(['name' => 'Entwurf Kunde', 'email' => 'entwurf@example.test']);

    $invoice = app(IssueInvoice::class)->positions(
        contact: $contact,
        project: null,
        positions: [
            ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900],
            ['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000, 'vat_rate' => 1900],
        ],
        dueOn: '2026-12-31',
        attributes: [
            'discount_type' => DiscountType::Percentage->value,
            'discount_value' => 1000,
        ],
        dispatchRender: false,
    )->fresh(['installments', 'items']);

    app(MarkInstallmentPaid::class)($invoice->installments()->sole(), SettledVia::Transfer, '2026-12-20', null);

    CreditNoteDraft::create([
        'invoice_id' => $invoice->id,
        'created_by' => $admin->id,
        'payload' => ['taken' => [false, true], 'reason' => 'Album'],
    ]);

    // Single-position invoice with stale taken: [false] must still report full position gross.
    $single = creditableInstallment()->invoice->fresh(['installments', 'items']);
    CreditNoteDraft::create([
        'invoice_id' => $single->id,
        'created_by' => $admin->id,
        'payload' => ['taken' => [false], 'reason' => 'Stale'],
    ]);

    $props = $this->actingAs($admin, 'staff')
        ->get('/rechnungen')
        ->assertOk()
        ->viewData('page')['props'];

    $drafts = collect($props['creditNoteDrafts'])->keyBy('invoiceId');
    expect($drafts[$invoice->public_id]['amount'])->toBe(53_550)
        ->and($drafts[$single->public_id]['amount'])->toBe($single->amount());
});

it('L-03: exposes the frozen original invoice recipient in CreditNoteRowData after DSGVO erasure', function () {
    Storage::fake('documents');
    $this->mock(GotenbergClient::class)->shouldReceive('htmlToPdf')->andReturn('%PDF-1.4 cn-row');

    $admin = staffMember(StaffRole::Admin);
    $installment = creditableInstallment();
    $invoice = $installment->invoice->fresh(['contact', 'case']);
    $original = $invoice->contact;
    $original->forceFill(['name' => 'Max API Original'])->save();

    RenderInvoiceJob::dispatchSync($invoice->fresh());
    $invoice->refresh();

    app(EraseContactDsgvo::class)($original->fresh(), $admin);
    $note = app(IssueCreditNote::class)($invoice->fresh(), 5_000, 'Nachlass', $admin);

    $row = CreditNoteRowData::fromModel($note->fresh(['invoice.case', 'invoice.contact', 'stripeRefundSkippedBy']));
    expect($row->contact)->toBe('Max API Original');
});

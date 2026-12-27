<?php

use App\Automation\Actions\DraftPaymentReminders;
use App\Automation\Models\AutomationRun;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Gallery\Support\GalleryDownloadGate;
use App\Models\AuditLog;
use App\Numbering\Actions\AllocateDocumentNumber;
use App\Numbering\Enums\DocumentType;
use App\Numbering\Models\NumberCounter;
use App\Payments\Actions\DeleteImportedInvoice;
use App\Payments\Actions\DetectOverdueInstallments;
use App\Payments\Actions\ImportInvoice;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\UpdateImportedInvoice;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Events\InstallmentOverdue;
use App\Payments\Events\InstallmentPaid;
use App\Payments\Http\Controllers\InvoiceController;
use App\Payments\Models\Invoice;
use App\Payments\Support\ImportNumberTaken;
use App\Payments\Support\InvoiceFigures;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function bareInvoice(array $attributes = []): Invoice
{
    return Invoice::forceCreate([
        'number' => '2019-0114',
        'issued_at' => '2019-06-21 12:00:00+00',
        'imported_at' => now(),
        'tax_lines' => [['rate' => 1900, 'net' => 100, 'vat' => 19]],
        ...$attributes,
    ]);
}

it('lets an own and an imported invoice share a number, but not two of a kind', function () {
    bareInvoice(['imported_at' => null, 'tax_lines' => null]);
    bareInvoice();

    expect(Invoice::count())->toBe(2)
        ->and(Invoice::own()->count())->toBe(1)
        ->and(Invoice::imported()->sole()->isImported())->toBeTrue();

    expect(fn () => DB::transaction(fn () => bareInvoice()))->toThrow(UniqueConstraintViolationException::class);
    expect(fn () => DB::transaction(fn () => bareInvoice(['imported_at' => null, 'tax_lines' => null])))->toThrow(UniqueConstraintViolationException::class);
});

it('refuses an import without frozen tax lines and the same file twice', function () {
    expect(fn () => DB::transaction(fn () => bareInvoice(['tax_lines' => null])))->toThrow(QueryException::class);

    bareInvoice(['file_sha256' => str_repeat('a', 64)]);

    expect(fn () => DB::transaction(fn () => bareInvoice(['number' => 'B', 'file_sha256' => str_repeat('a', 64)])))->toThrow(UniqueConstraintViolationException::class);
});

/** @param  array<string, mixed>  $override */
function importData(array $override = []): array
{
    return ['number' => '2019-0114', 'issued_on' => '2019-06-21', 'total' => 119_000, 'vat_rate' => 1900, ...$override];
}

/** @param  array<string, mixed>  $override */
function importInvoice(array $override = [], ?Contact $contact = null, ?UploadedFile $file = null): Invoice
{
    return app(ImportInvoice::class)(importData($override), $contact ?? Contact::factory()->create(), null, $file)->load(['items', 'installments']);
}

/** @return list<array{int, int, int}> */
function importedLines(Invoice $invoice): array
{
    return array_map(fn (array $line) => [$line['rate'], $line['net'], $line['vat']], $invoice->tax_lines);
}

it('stores the quick path as one line with the figures of the gross', function () {
    $invoice = importInvoice(['paid_on' => '2019-07-02']);

    expect($invoice->isImported())->toBeTrue()
        ->and($invoice->wasRecentlyCreated)->toBeTrue()
        ->and($invoice->issued_at->utc()->format('Y-m-d H:i'))->toBe('2019-06-21 12:00')
        ->and($invoice->items)->toHaveCount(1)
        ->and($invoice->items[0])->title->toBe('Rechnung 2019-0114')->quantity->toBe(1)->unit_price->toBe(100_000)->vat_rate->toBe(1900)
        ->and(importedLines($invoice))->toBe([[1900, 100_000, 19_000]])
        ->and($invoice->status())->toBe('paid')
        ->and($invoice->installments)->toHaveCount(1)
        ->and($invoice->installments[0])->amount->toBe(119_000)->paid_amount->toBe(119_000)->status->toBe(PaymentInstallmentStatus::Paid)
        ->and($invoice->installments[0]->paid_on->format('Y-m-d'))->toBe('2019-07-02')
        ->and($invoice->installments[0]->settled_via->value)->toBe('transfer')
        ->and($invoice->installments[0]->due_on->format('Y-m-d'))->toBe('2019-06-21')
        ->and($invoice->template_id)->toBeNull()->and($invoice->pdf_path)->toBeNull();
    expect(AuditLog::where('event', 'payments.invoice.imported')->count())->toBe(1)
        ->and(json_encode(AuditLog::where('event', 'payments.invoice.imported')->first()->context))->toContain('2019-0114')->not->toContain($invoice->contact->name);
});

it('stores items at their own rates and keeps the figures when the studio changes its VAT', function () {
    $invoice = importInvoice([
        'total' => 28_080,
        'items' => [
            ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => 1900],
            ['title' => 'Buch', 'quantity' => 2, 'unit_price' => 2_000, 'vat_rate' => 700],
        ],
        'vat_rate' => null,
    ]);

    expect(importedLines($invoice))->toBe([[1900, 20_000, 3_800], [700, 4_000, 280]])
        ->and($invoice->items->pluck('vat_rate')->all())->toBe([1900, 700]);

    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    $figures = InvoiceFigures::forInvoice($invoice->fresh(['items', 'installments']));

    expect($figures)->gross->toBe(28_080)->net->toBe(24_000)->vat->toBe(4_080)->vatNote->toBeNull()
        ->and($figures->rates)->toHaveCount(2);
});

it('takes the rate of the invoice for an item without one and refuses both missing', function () {
    $invoice = importInvoice(['total' => 119_000, 'items' => [['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000]]]);

    expect($invoice->items[0]->vat_rate)->toBe(1900);

    expect(fn () => importInvoice(['number' => 'B', 'vat_rate' => null, 'items' => [['title' => 'x', 'quantity' => 1, 'unit_price' => 100]]]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('items.0.vat_rate'));
});

it('stores an invoice without VAT at rate 0', function () {
    $invoice = importInvoice(['total' => 50_000, 'vat_rate' => 0]);

    expect(importedLines($invoice))->toBe([[0, 50_000, 0]])
        ->and(InvoiceFigures::forInvoice($invoice)->vat)->toBe(0);
});

it('applies the invoice discount and a negative item like an own invoice does', function () {
    $invoice = importInvoice([
        'total' => 128_520,
        'discount_type' => 'percentage', 'discount_value' => 1000,
        'items' => [['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000], ['title' => 'Album', 'quantity' => 1, 'unit_price' => 20_000]],
    ]);

    expect(importedLines($invoice))->toBe([[1900, 108_000, 20_520]])
        ->and($invoice->discount_type->value)->toBe('percentage');

    $deducted = importInvoice(['number' => 'N', 'total' => 59_500, 'items' => [['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 60_000], ['title' => 'Anzahlung', 'quantity' => 1, 'unit_price' => -10_000]]]);

    expect(importedLines($deducted))->toBe([[1900, 50_000, 9_500]]);
});

it('keeps the gross on the paper within the rounding tolerance and refuses a larger gap', function () {
    $items = [['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000]];

    expect(importedLines(importInvoice(['total' => 119_000, 'items' => $items])))->toBe([[1900, 100_000, 19_000]]);

    $within = importInvoice(['number' => 'B', 'total' => 119_001, 'items' => $items]);
    expect($within->amount())->toBe(119_001)
        ->and(InvoiceFigures::forInvoice($within)->gross)->toBe(119_001);

    try {
        importInvoice(['number' => 'C', 'total' => 120_000, 'items' => $items]);
        $this->fail('expected a refusal');
    } catch (ValidationException $e) {
        expect($e->errors()['total'])->toBe(['Die Positionen ergeben 1.190,00 €.']);
    }

    expect(Invoice::where('number', 'C')->exists())->toBeFalse();
});

it('spreads a gross within tolerance over two rates without losing a cent', function () {
    $invoice = importInvoice([
        'total' => 28_081, 'vat_rate' => null,
        'items' => [
            ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => 1900],
            ['title' => 'Buch', 'quantity' => 2, 'unit_price' => 2_000, 'vat_rate' => 700],
        ],
    ]);

    expect(InvoiceFigures::forInvoice($invoice)->gross)->toBe(28_081)
        ->and(array_sum(array_column($invoice->tax_lines, 'net')) + array_sum(array_column($invoice->tax_lines, 'vat')))->toBe(28_081)
        ->and($invoice->amount())->toBe(28_081);
});

it('stores given tax lines as sent when they add up to the total', function () {
    $invoice = importInvoice(['tax_lines' => [['rate' => 1900, 'net' => 100_001, 'vat' => 18_999]]]);

    expect(importedLines($invoice))->toBe([[1900, 100_001, 18_999]]);

    foreach ([
        [[['rate' => 1900, 'net' => 100_000, 'vat' => 19_001]], 'tax_lines', 'Netto und USt. ergeben 1.190,01 €.'],
        [[['rate' => 1900, 'net' => 90_000, 'vat' => 29_000]], 'tax_lines', 'USt. passt nicht zum Steuersatz.'],
    ] as [$lines, $key, $message]) {
        try {
            importInvoice(['number' => $message, 'tax_lines' => $lines]);
            $this->fail('expected a refusal');
        } catch (ValidationException $e) {
            expect($e->errors()[$key])->toBe([$message]);
        }
    }
});

it('turns each payment into a paid rate and the rest into one open rate', function () {
    $partial = importInvoice(['payments' => [
        ['amount' => 50_000, 'paid_on' => '2019-07-02'],
        ['amount' => 30_000, 'paid_on' => '2019-08-05', 'method' => 'manual', 'reference' => 'bar'],
    ], 'due_on' => '2019-07-05']);

    expect($partial->installments)->toHaveCount(3)
        ->and($partial->installments->pluck('amount')->all())->toBe([50_000, 30_000, 39_000])
        ->and($partial->installments->pluck('status')->map->value->all())->toBe(['paid', 'paid', 'invoiced'])
        ->and($partial->installments[1])->settled_via->value->toBe('manual')->payment_reference->toBe('bar')
        ->and($partial->amount())->toBe(119_000)->and($partial->paidAmount())->toBe(80_000)
        ->and($partial->status())->toBe('overdue')
        ->and($partial->dueOn()->format('Y-m-d'))->toBe('2019-07-05');

    $open = importInvoice(['number' => 'O', 'due_on' => '2019-07-05']);
    expect($open->status())->toBe('overdue')->and($open->installments)->toHaveCount(1);

    expect(fn () => importInvoice(['number' => 'X', 'payments' => [['amount' => 119_001, 'paid_on' => '2019-07-02']]]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors()['payments'])->toBe(['Höchstens 1.190,00 €']));
});

it('cancels the single rate of a cancelled import and counts it in no sum', function () {
    $invoice = importInvoice(['cancelled_on' => '2019-08-01']);

    expect($invoice->isCancelled())->toBeTrue()
        ->and($invoice->cancellation_kind->value)->toBe('void')
        ->and($invoice->cancellation_reason)->toBe('')
        ->and($invoice->status())->toBe('cancelled')
        ->and($invoice->installments->sole()->status)->toBe(PaymentInstallmentStatus::Cancelled)
        ->and($invoice->installments->sole()->cancelled_at->utc()->format('Y-m-d'))->toBe('2019-08-01');
});

it('returns the same invoice for a repeat and refuses the same number with other figures', function () {
    $contact = Contact::factory()->create();
    $first = importInvoice([], $contact);
    $again = importInvoice([], $contact);

    expect($again->is($first))->toBeTrue()->and($again->wasRecentlyCreated)->toBeFalse()
        ->and(Invoice::count())->toBe(1)
        ->and(AuditLog::where('event', 'payments.invoice.imported')->count())->toBe(1);

    foreach ([['total' => 119_001], ['issued_on' => '2019-06-22']] as $other) {
        try {
            importInvoice($other, $contact);
            $this->fail('expected a conflict');
        } catch (ImportNumberTaken $e) {
            expect($e->existing->is($first))->toBeTrue()->and($e->getMessage())->toBe('Die Rechnung 2019-0114 gibt es schon.');
        }
    }

    expect(Invoice::count())->toBe(1);
});

it('attaches the file of a repeat only where none is stored', function () {
    Storage::fake('documents');
    $first = importInvoice();
    $again = importInvoice([], null, legacyPdf());

    expect($again->is($first))->toBeTrue()->and($again->hasFile())->toBeTrue();

    $third = importInvoice([], null, legacyPdf('b.pdf', 'b'));
    expect($third->file_name)->toBe('rechnung.pdf');
});

it('does not draw a counter on import, and skips past an imported number when issuing an own invoice', function () {
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    $next = null;

    try {
        DB::transaction(function () use (&$next) {
            $next = app(AllocateDocumentNumber::class)(documentType: DocumentType::Invoice)['number'];

            throw new RuntimeException;
        });
    } catch (RuntimeException) {
    }

    $import = importInvoice(['number' => $next]);
    expect(NumberCounter::query()->where('document_type', DocumentType::Invoice->value)->exists())->toBeFalse();

    $own = app(IssueInvoice::class)(invoiceablePlan());

    expect($import->number)->toBe($next)
        ->and($own->number)->not->toBe($next)
        ->and(Invoice::where('number', $next)->count())->toBe(1);
});

it('replaces fields, items and payments on update and refuses a total below the credit notes', function () {
    $invoice = importInvoice(['paid_on' => '2019-07-02']);

    $updated = app(UpdateImportedInvoice::class)($invoice, importData(['number' => '2019-0115', 'total' => 59_500, 'vat_rate' => 1900, 'payments' => [['amount' => 10_000, 'paid_on' => '2019-07-03']]]), $invoice->contact, null, null);

    expect($updated->number)->toBe('2019-0115')
        ->and($updated->items)->toHaveCount(1)->and($updated->items[0]->unit_price)->toBe(50_000)
        ->and($updated->installments->pluck('amount')->all())->toBe([10_000, 49_500])
        ->and(DB::table('payment_installments')->count())->toBe(2)
        ->and(DB::table('invoice_items')->count())->toBe(1)
        ->and($updated->status())->toBe('overdue');
    expect(AuditLog::where('event', 'payments.invoice.import_updated')->count())->toBe(1);
});

it('refuses to delete an import with a credit note and deletes its rows and file otherwise', function () {
    Storage::fake('documents');
    $invoice = importInvoice(['paid_on' => '2019-07-02'], null, legacyPdf());
    $path = $invoice->file_path;
    Storage::disk('documents')->assertExists($path);

    app(IssueCreditNote::class)($invoice, 1_000, 'Nachlass');
    expect(fn () => app(DeleteImportedInvoice::class)($invoice))->toThrow(ValidationException::class);
    expect(Invoice::count())->toBe(1);
    DB::table('credit_notes')->delete();

    app(DeleteImportedInvoice::class)($invoice);

    expect(Invoice::count())->toBe(0)->and(DB::table('payment_installments')->count())->toBe(0)->and(DB::table('invoice_items')->count())->toBe(0);
    Storage::disk('documents')->assertMissing($path);
    expect(AuditLog::where('event', 'payments.invoice.import_deleted')->count())->toBe(1);
});

it('sends nothing, dispatches nothing and starts no run for an import, however late or near', function () {
    Notification::fake();
    Event::fake([InstallmentPaid::class, InstallmentOverdue::class]);
    $staff = staffMember();
    $soon = importInvoice(['number' => 'A', 'issued_on' => now()->subMonth()->toDateString(), 'due_on' => now()->addDays(3)->toDateString()]);
    $late = importInvoice(['number' => 'B', 'issued_on' => now()->subYears(2)->toDateString(), 'due_on' => now()->subYear()->toDateString()]);

    app(UpdateImportedInvoice::class)($soon, importData(['number' => 'A', 'issued_on' => now()->subMonth()->toDateString(), 'due_on' => now()->addDays(3)->toDateString(), 'total' => 59_500]), $soon->contact, null, null);

    app(DetectOverdueInstallments::class)();
    app(DraftPaymentReminders::class)();

    app(MarkInstallmentPaid::class)($late->installments->first(), SettledVia::Transfer, now()->toDateString(), null, $staff);
    app(DeleteImportedInvoice::class)($soon->fresh());

    expect($late->fresh()->isPaid())->toBeTrue()
        ->and(AutomationRun::count())->toBe(0)
        ->and(DB::table('payment_installments')->whereNotNull('overdue_notified_at')->orWhereNotNull('before_due_reminder_sent_at')->count())->toBe(0);
    Notification::assertNothingSent();
    Event::assertNotDispatched(InstallmentPaid::class);
    Event::assertNotDispatched(InstallmentOverdue::class);
    expect(AuditLog::where('event', 'payment_installment.paid')->count())->toBe(1);
});

it('lets an own invoice keep its date and its first-invoice state next to an import', function () {
    importInvoice(['issued_on' => now()->toDateString()]);

    $failed = false;
    InvoiceController::notBeforeLatestInvoice('issued_on', now()->subDays(5)->toDateString(), function () use (&$failed) {
        $failed = true;
    });

    expect($failed)->toBeFalse()->and(Invoice::query()->own()->exists())->toBeFalse();
});

it('answers 404 on the mail screens of an import', function () {
    $this->actingAs(staffMember(), 'staff');
    $invoice = importInvoice();

    $this->get("/rechnungen/{$invoice->public_id}/versenden")->assertNotFound();
    $this->post("/rechnungen/{$invoice->public_id}/versenden", ['subject' => 'x'])->assertNotFound();
});

it('keeps an import out of the gallery gate unless the gallery names it', function () {
    $gallery = Gallery::factory()->create(['download_rule' => 'after_payment']);
    $before = GalleryDownloadGate::allows($gallery);

    $import = app(ImportInvoice::class)(importData(), Contact::factory()->create(), $gallery->case, null);

    expect(GalleryDownloadGate::allows($gallery->fresh()))->toBe($before);

    $gallery->update(['download_invoice_id' => $import->id]);

    expect(GalleryDownloadGate::allows($gallery->fresh()))->toBeFalse()
        ->and(GalleryDownloadGate::invoiceToPay($gallery->fresh())->is($import))->toBeTrue()
        ->and(GalleryDownloadGate::payUrl($gallery->fresh()))->toBeNull();
});

it('books an own credit note on an import with an own number and the import VAT', function () {
    Storage::fake('documents');
    $staff = staffMember();
    $invoice = importInvoice(['paid_on' => '2019-07-02', 'vat_rate' => 700, 'total' => 107_000]);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    $note = app(IssueCreditNote::class)($invoice, 10_700, 'Rückgabe', $staff);

    expect($note->number)->not->toBe($invoice->number)
        ->and(InvoiceFigures::forInvoice($invoice->fresh())->share(10_700)->vat)->toBe(700)
        ->and(InvoiceDetailData::fromModel($invoice->fresh())->taxLines)->toEqual([['rate' => 700, 'net' => 100_000, 'vat' => 7_000]])
        ->and(InvoiceDetailData::fromModel($invoice->fresh())->portalUrl)->toBeNull();
});

/** @return array<string, mixed> */
function importBody(Contact $contact, array $override = []): array
{
    return ['number' => '2019-0114', 'issued_on' => '2019-06-21', 'total' => 119_000, 'vat_rate' => 1900, 'contact_id' => $contact->public_id, 'file' => legacyPdf('Müller "Juni".pdf'), ...$override];
}

it('imports through the form, shows the detail page and gives the original back byte for byte', function () {
    Storage::fake('documents');
    $admin = staffMember(StaffRole::Admin);
    $contact = Contact::factory()->create();
    $file = legacyPdf('Müller "Juni".pdf');

    $this->actingAs($admin, 'staff')->post('/rechnungen/hochladen', importBody($contact, ['file' => $file, 'paid_on' => '2019-07-02']))->assertRedirect();

    $invoice = Invoice::sole();
    expect($invoice->isImported())->toBeTrue()
        ->and($invoice->status())->toBe('paid')
        ->and($invoice->issued_at->utc()->format('Y-m-d H:i'))->toBe('2019-06-21 12:00');

    $this->get("/rechnungen/{$invoice->public_id}")->assertOk();

    $download = $this->get("/rechnungen/{$invoice->public_id}/pdf")->assertOk();
    expect($download->streamedContent())->toBe(file_get_contents($file->getRealPath()))
        ->and($download->headers->get('Content-Disposition'))->toStartWith('attachment')->toContain('M')
        ->and($download->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($download->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($download->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; sandbox")
        ->and($download->headers->get('Cache-Control'))->toContain('no-store');
});

it('requires a file, turns the number clash into a field error and ignores keys it did not ask for', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $contact = Contact::factory()->create();

    $this->post('/rechnungen/hochladen', importBody($contact, ['file' => null]))->assertSessionHasErrors('file');
    $this->post('/rechnungen/hochladen', importBody($contact, ['issued_on' => now()->addDay()->toDateString()]))
        ->assertSessionHasErrors(['issued_on' => 'Das Feld Rechnungsdatum darf nicht in der Zukunft liegen.']);
    $this->post('/rechnungen/hochladen', importBody($contact, ['total' => null, 'vat_rate' => null, 'items' => [['title' => 'Reportage', 'quantity' => 1]]]))
        ->assertSessionHasErrors(['items.0.unit_price' => 'Das Feld Preis muss ausgefüllt werden.']);

    $this->post('/rechnungen/hochladen', importBody($contact, ['imported_at' => null, 'tenant_id' => 'x', 'pdf_path' => 'x', 'template_id' => 1, 'file_path' => 'x']))->assertRedirect();
    $invoice = Invoice::sole();
    expect($invoice->isImported())->toBeTrue()->and($invoice->pdf_path)->toBeNull()->and($invoice->template_id)->toBeNull()->and($invoice->file_path)->not->toBe('x');

    $this->post('/rechnungen/hochladen', importBody($contact, ['total' => 50_000, 'file' => legacyPdf('b.pdf', 'b')]))->assertSessionHasErrors('number');
    expect(Invoice::count())->toBe(1);
});

it('edits an import, replaces the file and removes the old object', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $contact = Contact::factory()->create();
    $invoice = importInvoice(['paid_on' => '2019-07-02'], $contact, legacyPdf());
    $old = $invoice->file_path;

    $this->get("/rechnungen/{$invoice->public_id}/bearbeiten")->assertOk();

    $this->post("/rechnungen/{$invoice->public_id}/hochgeladen", importBody($contact, ['_method' => 'put', 'number' => '2019-0115', 'file' => legacyPdf('neu.pdf', 'b')]))->assertRedirect("/rechnungen/{$invoice->public_id}");

    $invoice->refresh();
    expect($invoice->number)->toBe('2019-0115')->and($invoice->file_name)->toBe('neu.pdf')->and($invoice->file_path)->not->toBe($old);
    Storage::disk('documents')->assertMissing($old);
    Storage::disk('documents')->assertExists($invoice->file_path);
});

it('needs the authority over the old and the new project of an edit', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $contact = Contact::factory()->create();
    $old = ClientCase::factory()->create();
    $new = ClientCase::factory()->create();
    $invoice = app(ImportInvoice::class)(importData(), $contact, $old, null);
    $move = [...importBody($contact, ['case_id' => $new->public_id]), 'file' => null];

    $deny = fn (ClientCase $project) => Gate::before(fn ($user, $ability, $arguments) => $ability === 'managePaymentPlan' && ($arguments[0] ?? null)?->is($project) ? false : null);

    $deny($new);
    $this->put("/rechnungen/{$invoice->public_id}/hochgeladen", $move)->assertForbidden();
    expect($invoice->fresh()->case_id)->toBe($old->id);
});

it('needs the authority over the old project to touch an import at all', function () {
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $old = ClientCase::factory()->create();
    $invoice = app(ImportInvoice::class)(importData(), Contact::factory()->create(), $old, null);

    Gate::before(fn ($user, $ability, $arguments) => $ability === 'managePaymentPlan' && ($arguments[0] ?? null)?->is($old) ? false : null);

    $this->delete("/rechnungen/{$invoice->public_id}/hochgeladen")->assertForbidden();
    $this->get("/rechnungen/{$invoice->public_id}/pdf")->assertForbidden();
    expect(Invoice::count())->toBe(1);
});

it('answers 404 on every import route for an own invoice', function () {
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $own = bareInvoice(['number' => 'R-1', 'imported_at' => null, 'tax_lines' => null]);
    $id = $own->public_id;

    $this->get("/rechnungen/{$id}/bearbeiten")->assertNotFound();
    $this->put("/rechnungen/{$id}/hochgeladen", importBody(Contact::factory()->create()))->assertNotFound();
    $this->delete("/rechnungen/{$id}/hochgeladen")->assertNotFound();
    $this->post("/rechnungen/{$id}/datei", ['file' => legacyPdf()])->assertNotFound();
    expect(Invoice::count())->toBe(1);
});

it('words the date errors with the labels of the form', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');

    $this->post('/rechnungen/hochladen', importBody(Contact::factory()->create(), ['due_on' => '2019-06-01']))
        ->assertSessionHasErrors(['due_on' => 'Das Feld Fälligkeitsdatum muss ein Datum nach dem Rechnungsdatum oder gleich diesem sein.']);
});

it('keeps the frozen tax lines when an edit leaves items and total alone', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $contact = Contact::factory()->create();
    $items = [['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900]];
    $lines = [['rate' => 1900, 'net' => 100_001, 'vat' => 19_000]];
    $this->post('/rechnungen/hochladen', importBody($contact, ['total' => 119_001, 'items' => $items, 'tax_lines' => $lines]))->assertRedirect();
    $invoice = Invoice::sole();

    $this->put("/rechnungen/{$invoice->public_id}/hochgeladen", importBody($contact, ['total' => 119_001, 'items' => $items, 'file' => null]))->assertRedirect();
    expect($invoice->fresh()->tax_lines)->toEqual($lines);

    $this->put("/rechnungen/{$invoice->public_id}/hochgeladen", importBody($contact, ['total' => 119_000, 'items' => $items, 'file' => null]))->assertRedirect();
    expect($invoice->fresh()->tax_lines)->toEqual([['rate' => 1900, 'net' => 100_000, 'vat' => 19_000]]);
});

it('keeps the frozen tax lines when the discount arrives as a string', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $contact = Contact::factory()->create();
    $items = [['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900]];
    $lines = [['rate' => 1900, 'net' => 90_001, 'vat' => 17_099]];
    $body = ['total' => 107_100, 'items' => $items, 'discount_type' => 'amount', 'discount_value' => 10_000];
    $this->post('/rechnungen/hochladen', importBody($contact, [...$body, 'tax_lines' => $lines]))->assertSessionHasNoErrors()->assertRedirect();
    $invoice = Invoice::sole();

    $this->put("/rechnungen/{$invoice->public_id}/hochgeladen", importBody($contact, [...$body, 'discount_value' => '10000', 'file' => null]))->assertRedirect();

    expect($invoice->fresh()->tax_lines)->toEqual($lines);
});

it('marks the rate of an import paid and does not invoice it', function () {
    Storage::fake('documents');
    $invoice = importInvoice();
    $rate = $invoice->installments()->sole();
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');

    $this->post("/raten/{$rate->public_id}/bezahlt", ['paid_on' => '2019-07-02', 'method' => 'transfer'])->assertRedirect();
    $this->post("/raten/{$rate->public_id}/rechnung")->assertNotFound();

    expect($rate->fresh()->paid_amount)->toBe($invoice->amount());
});

it('refuses a contributor and treats another tenant as absent', function () {
    Storage::fake('documents');
    $invoice = importInvoice();

    $this->actingAs(staffMember(StaffRole::Contributor), 'staff');
    $this->get('/rechnungen/hochladen')->assertForbidden();
    $this->post('/rechnungen/hochladen', importBody($invoice->contact))->assertForbidden();
    $this->delete("/rechnungen/{$invoice->public_id}/hochgeladen")->assertForbidden();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    DB::table('invoices')->update(['tenant_id' => (string) Str::uuid()]);
    $this->get("/rechnungen/{$invoice->public_id}/bearbeiten")->assertNotFound();
    $this->get("/rechnungen/{$invoice->public_id}/pdf")->assertNotFound();
    $this->delete("/rechnungen/{$invoice->public_id}/hochgeladen")->assertNotFound();
});

it('deletes through the form and refuses while a credit note exists', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $invoice = importInvoice(['paid_on' => '2019-07-02'], null, legacyPdf());

    app(IssueCreditNote::class)($invoice, 1_000, 'Nachlass');
    $this->delete("/rechnungen/{$invoice->public_id}/hochgeladen")->assertSessionHasErrors('invoice');
    expect(Invoice::count())->toBe(1);

    DB::table('credit_notes')->delete();
    $this->delete("/rechnungen/{$invoice->public_id}/hochgeladen")->assertRedirect('/rechnungen')
        ->assertSessionHas('status', "Rechnung {$invoice->number} gelöscht");
    expect(Invoice::count())->toBe(0);
});

/** A real two-page document; legacyPdf() has no pages at all. */
function twoPagePdf(): UploadedFile
{
    $page = '<</Type/Page/Parent 2 0 R/MediaBox[0 0 595 842]>>';

    return legacyUpload("%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R 4 0 R]/Count 2>>endobj\n3 0 obj{$page}endobj\n4 0 obj{$page}endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n", 'zwei.pdf');
}

it('shows the uploaded original page by page', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $url = '/rechnungen/'.importInvoice([], null, twoPagePdf())->public_id.'/datei';

    $this->get($url)->assertOk()->assertExactJson(['pages' => 2]);

    foreach ([1, 2] as $page) {
        $image = $this->get("{$url}/{$page}")->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        expect($image->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
        [$width, $height, $type] = getimagesizefromstring($image->getContent());
        expect($type)->toBe(IMAGETYPE_WEBP)->and($width)->toBeGreaterThan(0)->and($height)->toBeGreaterThan(0);
    }

    $this->get("{$url}/0")->assertNotFound();
    $this->get("{$url}/3")->assertNotFound();
});

it('shows an uploaded image as one page', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $url = '/rechnungen/'.importInvoice([], null, legacyPng())->public_id.'/datei';

    $this->get($url)->assertExactJson(['pages' => 1]);
    $this->get("{$url}/1")->assertOk()->assertHeader('Content-Type', 'image/webp');
});

it('answers 422 for an original that cannot be read', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $url = '/rechnungen/'.importInvoice([], null, legacyPdf())->public_id.'/datei';

    $this->get($url)->assertUnprocessable();
    $this->get("{$url}/1")->assertUnprocessable();
});

it('has no preview without a file or for an own invoice', function () {
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $own = bareInvoice(['number' => 'R-1', 'imported_at' => null, 'tax_lines' => null]);

    foreach ([importInvoice(), $own] as $invoice) {
        $this->get("/rechnungen/{$invoice->public_id}/datei")->assertNotFound();
        $this->get("/rechnungen/{$invoice->public_id}/datei/1")->assertNotFound();
    }
});

it('needs the authority over the project to preview an original', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $project = ClientCase::factory()->create();
    $invoice = app(ImportInvoice::class)(importData(), Contact::factory()->create(), $project, twoPagePdf());

    Gate::before(fn ($user, $ability, $arguments) => $ability === 'managePaymentPlan' && ($arguments[0] ?? null)?->is($project) ? false : null);

    $this->get("/rechnungen/{$invoice->public_id}/datei")->assertForbidden();
    $this->get("/rechnungen/{$invoice->public_id}/datei/1")->assertForbidden();
});

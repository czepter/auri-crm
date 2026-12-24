<?php

use App\Automation\Models\AutomationRun;
use App\Crm\Models\Contact;
use App\Documents\Actions\AttachOriginalFile;
use App\Documents\Jobs\PurgeDocumentObjects;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Payments\Actions\DeleteImportedCreditNote;
use App\Payments\Actions\DeleteImportedInvoice;
use App\Payments\Actions\ImportCreditNote;
use App\Payments\Actions\ImportInvoice;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\UpdateImportedCreditNote;
use App\Payments\Http\Controllers\InvoiceController;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Support\CreditNoteNumberTaken;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Stripe\StripeClient;

uses(RefreshDatabase::class);

/** @param  array<string, mixed>  $override */
function creditedInvoice(array $override = []): Invoice
{
    return app(ImportInvoice::class)(
        ['number' => '2019-0114', 'issued_on' => '2019-06-21', 'total' => 238_000, 'vat_rate' => 1900, 'paid_on' => '2019-07-02', ...$override],
        Contact::factory()->create(),
        null,
        null,
    );
}

/** @param  array<string, mixed>  $override */
function creditData(array $override = []): array
{
    return ['number' => 'GS-2019-007', 'issued_on' => '2019-08-02', 'amount' => 23_800, 'reason' => 'Album entfällt', ...$override];
}

function importCreditNote(Invoice $invoice, array $override = [], ?UploadedFile $file = null): CreditNote
{
    return app(ImportCreditNote::class)($invoice, creditData($override), $file);
}

function ownCreditNote(Invoice $invoice, int $amount = 1_000): CreditNote
{
    return app(IssueCreditNote::class)($invoice, $amount, 'Nachlass');
}

it('stores an import with the file and without, reason as empty text, nothing of an issued one', function () {
    Storage::fake('documents');
    $invoice = creditedInvoice();

    $with = importCreditNote($invoice, [], legacyPdf());
    $without = importCreditNote($invoice, ['number' => 'GS-2', 'reason' => null]);

    expect($with->isImported())->toBeTrue()->and($with->hasFile())->toBeTrue()->and($with->issued_at->utc()->format('Y-m-d H:i'))->toBe('2019-08-02 12:00')
        ->and($without->reason)->toBe('')->and($without->hasFile())->toBeFalse()
        ->and($without->pdf_path)->toBeNull()->and($without->template_id)->toBeNull()->and($without->stripe_refund_id)->toBeNull();
    Storage::disk('documents')->assertExists($with->file_path);
    expect(AuditLog::where('event', 'payments.credit_note.imported')->count())->toBe(2);
});

it('lets an own and an imported credit note share a number, but not two of a kind', function () {
    $invoice = creditedInvoice();
    $own = ownCreditNote($invoice);
    $import = importCreditNote($invoice, ['number' => $own->number]);

    expect(CreditNote::count())->toBe(2)->and(CreditNote::own()->sole()->is($own))->toBeTrue()->and(CreditNote::imported()->sole()->is($import))->toBeTrue();

    $row = fn (array $extra) => fn () => DB::transaction(fn () => CreditNote::forceCreate(['invoice_id' => $invoice->id, 'number' => $own->number, 'issued_at' => now(), 'amount' => 1, 'reason' => '', ...$extra]));
    expect($row(['imported_at' => now()]))->toThrow(UniqueConstraintViolationException::class)
        ->and($row([]))->toThrow(UniqueConstraintViolationException::class);
});

it('caps all credit notes of an invoice at its total, own and imported together', function () {
    $invoice = creditedInvoice(['total' => 100_000]);
    ownCreditNote($invoice, 30_000);
    $note = importCreditNote($invoice, ['amount' => 60_000]);

    expect(fn () => importCreditNote($invoice, ['number' => 'GS-2', 'amount' => 10_001]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors()['amount'][0])->toBe('Höchstens 100,00 €'));

    expect(fn () => app(UpdateImportedCreditNote::class)($note, creditData(['amount' => 70_001]), null))->toThrow(ValidationException::class);
    expect(app(UpdateImportedCreditNote::class)($note, creditData(['amount' => 70_000]), null)->amount)->toBe(70_000);
});

it('returns the existing credit note for a repeat that already fills the total, and refuses other figures', function () {
    Storage::fake('documents');
    $invoice = creditedInvoice(['total' => 23_800]);
    $first = importCreditNote($invoice);

    $again = importCreditNote($invoice, [], legacyPdf());

    expect($again->is($first))->toBeTrue()->and($again->wasRecentlyCreated)->toBeFalse()->and($again->hasFile())->toBeTrue()
        ->and(CreditNote::count())->toBe(1);

    $other = creditedInvoice(['number' => 'B', 'total' => 238_000]);
    expect(fn () => importCreditNote($invoice, ['amount' => 100]))->toThrow(CreditNoteNumberTaken::class)
        ->and(fn () => importCreditNote($invoice, ['issued_on' => '2019-08-03']))->toThrow(CreditNoteNumberTaken::class)
        ->and(fn () => importCreditNote($other))->toThrow(CreditNoteNumberTaken::class);
});

it('answers 404 on every route of an own invoice and of an own credit note, and refuses a cancelled import', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $own = Invoice::forceCreate(['number' => 'R-1', 'issued_at' => now()]);
    $invoice = creditedInvoice();
    $ownNote = ownCreditNote($invoice);
    $note = importCreditNote($invoice);
    $body = ['file' => legacyPdf(), ...creditData(['number' => 'X'])];

    $this->post("/rechnungen/{$own->public_id}/gutschrift/hochladen", $body)->assertNotFound();
    $this->delete("/rechnungen/{$invoice->public_id}/gutschrift/{$ownNote->public_id}/hochgeladen")->assertNotFound();
    $this->put("/rechnungen/{$invoice->public_id}/gutschrift/{$ownNote->public_id}/hochgeladen", $body)->assertNotFound();
    $this->post("/rechnungen/{$invoice->public_id}/gutschrift/{$ownNote->public_id}/datei", ['file' => legacyPdf()])->assertNotFound();
    $this->delete("/rechnungen/{$own->public_id}/gutschrift/{$note->public_id}/hochgeladen")->assertNotFound();
    expect(CreditNote::count())->toBe(2);

    $invoice->forceFill(['cancelled_at' => now()])->save();
    $this->post("/rechnungen/{$invoice->public_id}/gutschrift/hochladen", $body)->assertSessionHasErrors(['invoice' => 'Die Rechnung ist storniert.']);
    $this->put("/rechnungen/{$invoice->public_id}/gutschrift/{$note->public_id}/hochgeladen", $body)->assertSessionHasErrors('invoice');
    $this->delete("/rechnungen/{$invoice->public_id}/gutschrift/{$note->public_id}/hochgeladen")->assertRedirect();
    expect(CreditNote::count())->toBe(1);
});

it('refuses a date before the invoice day and words the errors with the labels of the form', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $invoice = creditedInvoice();

    $this->post("/rechnungen/{$invoice->public_id}/gutschrift/hochladen", ['file' => legacyPdf(), ...creditData(['issued_on' => '2019-06-20'])])
        ->assertSessionHasErrors(['issued_on' => 'Frühestens 21.06.2019']);
    $this->post("/rechnungen/{$invoice->public_id}/gutschrift/hochladen", ['file' => legacyPdf(), ...creditData(['number' => '', 'amount' => ''])])
        ->assertSessionHasErrors(['number', 'amount']);
    $this->post("/rechnungen/{$invoice->public_id}/gutschrift/hochladen", ['file' => legacyPdf(), ...creditData(['issued_on' => now()->addDay()->toDateString()])])
        ->assertSessionHasErrors('issued_on');

    $this->post("/rechnungen/{$invoice->public_id}/gutschrift/hochladen", ['file' => legacyPdf(), ...creditData(['number' => ''])])
        ->assertSessionHasErrors(['number' => 'Das Feld Gutschriftnummer muss ausgefüllt werden.']);
});

it('imports through the form, requires the file, ignores keys it did not ask for and gives the original back', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $invoice = creditedInvoice();
    $file = legacyPdf('Gutschrift "Juni".pdf');

    $this->post("/rechnungen/{$invoice->public_id}/gutschrift/hochladen", creditData())->assertSessionHasErrors('file');

    $this->post("/rechnungen/{$invoice->public_id}/gutschrift/hochladen", [
        ...creditData(), 'file' => $file, 'imported_at' => null, 'tenant_id' => 'x', 'invoice_id' => 99, 'pdf_path' => 'x', 'template_id' => 1, 'stripe_refund_id' => 'x', 'file_path' => 'x',
    ])->assertRedirect();

    $note = CreditNote::sole();
    expect($note->isImported())->toBeTrue()->and($note->invoice_id)->toBe($invoice->id)->and($note->pdf_path)->toBeNull()
        ->and($note->template_id)->toBeNull()->and($note->stripe_refund_id)->toBeNull()->and($note->file_path)->not->toBe('x');

    $this->post("/rechnungen/{$invoice->public_id}/gutschrift/hochladen", ['file' => legacyPdf('b.pdf', 'b'), ...creditData(['amount' => 100])])
        ->assertSessionHasErrors(['number' => 'Die Gutschrift GS-2019-007 gibt es schon.']);

    $download = $this->get("/rechnungen/{$invoice->public_id}/gutschrift/{$note->public_id}")->assertOk();
    expect($download->streamedContent())->toBe(file_get_contents($file->getRealPath()))
        ->and($download->headers->get('Content-Disposition'))->toStartWith('attachment')
        ->and($download->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($download->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($download->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; sandbox")
        ->and($download->headers->get('Cache-Control'))->toContain('no-store');

    $other = creditedInvoice(['number' => 'B']);
    $this->get("/rechnungen/{$other->public_id}/gutschrift/{$note->public_id}")->assertNotFound();
});

it('edits an import, replaces the file and removes the old object, then deletes it with its file', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $invoice = creditedInvoice();
    $note = importCreditNote($invoice, [], legacyPdf());
    $old = $note->file_path;

    $this->post("/rechnungen/{$invoice->public_id}/gutschrift/{$note->public_id}/hochgeladen", ['_method' => 'put', ...creditData(['number' => 'GS-9', 'amount' => 500, 'reason' => null]), 'file' => legacyPdf('neu.pdf', 'b')])->assertRedirect();

    $note->refresh();
    expect($note->number)->toBe('GS-9')->and($note->amount)->toBe(500)->and($note->reason)->toBe('')->and($note->file_name)->toBe('neu.pdf');
    Storage::disk('documents')->assertMissing($old);
    Storage::disk('documents')->assertExists($note->file_path);
    expect(AuditLog::where('event', 'payments.credit_note.import_updated')->count())->toBe(1);

    $this->delete("/rechnungen/{$invoice->public_id}/gutschrift/{$note->public_id}/hochgeladen")->assertRedirect()
        ->assertSessionHas('status', 'Gutschrift GS-9 gelöscht');
    expect(CreditNote::count())->toBe(0);
    Storage::disk('documents')->assertMissing($note->file_path);
    expect(AuditLog::where('event', 'payments.credit_note.import_deleted')->count())->toBe(1);
});

it('attaches a file later and refuses a second one', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $invoice = creditedInvoice();
    $note = importCreditNote($invoice);

    $this->post("/rechnungen/{$invoice->public_id}/gutschrift/{$note->public_id}/datei", ['file' => legacyPdf()])->assertRedirect();
    expect($note->fresh()->hasFile())->toBeTrue()
        ->and(AuditLog::where('event', 'payments.credit_note.file_attached')->count())->toBe(1);

    $this->post("/rechnungen/{$invoice->public_id}/gutschrift/{$note->public_id}/datei", ['file' => legacyPdf('b.pdf', 'b')])->assertStatus(409);
});

it('does not move the date floor or the number of the next own credit note', function () {
    $invoice = creditedInvoice(['issued_on' => now()->subMonth()->toDateString(), 'paid_on' => now()->subMonth()->toDateString()]);
    $before = DB::table('quote_number_counters')->get()->all();

    importCreditNote($invoice, ['issued_on' => now()->toDateString(), 'number' => '2026-GS-1']);

    expect(DB::table('quote_number_counters')->get()->all())->toEqual($before);

    $floor = fn () => (function () use ($invoice) {
        $failed = null;
        InvoiceController::notBeforeLatestCreditNote($invoice, 'issued_on', now()->subDays(3)->toDateString(), function ($message) use (&$failed) {
            $failed = $message;
        });

        return $failed;
    })();
    expect($floor())->toBeNull();

    DB::beginTransaction();
    $next = ownCreditNote($invoice)->number;
    DB::rollBack();
    importCreditNote($invoice, ['number' => $next, 'issued_on' => now()->toDateString()]);

    $own = ownCreditNote($invoice);
    expect($own->number)->toBe($next)->and(CreditNote::own()->count())->toBe(1)->and(CreditNote::imported()->count())->toBe(2);
});

it('refuses an own credit note with 0 left when imports exceed what was paid', function () {
    $invoice = creditedInvoice(['total' => 100_000, 'payments' => [['amount' => 10_000, 'paid_on' => '2019-07-02']], 'paid_on' => null]);
    importCreditNote($invoice, ['amount' => 20_000]);

    expect(fn () => ownCreditNote($invoice))
        ->toThrow(fn (ValidationException $e) => expect($e->errors()['amount'][0])->toBe(__('payments.creditNoteTooLarge', ['amount' => 0])));
});

it('sends nothing, dispatches nothing and calls no Stripe API for an import, an edit, a delete or a file', function () {
    Storage::fake('documents');
    $invoice = creditedInvoice();
    Notification::fake();
    Queue::fake()->except(PurgeDocumentObjects::class);
    app()->bind(StripeClient::class, fn () => throw new RuntimeException('Stripe was constructed.'));

    $note = importCreditNote($invoice, [], legacyPdf());
    app(UpdateImportedCreditNote::class)($note, creditData(['amount' => 100]), legacyPdf('b.pdf', 'b'));
    app(DeleteImportedCreditNote::class)($note->fresh());

    Notification::assertNothingSent();
    Queue::assertNothingPushed();
    expect(AutomationRun::count())->toBe(0);
});

it('deletes an import with its imported credit notes and their files, and refuses while an own one exists', function () {
    Storage::fake('documents');
    $invoice = creditedInvoice();
    $note = importCreditNote($invoice, [], legacyPdf());
    $kept = creditedInvoice(['number' => 'B']);
    ownCreditNote($kept);

    expect(fn () => app(DeleteImportedInvoice::class)($kept))->toThrow(ValidationException::class);
    expect(Invoice::count())->toBe(2)->and(CreditNote::count())->toBe(2);

    $later = importCreditNote($invoice, ['number' => 'GS-LATE']);
    app(AttachOriginalFile::class)($later, legacyPdf('later.pdf', 'z'));
    $later->refresh();
    Storage::disk('documents')->assertExists($later->file_path);

    app(DeleteImportedInvoice::class)($invoice);

    expect(Invoice::count())->toBe(1)->and(CreditNote::count())->toBe(1);
    Storage::disk('documents')->assertMissing($note->file_path);
    Storage::disk('documents')->assertMissing($later->file_path);
    expect(AuditLog::where('event', 'payments.credit_note.import_deleted')->count())->toBe(2);
});

it('lists imported credit notes in the row data of the invoice page', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $invoice = creditedInvoice();
    $own = ownCreditNote($invoice);
    importCreditNote($invoice, [], legacyPdf());
    importCreditNote($invoice, ['number' => 'GS-2']);

    $this->get("/rechnungen/{$invoice->public_id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('invoice.row.creditNotes.1.imported', true)
        ->where('invoice.row.creditNotes.1.fileName', 'rechnung.pdf')
        ->where('invoice.row.creditNotes.1.hasDocument', true)
        ->where('invoice.row.creditNotes.2.hasDocument', false)
        ->where('invoice.row.creditNotes.2.fileName', null)
        ->where('invoice.row.creditNotes.0.imported', false)
        ->where('invoice.row.creditNotes.0.id', $own->public_id));
});

it('refuses a contributor and treats another tenant as absent', function () {
    Storage::fake('documents');
    $invoice = creditedInvoice();
    $note = importCreditNote($invoice);

    $this->actingAs(staffMember(StaffRole::Contributor), 'staff');
    $this->post("/rechnungen/{$invoice->public_id}/gutschrift/hochladen", ['file' => legacyPdf(), ...creditData(['number' => 'X'])])->assertForbidden();
    $this->delete("/rechnungen/{$invoice->public_id}/gutschrift/{$note->public_id}/hochgeladen")->assertForbidden();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    DB::table('credit_notes')->update(['tenant_id' => (string) Str::uuid()]);
    $this->delete("/rechnungen/{$invoice->public_id}/gutschrift/{$note->public_id}/hochgeladen")->assertNotFound();
    $this->get("/rechnungen/{$invoice->public_id}/gutschrift/{$note->public_id}")->assertNotFound();
});

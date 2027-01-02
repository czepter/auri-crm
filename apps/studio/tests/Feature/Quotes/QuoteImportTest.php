<?php

use App\Crm\Models\ClientCase;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Numbering\Models\NumberCounter;
use App\Quotes\Actions\DeleteImportedQuote;
use App\Quotes\Actions\ImportQuote;
use App\Quotes\Actions\UpdateImportedQuote;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Support\ImportedQuoteNumberTaken;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

uses(RefreshDatabase::class);

/** @param  array<string, mixed>  $override */
function quoteData(array $override = []): array
{
    return ['number' => 'A-2019-07', 'sent_on' => '2019-06-21', 'status' => 'accepted', 'accepted_on' => '2019-06-28', 'total' => 119_000, 'vat_rate' => 1900, ...$override];
}

/** @param  array<string, mixed>  $override */
function importedQuote(array $override = [], ?ClientCase $project = null, ?UploadedFile $file = null): Quote
{
    return app(ImportQuote::class)(quoteData($override), $project ?? ClientCase::factory()->create(), $file)->load('items');
}

/** @return list<array{int, int, int}> */
function quoteLines(Quote $quote): array
{
    return array_map(fn (array $line) => [$line['rate'], $line['net'], $line['vat']], $quote->tax_lines);
}

/** @param  array<string, mixed>  $override */
function quoteBody(ClientCase $project, array $override = []): array
{
    return ['number' => 'A-2019-07', 'case_id' => $project->public_id, 'sent_on' => '2019-06-21', 'status' => 'accepted', 'accepted_on' => '2019-06-28', 'total' => 119_000, 'vat_rate' => 1900, 'file' => legacyPdf('Angebot "Juni".pdf'), ...$override];
}

it('stores the quick path as one line with the figures of the gross', function () {
    $quote = importedQuote();

    expect($quote->isImported())->toBeTrue()
        ->and($quote->wasRecentlyCreated)->toBeTrue()
        ->and($quote->status)->toBe(QuoteStatus::Accepted)
        ->and($quote->sent_at->utc()->format('Y-m-d H:i'))->toBe('2019-06-21 12:00')
        ->and($quote->accepted_at->utc()->format('Y-m-d H:i'))->toBe('2019-06-28 12:00')
        ->and($quote->share_token)->toBeNull()
        ->and($quote->items)->toHaveCount(1)
        ->and($quote->items[0])->title->toBe('Angebot A-2019-07')->quantity->toBe(1)->unit_price->toBe(100_000)->vat_rate->toBe(1900)
        ->and(quoteLines($quote))->toBe([[1900, 100_000, 19_000]])
        ->and($quote)->net->toBe(100_000)->vat_amount->toBe(19_000)->total->toBe(100_000)->vat_mode->toBe('standard')
        ->and($quote->gross())->toBe(119_000);
    expect(AuditLog::where('event', 'quote.imported')->count())->toBe(1)
        ->and(AuditLog::whereIn('event', ['quote.created', 'quote.accepted', 'quote.sent'])->count())->toBe(0);
});

it('stores items at their own rates and keeps the figures when the studio changes its VAT', function () {
    $quote = importedQuote([
        'total' => 28_080,
        'vat_rate' => null,
        'items' => [
            ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 20_000, 'vat_rate' => 1900],
            ['title' => 'Buch', 'quantity' => 2, 'unit_price' => 2_000, 'vat_rate' => 700],
        ],
    ]);

    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    $stored = $quote->fresh('items');

    expect(quoteLines($stored))->toBe([[1900, 20_000, 3_800], [700, 4_000, 280]])
        ->and($stored->vatLines())->toBe($stored->tax_lines)
        ->and($stored->gross())->toBe(28_080)
        ->and($stored->net)->toBe(24_000);
});

it('stores rate 0 and a negative item', function () {
    expect(quoteLines(importedQuote(['total' => 50_000, 'vat_rate' => 0])))->toBe([[0, 50_000, 0]]);

    $deducted = importedQuote(['number' => 'N', 'total' => 59_500, 'items' => [['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 60_000], ['title' => 'Anzahlung', 'quantity' => 1, 'unit_price' => -10_000]]]);

    expect(quoteLines($deducted))->toBe([[1900, 50_000, 9_500]]);
});

it('keeps the gross on the paper within the tolerance and refuses a larger gap', function () {
    $items = [['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000]];

    expect(importedQuote(['number' => 'B', 'total' => 119_001, 'items' => $items])->gross())->toBe(119_001);

    try {
        importedQuote(['number' => 'C', 'total' => 120_000, 'items' => $items]);
        $this->fail('expected a refusal');
    } catch (ValidationException $e) {
        expect($e->errors()['total'])->toBe(['Die Positionen ergeben 1.190,00 €.']);
    }

    expect(Quote::where('number', 'C')->exists())->toBeFalse();
});

it('stores given tax lines as sent when they add up and refuses wrong ones', function () {
    expect(quoteLines(importedQuote(['tax_lines' => [['rate' => 1900, 'net' => 100_001, 'vat' => 18_999]]])))->toBe([[1900, 100_001, 18_999]]);

    foreach ([
        [[['rate' => 1900, 'net' => 100_000, 'vat' => 19_001]], 'Netto und USt. ergeben 1.190,01 €.'],
        [[['rate' => 1900, 'net' => 90_000, 'vat' => 29_000]], 'USt. passt nicht zum Steuersatz.'],
    ] as [$lines, $message]) {
        try {
            importedQuote(['number' => $message, 'tax_lines' => $lines]);
            $this->fail('expected a refusal');
        } catch (ValidationException $e) {
            expect($e->errors()['tax_lines'])->toBe([$message]);
        }
    }
});

it('returns the same quote for a repeat and refuses the same number with other figures', function () {
    $project = ClientCase::factory()->create();
    $first = importedQuote([], $project);
    $again = importedQuote([], $project);

    expect($again->is($first))->toBeTrue()->and($again->wasRecentlyCreated)->toBeFalse()
        ->and(Quote::count())->toBe(1)
        ->and(AuditLog::where('event', 'quote.imported')->count())->toBe(1);

    foreach ([['total' => 119_001], ['sent_on' => '2019-06-22']] as $other) {
        try {
            importedQuote($other, $project);
            $this->fail('expected a conflict');
        } catch (ImportedQuoteNumberTaken $e) {
            expect($e->existing->is($first))->toBeTrue()->and($e->getMessage())->toBe('Das Angebot A-2019-07 gibt es schon.');
        }
    }
});

it('lets an own and an imported quote share a number, but not two imports', function () {
    $own = Quote::factory()->create(['number' => 'A-2019-07', 'status' => 'draft']);
    $import = importedQuote();

    expect(Quote::count())->toBe(2)->and(Quote::own()->count())->toBe(1)->and(Quote::imported()->sole()->is($import))->toBeTrue()
        ->and($own->isImported())->toBeFalse();

    expect(fn () => DB::transaction(fn () => Quote::forceCreate([...$import->only(['case_id', 'number', 'status', 'tax_lines']), 'imported_at' => now()])))->toThrow(UniqueConstraintViolationException::class);
});

it('does not draw or block an own number', function () {
    $import = importedQuote(['number' => '2026-0001']);

    expect(NumberCounter::query()->exists())->toBeFalse()->and($import->number)->toBe('2026-0001');
});

it('refuses an import without frozen lines, a token or a valid status, and the same file twice', function () {
    $row = fn (array $override = []) => fn () => DB::transaction(fn () => Quote::forceCreate([
        'case_id' => ClientCase::factory()->create()->id, 'number' => Str::random(6), 'status' => 'sent', 'imported_at' => now(), 'tax_lines' => [['rate' => 1900, 'net' => 100, 'vat' => 19]], 'share_token' => null, ...$override,
    ]));

    expect($row(['tax_lines' => null]))->toThrow(QueryException::class)
        ->and($row(['share_token' => 'abc']))->toThrow(QueryException::class)
        ->and($row(['status' => 'draft']))->toThrow(QueryException::class)
        ->and($row(['number' => null]))->toThrow(QueryException::class);

    $row(['file_sha256' => str_repeat('a', 64)])();
    expect($row(['file_sha256' => str_repeat('a', 64)]))->toThrow(UniqueConstraintViolationException::class);
});

it('opens the guard for an import only, keyed on the stored column', function () {
    $own = Quote::factory()->create(['status' => 'sent', 'sent_at' => now(), 'number' => 'Q-1']);

    expect(fn () => $own->update(['number' => 'Q-2']))->toThrow(RuntimeException::class);

    $import = importedQuote();
    $import->forceFill(['valid_until' => '2019-07-21', 'status' => 'expired'])->save();
    expect($import->fresh()->status)->toBe(QuoteStatus::Expired);

    $draft = Quote::factory()->create();
    expect(fn () => $draft->forceFill(['imported_at' => now()])->save())->toThrow(RuntimeException::class);
    expect(fn () => $import->fresh()->forceFill(['imported_at' => null])->save())->toThrow(RuntimeException::class);
});

it('replaces fields and items on update, keeps frozen lines and swaps the file', function () {
    Storage::fake('documents');
    $project = ClientCase::factory()->create();
    $quote = importedQuote(['total' => 119_001, 'tax_lines' => [['rate' => 1900, 'net' => 100_001, 'vat' => 19_000]]], $project, legacyPdf());
    $old = $quote->file_path;

    $same = app(UpdateImportedQuote::class)($quote, quoteData(['total' => 119_001, 'number' => 'A-2019-08']), $project, legacyPdf('neu.pdf', 'b'));

    expect($same->number)->toBe('A-2019-08')->and($same->file_name)->toBe('neu.pdf')->and($same->file_path)->not->toBe($old)
        ->and(DB::table('quote_items')->count())->toBe(1);
    Storage::disk('documents')->assertMissing($old);

    $changed = app(UpdateImportedQuote::class)($same, quoteData(['number' => 'A-2019-08', 'total' => 59_500, 'status' => 'sent', 'accepted_on' => null]), $project, null);

    expect($changed->status)->toBe(QuoteStatus::Sent)->and($changed->accepted_at)->toBeNull()
        ->and($changed->gross())->toBe(59_500)->and($changed->items[0]->unit_price)->toBe(50_000)
        ->and(AuditLog::where('event', 'quote.import_updated')->count())->toBe(2);
});

it('deletes the row, its items and its file', function () {
    Storage::fake('documents');
    $quote = importedQuote([], null, legacyPdf());
    $path = $quote->file_path;

    app(DeleteImportedQuote::class)($quote);

    expect(Quote::count())->toBe(0)->and(DB::table('quote_items')->count())->toBe(0)
        ->and(AuditLog::where('event', 'quote.import_deleted')->count())->toBe(1);
    Storage::disk('documents')->assertMissing($path);
});

it('answers 404 on the import actions for an own quote', function () {
    $own = Quote::factory()->create();

    expect(fn () => app(UpdateImportedQuote::class)($own, quoteData(), $own->case, null))->toThrow(NotFoundHttpException::class)
        ->and(fn () => app(DeleteImportedQuote::class)($own))->toThrow(NotFoundHttpException::class);
});

it('imports through the form, shows the detail page and gives the original back byte for byte', function () {
    Storage::fake('documents');
    $project = ClientCase::factory()->create();
    $file = legacyPdf('Angebot "Juni".pdf');

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post('/angebote/hochladen', quoteBody($project, ['file' => $file]))->assertRedirect();

    $quote = Quote::sole();
    expect($quote->isImported())->toBeTrue()->and($quote->case_id)->toBe($project->id);

    $this->get("/angebote/{$quote->public_id}")->assertOk();

    $download = $this->get("/angebote/{$quote->public_id}/pdf")->assertOk();
    expect($download->streamedContent())->toBe(file_get_contents($file->getRealPath()))
        ->and($download->headers->get('Content-Disposition'))->toStartWith('attachment')
        ->and($download->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($download->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($download->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; sandbox")
        ->and($download->headers->get('Cache-Control'))->toContain('no-store');
});

it('requires a file, turns the number clash into a field error and ignores keys it did not ask for', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $project = ClientCase::factory()->create();

    $this->post('/angebote/hochladen', quoteBody($project, ['file' => null]))->assertSessionHasErrors('file');

    $this->post('/angebote/hochladen', quoteBody($project, ['imported_at' => null, 'share_token' => 'x', 'tenant_id' => 'x', 'file_path' => 'x', 'tax_lines' => null]))->assertRedirect();
    $quote = Quote::sole();
    expect($quote->isImported())->toBeTrue()->and($quote->share_token)->toBeNull()->and($quote->file_path)->not->toBe('x');

    $this->post('/angebote/hochladen', quoteBody($project, ['total' => 50_000, 'file' => legacyPdf('b.pdf', 'b')]))->assertSessionHasErrors('number');
    expect(Quote::count())->toBe(1);
});

it('words the errors with the labels of the form and takes acceptance only for accepted', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $project = ClientCase::factory()->create();

    $this->post('/angebote/hochladen', quoteBody($project, ['valid_until' => '2019-06-01']))
        ->assertSessionHasErrors(['valid_until' => 'Das Feld Gültig bis muss ein Datum nach dem Angebotsdatum oder gleich diesem sein.']);
    $tomorrow = now()->addDay()->toDateString();
    $this->post('/angebote/hochladen', quoteBody($project, ['sent_on' => $tomorrow, 'accepted_on' => null]))
        ->assertSessionHasErrors(['sent_on' => 'Das Feld Angebotsdatum darf nicht in der Zukunft liegen.']);
    $this->post('/angebote/hochladen', quoteBody($project, ['status' => 'sent']))->assertSessionHasErrors('accepted_on');
    $this->post('/angebote/hochladen', quoteBody($project, ['total' => null, 'vat_rate' => null, 'items' => [['title' => 'Reportage', 'quantity' => 1]]]))
        ->assertSessionHasErrors(['items.0.unit_price' => 'Das Feld Preis muss ausgefüllt werden.']);
    $this->post('/angebote/hochladen', quoteBody($project, ['status' => 'declined', 'accepted_on' => null]))->assertSessionHasErrors('status');
    expect(Quote::count())->toBe(0);
});

it('edits an import through the form and moves it only with authority over both projects', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $old = ClientCase::factory()->create();
    $new = ClientCase::factory()->create();
    $quote = importedQuote([], $old, legacyPdf());

    $this->get("/angebote/{$quote->public_id}/bearbeiten")->assertInertia(fn ($page) => $page->where('quote.vatEdited', false));

    Gate::before(fn ($user, $ability, $arguments) => $ability === 'manageContracts' && ($arguments[0] ?? null)?->is($new) ? false : null);
    $this->put("/angebote/{$quote->public_id}/hochgeladen", [...quoteBody($new), 'file' => null])->assertForbidden();
    expect($quote->fresh()->case_id)->toBe($old->id);
});

it('deletes through the form', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $quote = importedQuote([], null, legacyPdf());

    $this->delete("/angebote/{$quote->public_id}/hochgeladen")->assertRedirect('/angebote')
        ->assertSessionHas('status', "Angebot {$quote->number} gelöscht");
    expect(Quote::count())->toBe(0);
});

it('lets a contributor see the row and the page but not upload, edit, delete or fetch the file', function () {
    Storage::fake('documents');
    $quote = importedQuote([], null, legacyPdf());
    $project = $quote->case;

    $this->actingAs(staffMember(StaffRole::Contributor), 'staff');
    Gate::before(fn ($user, $ability) => $ability === 'view' ? true : null);
    expect(props('/angebote')['canUpload'])->toBeFalse();
    $this->get("/angebote/{$quote->public_id}")->assertOk();
    $this->get('/angebote/hochladen')->assertForbidden();
    $this->post('/angebote/hochladen', quoteBody($project))->assertForbidden();
    $this->get("/angebote/{$quote->public_id}/bearbeiten")->assertForbidden();
    $this->put("/angebote/{$quote->public_id}/hochgeladen", quoteBody($project))->assertForbidden();
    $this->delete("/angebote/{$quote->public_id}/hochgeladen")->assertForbidden();
    $this->post("/angebote/{$quote->public_id}/datei", ['file' => legacyPdf('b.pdf', 'b')])->assertForbidden();
    $this->get("/angebote/{$quote->public_id}/pdf")->assertForbidden();
    expect(Quote::count())->toBe(1);
});

it('treats a project of another tenant as absent', function () {
    Storage::fake('documents');
    $foreign = ClientCase::factory()->create();
    DB::table('cases')->where('id', $foreign->id)->update(['tenant_id' => (string) Str::uuid()]);
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');

    $this->post('/angebote/hochladen', quoteBody($foreign))->assertNotFound();
    expect(Quote::count())->toBe(0);
});

it('answers 404 on every import route for an own quote', function () {
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $own = Quote::factory()->create();
    $id = $own->public_id;

    $this->get("/angebote/{$id}/bearbeiten")->assertNotFound();
    $this->put("/angebote/{$id}/hochgeladen", quoteBody($own->case))->assertNotFound();
    $this->delete("/angebote/{$id}/hochgeladen")->assertNotFound();
    $this->post("/angebote/{$id}/datei", ['file' => legacyPdf()])->assertNotFound();
    expect(Quote::count())->toBe(1);
});

it('attaches a file to an import once and refuses a second', function () {
    Storage::fake('documents');
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $quote = importedQuote();

    $this->post("/angebote/{$quote->public_id}/datei", ['file' => legacyPdf()])->assertRedirect();
    expect($quote->fresh()->hasFile())->toBeTrue()->and(AuditLog::where('event', 'quote.file_attached')->count())->toBe(1);

    $this->post("/angebote/{$quote->public_id}/datei", ['file' => legacyPdf('b.pdf', 'b')])->assertStatus(409);
});

it('lists imports with their flag and the upload right on /angebote', function () {
    Storage::fake('documents');
    $quote = importedQuote([], null, legacyPdf());
    Quote::factory()->create(['status' => 'draft']);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $page = props('/angebote');

    expect($page['canUpload'])->toBeTrue()
        ->and(collect($page['quotes'])->firstWhere('id', $quote->public_id))->toMatchArray(['imported' => true, 'fileName' => 'rechnung.pdf', 'total' => 119_000, 'status' => 'accepted'])
        ->and(collect($page['quotes'])->where('imported', false))->toHaveCount(1);
});

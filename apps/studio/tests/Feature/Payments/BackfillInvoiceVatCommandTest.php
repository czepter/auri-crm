<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use App\Numbering\Models\NumberRange;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\MergeDataSnapshot;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::store('redis')->flush();
    Storage::fake('documents');
    Storage::fake('media');
    Bus::fake();
    StudioSettings::query()->update(['tax_number' => '22/123/45678']);
    StudioSettings::forgetCurrent();
});

function clearFrozenInvoiceVat(Invoice $invoice): Invoice
{
    DB::table('invoices')->where('id', $invoice->id)->update([
        'vat_mode' => null,
        'vat_rate' => null,
        'vat_note' => null,
    ]);

    return $invoice->fresh(['items.installment', 'installments', 'case']);
}

function freezeSnapshotOnDisk(Invoice $invoice, string $disk = 'documents'): string
{
    $path = "invoices/{$invoice->tenant_id}/{$invoice->public_id}.pdf";
    $pdfBytes = '%PDF-1.4-frozen-'.$invoice->public_id;

    app(RenderInvoicePdf::class)->forInvoice($invoice->fresh(['template', 'case', 'contact', 'installments.plan.case', 'items']), snapshotPath: $path);

    if ($disk === 'media') {
        $jsonPath = MergeDataSnapshot::pathFor($path);
        Storage::disk('media')->put($jsonPath, (string) Storage::disk('documents')->get($jsonPath));
        Storage::disk('documents')->delete($jsonPath);
    }

    Storage::disk($disk)->put($path, $pdfBytes);
    DB::table('invoices')->where('id', $invoice->id)->update(['pdf_path' => $path]);

    return $pdfBytes;
}

it('runs as a dry-run by default without writing and backfills unambiguous invoices from snapshot (including media fallback), quote and audit_logs without touching PDFs', function () {
    $note = 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.';

    $contact = Contact::factory()->create();
    $fromMediaSnapshot = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [['title' => 'Business-Porträt', 'quantity' => 1, 'unit_price' => 20_000]],
        now()->addDays(14)->toDateString(),
    );
    $pdfBytes = freezeSnapshotOnDisk($fromMediaSnapshot, 'media');
    $snapshotBytes = (string) Storage::disk('media')->get(MergeDataSnapshot::pathFor($fromMediaSnapshot->fresh()->pdf_path));
    clearFrozenInvoiceVat($fromMediaSnapshot);

    $project = bookedContactProject();
    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => '2026-AN-0001',
        'status' => QuoteStatus::Accepted,
        'net' => 40_000,
        'total' => 40_000,
        'vat_mode' => 'small_business',
        'vat_rate' => 0,
        'vat_note' => $note,
        'vat_amount' => 0,
        'accepted_at' => now()->subMinute(),
    ]);
    QuoteItem::factory()->for($quote)->create(['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 40_000]);
    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 40_000]);
    $rate = PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 40_000,
        'due_on' => now()->addDays(14)->toDateString(),
        'quote_id' => $quote->id,
    ]);
    $fromQuote = app(IssueInvoice::class)($rate);
    clearFrozenInvoiceVat($fromQuote);

    app(UpdateStudioSetting::class)('vat_rate', 700, null);
    $fromAudit = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [['title' => 'Bildband', 'quantity' => 1, 'unit_price' => 10_000]],
        now()->addDays(14)->toDateString(),
    );
    clearFrozenInvoiceVat($fromAudit);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    Artisan::call('invoices:backfill-vat');
    $dryOutput = Artisan::output();

    expect($dryOutput)->toContain('Probelauf')
        ->and($dryOutput)->toContain($fromMediaSnapshot->number)
        ->and($dryOutput)->toContain($fromQuote->number)
        ->and($dryOutput)->toContain($fromAudit->number)
        ->and($fromMediaSnapshot->fresh()->vat_mode)->toBeNull()
        ->and($fromQuote->fresh()->vat_mode)->toBeNull()
        ->and($fromAudit->fresh()->vat_mode)->toBeNull();

    Artisan::call('invoices:backfill-vat', ['--write' => true]);

    expect($fromMediaSnapshot->fresh()->only(['vat_mode', 'vat_rate', 'vat_note']))->toBe([
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
        'vat_note' => null,
    ])->and($fromQuote->fresh()->only(['vat_mode', 'vat_rate', 'vat_note']))->toBe([
        'vat_mode' => 'small_business',
        'vat_rate' => 0,
        'vat_note' => $note,
    ])->and($fromAudit->fresh()->only(['vat_mode', 'vat_rate', 'vat_note']))->toBe([
        'vat_mode' => 'standard',
        'vat_rate' => 700,
        'vat_note' => null,
    ])->and(Storage::disk('media')->get($fromMediaSnapshot->fresh()->pdf_path))->toBe($pdfBytes)
        ->and(Storage::disk('media')->get(MergeDataSnapshot::pathFor($fromMediaSnapshot->fresh()->pdf_path)))->toBe($snapshotBytes);
});

it('leaves invoices NULL and prints number and reason when sources contradict or remain ambiguous', function () {
    $contact = Contact::factory()->create();

    $project = bookedContactProject();
    $quote = Quote::factory()->for($project, 'case')->create([
        'number' => '2026-AN-0010',
        'status' => QuoteStatus::Accepted,
        'net' => 50_000,
        'total' => 50_000,
        'vat_mode' => 'small_business',
        'vat_rate' => 0,
        'vat_note' => '§ 19 UStG',
        'vat_amount' => 0,
        'accepted_at' => now()->subHour(),
    ]);
    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 50_000]);
    $rate = PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 50_000,
        'due_on' => now()->addDays(14)->toDateString(),
        'quote_id' => $quote->id,
    ]);
    $conflicting = app(IssueInvoice::class)($rate);
    $conflictPath = "invoices/{$conflicting->tenant_id}/{$conflicting->public_id}.pdf";
    Storage::disk('documents')->put(MergeDataSnapshot::pathFor($conflictPath), json_encode([
        'invoice' => [
            'number' => $conflicting->number,
            'vatRate' => '19 %',
            'vatNote' => '',
            'vatLines' => [['rate' => '19 %', 'net' => '420,17 €', 'vat' => '79,83 €']],
            'lines' => [],
        ],
    ]));
    DB::table('invoices')->where('id', $conflicting->id)->update(['pdf_path' => $conflictPath]);
    clearFrozenInvoiceVat($conflicting);

    $customOnly = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [['title' => 'Fachbuch', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700]],
        now()->addDays(14)->toDateString(),
    );
    freezeSnapshotOnDisk($customOnly);
    clearFrozenInvoiceVat($customOnly);

    Artisan::call('invoices:backfill-vat', ['--write' => true]);
    $firstOutput = Artisan::output();

    expect($conflicting->fresh()->vat_mode)->toBeNull()
        ->and($conflicting->fresh()->vat_rate)->toBeNull()
        ->and($customOnly->fresh()->vat_mode)->toBeNull()
        ->and($customOnly->fresh()->vat_rate)->toBeNull()
        ->and($firstOutput)->toContain($conflicting->number)
        ->and($firstOutput)->toContain('Widerspruch')
        ->and($firstOutput)->toContain($customOnly->number)
        ->and($firstOutput)->toContain('eigene Steuersätze');

    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    $auditConflict = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [['title' => 'Workshop', 'quantity' => 1, 'unit_price' => 10_000]],
        now()->addDays(14)->toDateString(),
    );
    $auditConflictPath = "invoices/{$auditConflict->tenant_id}/{$auditConflict->public_id}.pdf";
    Storage::disk('documents')->put(MergeDataSnapshot::pathFor($auditConflictPath), json_encode([
        'invoice' => [
            'number' => $auditConflict->number,
            'vatRate' => '19 %',
            'vatNote' => '',
            'vatLines' => [['rate' => '19 %', 'net' => '100,00 €', 'vat' => '19,00 €']],
        ],
    ]));
    DB::table('invoices')->where('id', $auditConflict->id)->update(['pdf_path' => $auditConflictPath]);
    clearFrozenInvoiceVat($auditConflict);

    Artisan::call('invoices:backfill-vat', ['--write' => true]);
    $secondOutput = Artisan::output();

    expect($auditConflict->fresh()->vat_mode)->toBeNull()
        ->and($secondOutput)->toContain($auditConflict->number)
        ->and($secondOutput)->toContain('Widerspruch');
});

it('leaves an invoice with a missing snapshot, no quote and no VAT audit history as NULL without guessing from current settings', function () {
    $contact = Contact::factory()->create();
    $missing = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [['title' => 'Abzüge', 'quantity' => 1, 'unit_price' => 15_000]],
        now()->addDays(14)->toDateString(),
    );
    DB::table('invoices')->where('id', $missing->id)->update(['pdf_path' => "invoices/{$missing->tenant_id}/missing.pdf"]);
    clearFrozenInvoiceVat($missing);

    StudioSettings::query()->update(['vat_mode' => 'small_business', 'vat_note' => 'Heutiger Hinweis']);
    StudioSettings::forgetCurrent();

    Artisan::call('invoices:backfill-vat', ['--write' => true]);
    $output = Artisan::output();

    expect($missing->fresh()->vat_mode)->toBeNull()
        ->and($missing->fresh()->vat_rate)->toBeNull()
        ->and($missing->fresh()->vat_note)->toBeNull()
        ->and($output)->toContain($missing->number)
        ->and($output)->toContain('fehlende Quelle');
});

it('distinguishes small_business from standard 0 % and leaves a 0 % installment snapshot without note or lines as NULL', function () {
    $contact = Contact::factory()->create();

    StudioSettings::query()->update(['vat_mode' => 'small_business', 'vat_rate' => 1900, 'vat_note' => null]);
    StudioSettings::forgetCurrent();
    $smallBiz = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [['title' => 'Shooting Kleinunternehmer', 'quantity' => 1, 'unit_price' => 25_000]],
        now()->addDays(14)->toDateString(),
    );
    freezeSnapshotOnDisk($smallBiz);
    clearFrozenInvoiceVat($smallBiz);

    StudioSettings::query()->update(['vat_mode' => 'standard', 'vat_rate' => 0, 'vat_note' => null]);
    StudioSettings::forgetCurrent();
    $standardZero = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [['title' => 'Steuerfreie Lieferung 0 %', 'quantity' => 1, 'unit_price' => 25_000]],
        now()->addDays(14)->toDateString(),
    );
    freezeSnapshotOnDisk($standardZero);
    clearFrozenInvoiceVat($standardZero);

    $project = bookedContactProject();
    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 30_000]);
    $rate = PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 30_000,
        'due_on' => now()->addDays(14)->toDateString(),
    ]);
    $ambiguousZero = app(IssueInvoice::class)($rate);
    freezeSnapshotOnDisk($ambiguousZero);
    clearFrozenInvoiceVat($ambiguousZero);

    StudioSettings::query()->update(['vat_mode' => 'standard', 'vat_rate' => 1900, 'vat_note' => 'Späterer Hinweis']);
    StudioSettings::forgetCurrent();

    Artisan::call('invoices:backfill-vat', ['--write' => true]);
    $output = Artisan::output();

    expect($smallBiz->fresh()->only(['vat_mode', 'vat_rate', 'vat_note']))->toBe([
        'vat_mode' => 'small_business',
        'vat_rate' => 0,
        'vat_note' => null,
    ])->and($standardZero->fresh()->only(['vat_mode', 'vat_rate', 'vat_note']))->toBe([
        'vat_mode' => 'standard',
        'vat_rate' => 0,
        'vat_note' => null,
    ])->and($ambiguousZero->fresh()->vat_mode)->toBeNull()
        ->and($output)->toContain($ambiguousZero->number)
        ->and($output)->toContain('small_business vs. standard 0 % mehrdeutig');
});

it('never overwrites already filled VAT columns on a second run', function () {
    $contact = Contact::factory()->create();
    $invoice = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [['title' => 'Hochzeitsalbum', 'quantity' => 1, 'unit_price' => 30_000]],
        now()->addDays(14)->toDateString(),
    );
    freezeSnapshotOnDisk($invoice);
    clearFrozenInvoiceVat($invoice);

    Artisan::call('invoices:backfill-vat', ['--write' => true]);

    expect($invoice->fresh()->only(['vat_mode', 'vat_rate', 'vat_note']))->toBe([
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
        'vat_note' => null,
    ]);

    Storage::disk('documents')->put(MergeDataSnapshot::pathFor($invoice->fresh()->pdf_path), json_encode([
        'invoice' => [
            'number' => $invoice->number,
            'vatRate' => '0 %',
            'vatNote' => 'Nachträglich manipulierter Hinweis',
            'vatLines' => [['rate' => '0 %', 'net' => '300,00 €', 'vat' => '0,00 €']],
            'lines' => [],
        ],
    ]));

    Artisan::call('invoices:backfill-vat', ['--write' => true]);
    $secondOutput = Artisan::output();

    expect($secondOutput)->toContain('0 aktualisiert')
        ->and($secondOutput)->toContain('1 bereits gefüllt')
        ->and($invoice->fresh()->only(['vat_mode', 'vat_rate', 'vat_note']))->toBe([
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
            'vat_note' => null,
        ]);
});

it('isolates two tenants strictly across settings, audit logs, snapshots and identical invoice numbers', function () {
    $tenantA = (string) config('tenancy.tenant_id');
    $tenantB = '00000000-0000-4000-8000-000000000002';

    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', 'Hinweis Mandant A', null);
    $contactA = Contact::factory()->create();
    $invoiceA = app(IssueInvoice::class)->positions(
        $contactA,
        null,
        [['title' => 'Auftrag A', 'quantity' => 1, 'unit_price' => 12_000]],
        now()->addDays(14)->toDateString(),
    );
    clearFrozenInvoiceVat($invoiceA);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);

    $crossPathInvoice = app(IssueInvoice::class)->positions(
        $contactA,
        null,
        [['title' => 'Pfadtest', 'quantity' => 1, 'unit_price' => 10_000]],
        now()->addDays(14)->toDateString(),
    );
    clearFrozenInvoiceVat($crossPathInvoice);

    $settingsB = StudioSettings::current()->replicate()->forceFill([
        'tenant_id' => $tenantB,
        'public_id' => Str::lower(Str::random(24)),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
        'vat_note' => null,
        'tax_number' => '99/888/77777',
    ]);
    $rangesA = NumberRange::withoutGlobalScopes()->where('tenant_id', $tenantA)->get();

    config(['tenancy.tenant_id' => $tenantB]);
    $settingsB->save();
    foreach ($rangesA as $range) {
        $range->replicate()->forceFill([
            'tenant_id' => $tenantB,
            'public_id' => Str::lower(Str::random(24)),
        ])->save();
    }
    StudioSettings::forgetCurrent();

    $contactB = Contact::factory()->create();
    $invoiceB = app(IssueInvoice::class)->positions(
        $contactB,
        null,
        [['title' => 'Auftrag B', 'quantity' => 1, 'unit_price' => 12_000]],
        now()->addDays(14)->toDateString(),
    );
    $pdfPathB = "invoices/{$tenantB}/{$invoiceB->public_id}.pdf";
    freezeSnapshotOnDisk($invoiceB);
    clearFrozenInvoiceVat($invoiceB);

    config(['tenancy.tenant_id' => $tenantA]);
    DB::table('invoices')->where('id', $crossPathInvoice->id)->update(['pdf_path' => $pdfPathB]);

    expect($invoiceB->number)->toBe($invoiceA->number);

    Artisan::call('invoices:backfill-vat', ['--write' => true]);
    $output = Artisan::output();

    expect(config('tenancy.tenant_id'))->toBe($tenantA)
        ->and(Invoice::withoutGlobalScopes()->findOrFail($invoiceA->id)->only(['vat_mode', 'vat_rate', 'vat_note']))->toBe([
            'vat_mode' => 'small_business',
            'vat_rate' => 0,
            'vat_note' => 'Hinweis Mandant A',
        ])->and(Invoice::withoutGlobalScopes()->findOrFail($invoiceB->id)->only(['vat_mode', 'vat_rate', 'vat_note']))->toBe([
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
            'vat_note' => null,
        ])->and(Invoice::withoutGlobalScopes()->findOrFail($crossPathInvoice->id)->vat_mode)->toBeNull()
        ->and($output)->toContain($crossPathInvoice->number)
        ->and($output)->toContain('anderem Mandanten');
});

it('handles mixed quote rates and never treats picked installment rates as studio default rate in snapshots', function () {
    $project = bookedContactProject();

    $mixedQuote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Draft]);
    $mixedQuote->items()->createMany([
        ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => null, 'sort_order' => 0],
        ['title' => 'Album', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700, 'sort_order' => 1],
    ]);
    $mixedQuote->recalculateTotal();
    $mixedQuote->refresh()->snapshotVat();
    $mixedQuote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()->subHour()])->save();

    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => $mixedQuote->fresh()->gross()]);
    $mixedFirst = PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 64_850,
        'due_on' => now()->addDays(14)->toDateString(),
        'quote_id' => $mixedQuote->id,
        'sort_order' => 0,
    ]);
    PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => $mixedQuote->fresh()->gross() - 64_850,
        'due_on' => now()->addDays(30)->toDateString(),
        'quote_id' => $mixedQuote->id,
        'sort_order' => 1,
    ]);

    $mixedCombined = app(IssueInvoice::class)->positions(
        $project->primaryContact(),
        $project,
        [
            ['title' => '1. Rate', 'installment' => $mixedFirst],
            ['title' => 'Bearbeitung', 'quantity' => 1, 'unit_price' => 10_000],
        ],
        now()->addDays(14)->toDateString(),
    );
    freezeSnapshotOnDisk($mixedCombined);
    clearFrozenInvoiceVat($mixedCombined);

    $sevenProject = ClientCase::factory()->booked()->create();
    $sevenProject->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    $sevenQuote = Quote::factory()->for($sevenProject, 'case')->create(['status' => QuoteStatus::Draft]);
    $sevenQuote->items()->create(['title' => 'Buch', 'quantity' => 1, 'unit_price' => 50_000, 'vat_rate' => 700, 'sort_order' => 0]);
    $sevenQuote->recalculateTotal();
    $sevenQuote->refresh()->snapshotVat();
    $sevenQuote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()->subHour()])->save();

    $sevenPlan = PaymentPlan::factory()->for($sevenProject, 'case')->create(['total' => 53_500]);
    $sevenRate = PaymentInstallment::factory()->for($sevenPlan, 'plan')->create([
        'amount' => 16_050,
        'due_on' => now()->addDays(14)->toDateString(),
        'quote_id' => null,
        'sort_order' => 0,
    ]);
    PaymentInstallment::factory()->for($sevenPlan, 'plan')->create([
        'amount' => 37_450,
        'due_on' => now()->addDays(30)->toDateString(),
        'quote_id' => null,
        'sort_order' => 1,
    ]);

    $sevenCombined = app(IssueInvoice::class)->positions(
        $sevenProject->primaryContact(),
        $sevenProject,
        [
            ['title' => '1. Rate', 'installment' => $sevenRate],
            ['title' => 'Zusatzbuch', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 700],
        ],
        now()->addDays(14)->toDateString(),
    );
    freezeSnapshotOnDisk($sevenCombined);
    clearFrozenInvoiceVat($sevenCombined);

    Artisan::call('invoices:backfill-vat', ['--write' => true]);

    expect($mixedCombined->fresh()->only(['vat_mode', 'vat_rate', 'vat_note']))->toBe([
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
        'vat_note' => null,
    ])->and($sevenCombined->fresh()->vat_mode)->toBeNull()
        ->and($sevenCombined->fresh()->vat_rate)->toBeNull();
});

it('reconciles single-7%-line quote installment snapshots and ignores quote vat on free-position invoices', function () {
    $sevenProject = bookedContactProject();
    $sevenQuote = Quote::factory()->for($sevenProject, 'case')->create(['status' => QuoteStatus::Draft]);
    $sevenQuote->items()->create(['title' => 'Album', 'quantity' => 1, 'unit_price' => 50_000, 'vat_rate' => 700, 'sort_order' => 0]);
    $sevenQuote->recalculateTotal();
    $sevenQuote->refresh()->snapshotVat();
    $sevenQuote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()->subHour()])->save();

    $plan = PaymentPlan::factory()->for($sevenProject, 'case')->create(['total' => 53_500]);
    $rate = PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 16_050,
        'due_on' => now()->addDays(14)->toDateString(),
        'quote_id' => $sevenQuote->id,
        'sort_order' => 0,
    ]);
    $pureRateInvoice = app(IssueInvoice::class)($rate);
    freezeSnapshotOnDisk($pureRateInvoice);
    clearFrozenInvoiceVat($pureRateInvoice);

    $switchedProject = ClientCase::factory()->booked()->create();
    $switchedProject->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    $smallBizQuote = Quote::factory()->for($switchedProject, 'case')->create([
        'status' => QuoteStatus::Accepted,
        'net' => 30_000,
        'total' => 30_000,
        'vat_mode' => 'small_business',
        'vat_rate' => 0,
        'vat_note' => '§ 19 UStG',
        'vat_amount' => 0,
        'accepted_at' => now()->subDay(),
    ]);
    $quoteItem = QuoteItem::factory()->for($smallBizQuote)->create(['title' => 'Shooting', 'quantity' => 1, 'unit_price' => 30_000]);

    $freeQuoteLinked = app(IssueInvoice::class)->positions(
        $switchedProject->primaryContact(),
        $switchedProject,
        [['title' => 'Shooting', 'quantity' => 1, 'unit_price' => 30_000, 'quote_item_id' => $quoteItem->id]],
        now()->addDays(14)->toDateString(),
    );
    freezeSnapshotOnDisk($freeQuoteLinked);
    clearFrozenInvoiceVat($freeQuoteLinked);

    Artisan::call('invoices:backfill-vat', ['--write' => true]);

    expect($pureRateInvoice->fresh()->only(['vat_mode', 'vat_rate', 'vat_note']))->toBe([
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
        'vat_note' => null,
    ])->and($freeQuoteLinked->fresh()->only(['vat_mode', 'vat_rate', 'vat_note']))->toBe([
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
        'vat_note' => null,
    ]);
});

it('leaves an invoice NULL when a studio_settings change happened in the exact same second without an issue audit row', function () {
    $this->travelTo('2026-08-20 12:00:00');
    $project = bookedContactProject();
    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 50_000]);
    $installment = PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 50_000,
        'due_on' => '2026-09-03',
    ]);

    $invoice = app(IssueInvoice::class)($installment);
    DB::table('audit_logs')->where('event', 'payments.invoice.issued')->delete();
    app(UpdateStudioSetting::class)('vat_rate', 700, null);
    clearFrozenInvoiceVat($invoice);

    Artisan::call('invoices:backfill-vat', ['--write' => true]);

    expect($invoice->fresh()->vat_mode)->toBeNull()
        ->and($invoice->fresh()->vat_rate)->toBeNull();
});

it('reports an invoice with filled vat_mode but unclear quote and missing tax_lines as unresolved instead of already filled', function () {
    $project = bookedContactProject();
    $quoteA = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Draft, 'number' => 'AN-A']);
    $quoteA->items()->create(['title' => 'A', 'quantity' => 1, 'unit_price' => 100_000, 'sort_order' => 0]);
    $quoteA->recalculateTotal();
    $quoteA->refresh()->snapshotVat();
    $quoteA->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 50_000]);
    $installment = PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 50_000,
        'due_on' => '2026-09-03',
        'quote_id' => null,
    ]);
    $invoice = app(IssueInvoice::class)($installment);
    DB::table('invoices')->where('id', $invoice->id)->update(['tax_lines' => null]);

    $quoteB = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Draft, 'number' => 'AN-B']);
    $quoteB->items()->create(['title' => 'B', 'quantity' => 1, 'unit_price' => 50_000, 'sort_order' => 0]);
    $quoteB->recalculateTotal();
    $quoteB->refresh()->snapshotVat();
    $quoteB->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()->addMinute()])->save();

    $this->artisan('invoices:backfill-vat')
        ->expectsOutputToContain('1 offen (NULL), 0 bereits gefüllt')
        ->assertSuccessful();
});

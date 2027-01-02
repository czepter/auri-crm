<?php

use App\Crm\Models\Contact;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\RecordInvoicePayment;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Enums\SettledVia;
use App\Payments\Support\InvoiceFigures;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);
});

it('formats rateLabel, API vatRate, discounted item total and CSV export for single-rate, mixed-rate and § 19 invoices', function () {
    $contact = Contact::factory()->create(['name' => 'Kunde Test']);

    // 1. Single-rate 19 % invoice with a line discount (verifies AURIC-556 Criterion 7 too).
    $single = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [[
            'title' => 'Reportage',
            'quantity' => 1,
            'unit_price' => 100_000,
            'discount_type' => 'percentage',
            'discount_value' => 1000,
            'vat_rate' => 1900,
        ]],
        '2026-09-01',
    )->fresh();

    // 2. Mixed-rate invoice (19 %: 1.000,00 € net / 190,00 € VAT; 7 %: 700,00 € net / 49,00 € VAT).
    $mixed = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [
            ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900],
            ['title' => 'Fotobuch', 'quantity' => 1, 'unit_price' => 70_000, 'vat_rate' => 700],
        ],
        '2026-09-01',
    )->fresh();

    // 3. § 19 small_business invoice.
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    app(UpdateStudioSetting::class)('vat_note', 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.', null);
    $smallBiz = app(IssueInvoice::class)->positions(
        $contact,
        null,
        [['title' => 'Shooting', 'quantity' => 1, 'unit_price' => 50_000]],
        '2026-09-01',
    )->fresh();
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);

    // InvoiceFigures::rateLabel() & InvoiceDetailData
    $singleDetail = InvoiceDetailData::fromModel($single);
    $mixedDetail = InvoiceDetailData::fromModel($mixed);
    $smallBizDetail = InvoiceDetailData::fromModel($smallBiz);

    expect(InvoiceFigures::forInvoice($single)->rateLabel())->toBe('19 %')
        ->and($singleDetail->vatRate)->toBe('19 %')
        ->and($singleDetail->items[0]['total'])->toBe(90_000)
        ->and(InvoiceFigures::forInvoice($mixed)->rateLabel())->toBe('19 % / 7 %')
        ->and($mixedDetail->vatRate)->toBe('19 % / 7 %')
        ->and($mixedDetail->taxLines)->toBe([
            ['rate' => 1900, 'net' => 100_000, 'vat' => 19_000],
            ['rate' => 700, 'net' => 70_000, 'vat' => 4_900],
        ])
        ->and(InvoiceFigures::forInvoice($smallBiz)->rateLabel())->toBe('0 %')
        ->and($smallBizDetail->vatRate)->toBe('0 %');

    // CSV export: 1 row per invoice, exact Steuersatz & Hinweis.
    $csv = $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get('/einstellungen/rechnungen/export?jahr=2026')
        ->assertOk()
        ->streamedContent();

    $rows = collect(explode("\n", trim(substr($csv, 3))))->skip(1)
        ->map(fn (string $line) => str_getcsv($line, ';', '"', '\\'));

    expect($rows)->toHaveCount(3);
    $byNumber = $rows->keyBy(0)->all();

    expect($byNumber[$single->number][5])->toBe('19 %')
        ->and($byNumber[$single->number][12])->toBe('')
        ->and($byNumber[$mixed->number][4])->toBe('1700,00')
        ->and($byNumber[$mixed->number][5])->toBe('19 % / 7 %')
        ->and($byNumber[$mixed->number][6])->toBe('239,00')
        ->and($byNumber[$mixed->number][7])->toBe('1939,00')
        ->and($byNumber[$mixed->number][12])->toBe('19 %: 1.000,00 € netto / 190,00 € USt; 7 %: 700,00 € netto / 49,00 € USt')
        ->and($byNumber[$smallBiz->number][5])->toBe('0 %')
        ->and($byNumber[$smallBiz->number][12])->toBe('');

    // API returns vatRate = "19 % / 7 %" and unchanged taxLines.
    $token = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
    useSurface(Surface::API);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson("/api/invoices/{$mixed->public_id}")
        ->assertOk()
        ->assertJsonPath('data.vatRate', '19 % / 7 %')
        ->assertJsonPath('data.taxLines', [
            ['rate' => 1900, 'net' => 100_000, 'vat' => 19_000],
            ['rate' => 700, 'net' => 70_000, 'vat' => 4_900],
        ]);
});

it('exports each credit note as its own row with the VAT per rate', function () {
    $invoice = app(IssueInvoice::class)->positions(
        Contact::factory()->create(),
        null,
        [
            ['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100_000, 'vat_rate' => 1900],
            ['title' => 'Fotobuch', 'quantity' => 1, 'unit_price' => 70_000, 'vat_rate' => 700],
        ],
        '2026-09-01',
    );
    app(RecordInvoicePayment::class)($invoice->fresh(), SettledVia::Transfer, '2026-08-20', 'ref');
    $note = app(IssueCreditNote::class)($invoice->fresh(), 193_900, 'Absage', staffMember());

    $csv = $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get('/einstellungen/rechnungen/export?jahr=2026')
        ->assertOk()
        ->streamedContent();
    $row = collect(explode("\n", trim(substr($csv, 3))))
        ->map(fn (string $line) => str_getcsv($line, ';', '"', '\\'))
        ->firstWhere(0, $note->number);

    expect($row)->not->toBeNull()
        ->and(array_slice($row, 4, 4))->toBe(['-1700,00', '19 % / 7 %', '-239,00', '-1939,00'])
        ->and($row[12])->toBe("Zu Rechnung {$invoice->number}; 19 %: -1.000,00 € netto / -190,00 € USt; 7 %: -700,00 € netto / -49,00 € USt")
        ->and($row[14])->toBe('-1939,00');
});

it('counts a deducted § 19 payment once in the net and gross columns', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    $deposit = app(IssueInvoice::class)($first);
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch('/einstellungen/ust', ['vat_mode' => 'standard', 'vat_rate' => 1900, 'vat_valid_from' => '2026-01-01']);
    $final = app(IssueInvoice::class)($second->fresh());

    $csv = $this->get('/einstellungen/rechnungen/export?jahr=2026')->assertOk()->streamedContent();
    $rows = collect(explode("\n", trim(substr($csv, 3))))->skip(1)
        ->map(fn (string $line) => str_getcsv($line, ';', '"', '\\'))->keyBy(0)->all();
    $column = fn (int $index) => round(array_sum(array_map(fn (array $row) => (float) str_replace(',', '.', $row[$index]), $rows)), 2);

    // Netto, Steuer, Brutto over both rows: the whole service, once.
    expect([$column(4), $column(6), $column(7)])->toBe([840.34, 159.66, 1000.0])
        ->and($rows[$final->number][13])->toBe('550,00')
        ->and($rows[$final->number][14])->toBe('450,00')
        ->and($rows[$deposit->number][7])->toBe('550,00');
});

it('breaks a Schlussrechnung with a deduction down to its own net and VAT', function () {
    app(UpdateStudioSetting::class)('vat_mode', 'small_business', null);
    [$first, $second] = taxedPlan(['standard' => 60_000, 'reduced' => 40_000], [90_000, 10_000]);
    app(IssueInvoice::class)($first);
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch('/einstellungen/ust', ['vat_mode' => 'standard', 'vat_rate' => 1900, 'vat_valid_from' => '2026-01-01']);
    $final = app(IssueInvoice::class)($second->fresh());

    $csv = $this->get('/einstellungen/rechnungen/export?jahr=2026')->assertOk()->streamedContent();
    $row = collect(explode("\n", trim(substr($csv, 3))))->map(fn (string $line) => str_getcsv($line, ';', '"', '\\'))
        ->firstWhere(0, $final->number);
    $cents = fn (string $value) => (int) str_replace([',', '.'], '', $value);
    preg_match_all('/(-?[\d.]+,\d\d) € netto \/ (-?[\d.]+,\d\d) € USt/', $row[12], $lines);

    expect($cents($row[4]) + $cents($row[6]))->toBe($cents($row[7]))
        ->and($row[14])->toBe($row[7])
        ->and(array_sum(array_map($cents, $lines[1])))->toBe($cents($row[4]))
        ->and(array_sum(array_map($cents, $lines[2])))->toBe($cents($row[6]));
});

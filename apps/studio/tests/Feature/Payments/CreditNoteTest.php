<?php

use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Numbering\Enums\DocumentType;
use App\Numbering\Models\NumberCounter;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\CreditNote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\GotenbergClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Stripe\ApiRequestor;
use Stripe\Exception\CardException;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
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

    $installment = creditableInstallment(SettledVia::Stripe, 'pi_test_456');

    $fake = new FakeStripeHttpClient([[
        'status' => 200,
        'body' => ['id' => 're_test_789', 'object' => 'refund', 'amount' => 50_000, 'status' => 'succeeded'],
    ]]);
    ApiRequestor::setHttpClient($fake);

    $note = app(IssueCreditNote::class)($installment->invoice, 50_000, 'Teilleistung entfallen');

    expect($note->fresh()->stripe_refund_id)->toBe('re_test_789')
        ->and($fake->requests)->toHaveCount(1)
        ->and($fake->requests[0]['params'])->toBe(['payment_intent' => 'pi_test_456', 'amount' => 50_000])
        ->and($fake->requests[0]['headers'])->toContain("Idempotency-Key: credit-note:{$installment->invoice->public_id}:0:50000");
});

it('reuses the deterministic Stripe idempotency key on retry after a database failure and holds no DB transaction during HTTP', function () {
    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
    ]);

    $installment = creditableInstallment(SettledVia::Stripe, 'pi_test_456');
    $outerLevel = DB::transactionLevel();
    $levelsDuringHttp = [];

    $fake = new class($levelsDuringHttp) extends FakeStripeHttpClient
    {
        public function __construct(private array &$levels)
        {
            parent::__construct([
                ['status' => 200, 'body' => ['id' => 're_test_789', 'object' => 'refund', 'amount' => 50_000, 'status' => 'succeeded']],
                ['status' => 200, 'body' => ['id' => 're_test_789', 'object' => 'refund', 'amount' => 50_000, 'status' => 'succeeded']],
            ]);
        }

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): array
        {
            $this->levels[] = DB::transactionLevel();

            return parent::request($method, $absUrl, $headers, $params, $hasFile, $apiMode, $maxNetworkRetries);
        }
    };
    ApiRequestor::setHttpClient($fake);

    CreditNote::creating(function () {
        static $failOnce = true;
        if ($failOnce) {
            $failOnce = false;
            throw new RuntimeException('db lost');
        }
    });

    expect(fn () => app(IssueCreditNote::class)($installment->invoice, 50_000, 'Teilleistung entfallen'))
        ->toThrow(RuntimeException::class, 'db lost');
    expect(CreditNote::count())->toBe(0);

    $note = app(IssueCreditNote::class)($installment->fresh()->invoice, 50_000, 'Teilleistung entfallen');

    $expectedKey = "Idempotency-Key: credit-note:{$installment->invoice->public_id}:0:50000";
    expect($note->stripe_refund_id)->toBe('re_test_789')
        ->and($levelsDuringHttp)->toBe([$outerLevel, $outerLevel])
        ->and($fake->requests)->toHaveCount(2)
        ->and($fake->requests[0]['headers'])->toContain($expectedKey)
        ->and($fake->requests[1]['headers'])->toContain($expectedKey);
});

it('writes no credit note when the Stripe refund fails', function () {
    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_abc123',
    ]);

    $installment = creditableInstallment(SettledVia::Stripe, 'pi_test_456');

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

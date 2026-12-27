<?php

use App\Documents\Support\DocumentMergeData;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Numbering\Models\NumberCounter;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\UpdatePaymentPlan;
use App\Payments\Enums\CancellationKind;
use App\Payments\Models\Invoice;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

// AURIC-444: die Schlussrechnung erst nach allen anderen Raten ihres Angebots.

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('vat_mode', 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', 1900, null);

    $this->project = bookedContactProject();
    Quote::factory()->create(['case_id' => $this->project->id, 'status' => QuoteStatus::Accepted, 'accepted_at' => now(), ...Quote::computeVat(100_000)]);
    $plan = app(CreatePaymentPlan::class)($this->project, 119_000, ['2026-09-01', '2026-10-01', '2026-11-01']);
    $this->rates = $plan->installments()->orderBy('sort_order')->get()->all();

    foreach ([35_700, 47_600, 35_700] as $index => $amount) {
        $this->rates[$index]->update(['amount' => $amount]);
    }
});

function auric444cRefusal(): string
{
    return 'Die Schlussrechnung geht erst, wenn alle anderen Raten dieses Angebots berechnet sind. Noch offen: '
        .'Anzahlung über '.DocumentMergeData::money(35_700).', 2. Rate über '.DocumentMergeData::money(47_600)
        .'. Stell sie zuerst oder nimm sie mit auf diese Rechnung.';
}

it('refuses the final rate while others are open in the studio', function () {
    $last = $this->rates[2];
    $counter = NumberCounter::query()->pluck('counter', 'id')->all();
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');

    $this->postJson("/raten/{$last->public_id}/rechnung")
        ->assertStatus(422)
        ->assertJsonPath('errors.items.0', auric444cRefusal());

    $this->postJson('/rechnungen', [
        'case_id' => $this->project->public_id,
        'contact_id' => $this->project->primaryContact()->public_id,
        'items' => [['title' => 'Rest', 'installment_id' => $last->public_id]],
    ])->assertStatus(422)->assertJsonPath('errors.items.0', auric444cRefusal());

    expect(Invoice::count())->toBe(0)
        ->and(NumberCounter::query()->pluck('counter', 'id')->all())->toBe($counter);
});

it('refuses the final rate while others are open over the API', function () {
    useSurface(Surface::API);
    $counter = NumberCounter::query()->pluck('counter', 'id')->all();

    $this->withHeader('Authorization', 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create()))
        ->withHeader('Idempotency-Key', 'auric444c')
        ->postJson('/api/invoices', [
            'case_id' => $this->project->public_id,
            'contact_id' => $this->project->primaryContact()->public_id,
            'items' => [['title' => 'Rest', 'installment_id' => $this->rates[2]->public_id]],
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.items.0', auric444cRefusal());

    expect(Invoice::count())->toBe(0)
        ->and(NumberCounter::query()->pluck('counter', 'id')->all())->toBe($counter);
});

it('issues the final rate once the others are billed', function () {
    [$first, $second, $last] = $this->rates;
    app(IssueInvoice::class)($first);
    app(IssueInvoice::class)($second);

    expect(app(IssueInvoice::class)($last->fresh())->fresh()->was_final)->toBeTrue();
});

it('issues the final rate with the open ones on the same invoice', function () {
    [$first, $second, $last] = $this->rates;
    app(IssueInvoice::class)($first);

    expect(app(IssueInvoice::class)(collect([$second, $last]))->fresh()->was_final)->toBeTrue();
});

it('lets a cancelled rate pass', function () {
    [$first, $second, $last] = $this->rates;
    app(CancelInvoice::class)(app(IssueInvoice::class)($first), CancellationKind::Void, 'Leistung entfallen');
    app(IssueInvoice::class)($second->fresh());

    expect(app(IssueInvoice::class)($last->fresh())->fresh()->was_final)->toBeTrue();
});

it('issues the final rate after the open one was removed from the plan', function () {
    [$first, , $last] = $this->rates;
    app(IssueInvoice::class)($first);
    app(UpdatePaymentPlan::class)($this->project->paymentPlan()->first(), 119_000, [
        ['public_id' => $first->public_id, 'amount' => 35_700, 'due_on' => '2026-09-01'],
        ['public_id' => $last->public_id, 'amount' => 83_300, 'due_on' => '2026-11-01'],
    ]);

    expect(app(IssueInvoice::class)($last->fresh())->fresh()->was_final)->toBeTrue();
});

it('ignores open rates of another quote', function () {
    [$first, $second, $last] = $this->rates;
    $other = Quote::factory()->create(['case_id' => $this->project->id, 'status' => QuoteStatus::Accepted, 'accepted_at' => now()->subDay(), ...Quote::computeVat(0)]);
    $second->update(['quote_id' => $other->id]);
    app(IssueInvoice::class)($first);

    expect(app(IssueInvoice::class)($last->fresh())->fresh()->was_final)->toBeTrue();
});

it('refuses the final rate in the issue itself', function () {
    expect(fn () => app(IssueInvoice::class)($this->rates[2]))->toThrow(ValidationException::class);
});

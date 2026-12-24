<?php

use App\Crm\Models\ClientCase;
use App\Enums\StaffRole;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(fn () => Storage::fake('documents'));

function stagedQuote(ClientCase $project, bool $withStages = true): Quote
{
    $quote = Quote::factory()->for($project, 'case')->create([
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'net' => 100_000,
        ...Quote::computeVat(100_000),
    ]);

    if ($withStages) {
        $quote->paymentStages()->create(['percent' => 30, 'label' => 'Anzahlung', 'sort_order' => 0]);
        $quote->paymentStages()->create(['percent' => 70, 'label' => 'Restzahlung', 'sort_order' => 1]);
    }

    return $quote;
}

function planFromQuote(ClientCase $project, StaffRole $role = StaffRole::Admin)
{
    return test()->actingAs(staffMember($role), 'staff')
        ->from("/auftraege/{$project->public_id}")
        ->post("/auftraege/{$project->public_id}/zahlungsplan/aus-angebot");
}

it('offers the button only on a booked project without a plan', function (string $case, bool $offered) {
    $project = match ($case) {
        'booked' => bookedContactProject(),
        'unbooked' => ClientCase::factory()->create(),
        'has plan' => tap(bookedContactProject(), fn ($project) => PaymentPlan::create(['case_id' => $project->id, 'total' => 0])),
    };

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get("/auftraege/{$project->public_id}")
        ->assertInertia(fn ($page) => $page->where('header.canCreatePaymentPlan', $offered));
})->with([
    ['booked', true],
    ['unbooked', false],
    ['has plan', false],
]);

it('creates the plan from the accepted quote and issues no invoice', function () {
    $project = bookedContactProject();
    $quote = stagedQuote($project);

    planFromQuote($project)->assertRedirect("/auftraege/{$project->public_id}")->assertSessionHasNoErrors();

    $rows = $project->fresh()->paymentPlan->installments()->orderBy('sort_order')->get();

    expect($project->paymentPlan->total)->toBe($quote->gross())
        ->and($rows->pluck('title')->all())->toBe(['Anzahlung', 'Restzahlung'])
        ->and($rows->pluck('invoice_id')->filter()->all())->toBe([])
        ->and($rows->every(fn ($row) => $row->status === PaymentInstallmentStatus::Scheduled))->toBeTrue()
        ->and(Invoice::count())->toBe(0);
});

it('answers with a hint instead of a plan when no accepted quote carries stages', function (string $case) {
    $project = bookedContactProject();

    if ($case === 'no stages') {
        stagedQuote($project, withStages: false);
    }

    planFromQuote($project)->assertRedirect()->assertSessionHasErrors(['paymentPlan' => 'Kein angenommenes Angebot mit Raten']);

    expect($project->paymentPlan()->exists())->toBeFalse();
})->with(['no quote', 'no stages']);

it('creates one plan however often it is asked', function () {
    $project = bookedContactProject();
    stagedQuote($project);

    planFromQuote($project)->assertSessionHasNoErrors();
    planFromQuote($project)->assertRedirect()->assertSessionHasNoErrors();

    expect(PaymentPlan::where('case_id', $project->id)->count())->toBe(1)
        ->and($project->fresh()->paymentPlan->installments()->count())->toBe(2);
});

it('answers 404 for an unbooked project', function () {
    $project = ClientCase::factory()->create();
    stagedQuote($project);

    planFromQuote($project)->assertNotFound();

    expect($project->paymentPlan()->exists())->toBeFalse();
});

it('refuses a role without ManageContracts', function (StaffRole $role, int $status) {
    $project = bookedContactProject();
    stagedQuote($project);

    planFromQuote($project, $role)->assertStatus($status);
})->with([
    [StaffRole::Admin, 302],
    [StaffRole::Manager, 302],
    [StaffRole::Contributor, 403],
    [StaffRole::Reader, 403],
]);

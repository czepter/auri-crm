<?php

use App\Enums\StaffRole;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Enums\CancellationKind;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

it('names the Schlussrechnung an Anzahlung stands on, until that one is cancelled', function (string $vatMode) {
    app(UpdateStudioSetting::class)('vat_mode', $vatMode, null);
    [$first, $second] = taxedPlan(['standard' => 100_000], [55_000, 45_000]);
    $deposit = app(IssueInvoice::class)($first);
    $final = app(IssueInvoice::class)($second->fresh());
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');

    $named = fn (string $id, ?string $number) => $this->get("/rechnungen/{$id}")
        ->assertInertia(fn (Assert $page) => $page->where('invoice.row.finalInvoiceNumber', $number));

    $named($deposit->public_id, $final->number);
    $named($final->public_id, null);

    app(CancelInvoice::class)($final->fresh(), CancellationKind::Correction, 'x');

    $named($deposit->public_id, null);
})->with(['standard', 'small_business']);

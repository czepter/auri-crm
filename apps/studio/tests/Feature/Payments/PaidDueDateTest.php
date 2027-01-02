<?php

use App\Enums\StaffRole;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

it('keeps the due date of a paid invoice', function () {
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    [$rate] = taxedPlan(['standard' => 100_000], [100_000]);
    $invoice = app(IssueInvoice::class)($rate);
    $due = $invoice->fresh()->dueOn()->format('Y-m-d');
    $rate->fresh()->forceFill(['status' => PaymentInstallmentStatus::Paid, 'paid_on' => today()])->save();
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');

    $this->get('/rechnungen')->assertInertia(fn (Assert $page) => $page
        ->where('invoices.0.status', 'paid')
        ->where('invoices.0.paidDueOn', $due));
});

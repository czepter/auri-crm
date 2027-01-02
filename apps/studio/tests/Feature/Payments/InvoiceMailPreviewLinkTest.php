<?php

use App\Enums\StaffRole;
use App\Payments\Actions\IssueInvoice;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

it('previews the button the mail has, also for a hidden project', function () {
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    [$rate] = taxedPlan(['standard' => 100_000], [100_000]);
    $invoice = app(IssueInvoice::class)($rate);
    $invoice->case->update(['portal_visible' => false]);
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');

    $this->get("/rechnungen/{$invoice->public_id}/versenden")->assertInertia(fn (Assert $page) => $page
        ->where('mailHtml', fn (string $html) => str_contains($html, 'Rechnung ansehen')));
});

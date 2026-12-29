<?php

use App\Models\AuditLog;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null));

it('takes a recorded payment back and leaves an audit entry', function () {
    $installment = creditableInstallment();

    $this->actingAs(staffMember(), 'staff')->delete("/raten/{$installment->public_id}/bezahlt")->assertRedirect();

    $fresh = $installment->fresh();
    expect($fresh->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and($fresh->paid_amount)->toBe(0)
        ->and($fresh->paid_on)->toBeNull()
        ->and($fresh->settled_via)->toBeNull();

    $log = AuditLog::where('event', 'payment_installment.payment_undone')->where('subject', $installment->public_id)->sole();
    expect($log->context['method'])->toBe('transfer');
});

it('refuses a Stripe checkout payment', function () {
    $installment = creditableInstallment(SettledVia::Stripe, 'pi_test_undo', 'cs_test_undo');

    $this->actingAs(staffMember(), 'staff')->delete("/raten/{$installment->public_id}/bezahlt")->assertSessionHasErrors('installment');

    expect($installment->fresh()->status)->toBe(PaymentInstallmentStatus::Paid);
});

it('refuses a payment that has a Gutschrift', function () {
    $installment = creditableInstallment();
    app(IssueCreditNote::class)($installment->invoice, 10_000, 'Rückerstattung');

    $this->actingAs(staffMember(), 'staff')->delete("/raten/{$installment->public_id}/bezahlt")->assertSessionHasErrors('installment');

    expect($installment->fresh()->status)->toBe(PaymentInstallmentStatus::Paid);
});

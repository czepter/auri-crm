<?php

namespace App\Crm\Http\Controllers;

use App\Crm\Actions\IssueVoucher;
use App\Crm\Models\ClientCase;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** AURIC-203: the one voucher a case sells, and its redemption. */
class VoucherController extends Controller
{
    public function store(Request $request, ClientCase $case, IssueVoucher $issue): RedirectResponse
    {
        $this->authorize('manageMessages', $case);
        abort_if($case->voucher()->exists(), 409);

        $data = $request->validate([
            'code' => ['required', 'string', 'max:64', Rule::unique('vouchers', 'code')->where('tenant_id', config('tenancy.tenant_id'))],
            'value_cents' => ['required', 'integer', 'min:1'],
            'recipient_name' => ['required', 'string', 'max:255'],
            'recipient_email' => ['required', 'email', 'max:255'],
            'issued_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expires_on' => ['required', 'date_format:Y-m-d', 'after:issued_on'],
        ]);

        $issue($case, $data);

        return back();
    }

    public function redeem(ClientCase $case): RedirectResponse
    {
        $this->authorize('manageMessages', $case);

        $case->voucher()->whereNull('redeemed_at')->firstOrFail()->update(['redeemed_at' => now()]);

        return back();
    }
}

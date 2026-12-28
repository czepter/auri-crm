<?php

namespace App\Crm\Http\Controllers;

use App\Crm\Actions\IssueVoucher;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Voucher;
use App\Http\Controllers\Controller;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** AURIC-203: the one voucher a case sells, its corrections and its redemption. */
class VoucherController extends Controller
{
    public function store(Request $request, ClientCase $case, IssueVoucher $issue): RedirectResponse
    {
        $this->authorize('manageMessages', $case);
        abort_if($case->voucher()->exists(), 409);

        $issue($case, $this->validated($request, null));
        AuditLogger::record('voucher.issued', $request->user(), projectId: $case->id);

        return back();
    }

    public function update(Request $request, ClientCase $case, IssueVoucher $issue): RedirectResponse
    {
        $this->authorize('manageMessages', $case);
        $voucher = $case->voucher()->firstOrFail();

        $issue($case, $this->validated($request, $voucher));
        AuditLogger::record('voucher.updated', $request->user(), projectId: $case->id);

        return back();
    }

    public function destroy(Request $request, ClientCase $case): RedirectResponse
    {
        $this->authorize('manageMessages', $case);
        $voucher = $case->voucher()->firstOrFail();

        DB::transaction(function () use ($request, $case, $voucher) {
            IssueVoucher::detachRecipient($case, $voucher);
            $voucher->delete();
            AuditLogger::record('voucher.deleted', $request->user(), projectId: $case->id);
        });

        return back();
    }

    /** @return array{code: string, value_cents: int, recipient_name: string, recipient_email: string, issued_on: string, expires_on: string} */
    private function validated(Request $request, ?Voucher $voucher): array
    {
        return $request->validate([
            'code' => ['required', 'string', 'max:64', Rule::unique('vouchers', 'code')->where('tenant_id', config('tenancy.tenant_id'))->ignore($voucher?->id)],
            'value_cents' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'recipient_name' => ['required', 'string', 'max:255'],
            'recipient_email' => ['required', 'email', 'max:255'],
            'issued_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expires_on' => ['required', 'date_format:Y-m-d', 'after:issued_on'],
        ]);
    }

    public function redeem(Request $request, ClientCase $case): RedirectResponse
    {
        $this->authorize('manageMessages', $case);

        $case->voucher()->whereNull('redeemed_at')->firstOrFail()->update(['redeemed_at' => now()]);
        AuditLogger::record('voucher.redeemed', $request->user(), projectId: $case->id);

        return back();
    }
}

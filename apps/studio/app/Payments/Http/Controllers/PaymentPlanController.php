<?php

namespace App\Payments\Http\Controllers;

use App\Crm\Models\ClientCase;
use App\Documents\Support\DocumentMergeData;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Payments\Actions\AddQuoteInstallments;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\CreatePaymentPlanFromQuote;
use App\Payments\Actions\SettlePaymentPlan;
use App\Payments\Actions\UpdatePaymentPlan;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class PaymentPlanController extends Controller
{
    public function store(Request $request, ClientCase $case, CreatePaymentPlan $create): RedirectResponse
    {
        $this->authorize('managePaymentPlan', $case);

        // "An unbooked project has no plan" (M-03).
        abort_unless($case->isBooked(), 404);

        $validated = $request->validate([
            'total' => ['required', 'integer', 'min:0'],
            'installments' => ['required', 'array', 'min:1'],
            'installments.*.due_on' => ['required', 'date'],
        ]);

        $create($case, $validated['total'], collect($validated['installments'])->pluck('due_on')->all());

        return back();
    }

    /**
     * AURIC-90: the plan booking would have made, for a project booked before
     * its quote carried stages. Like booking, it issues no invoice.
     */
    public function fromQuote(ClientCase $case, CreatePaymentPlanFromQuote $create): RedirectResponse
    {
        $this->authorize('managePaymentPlan', $case);

        abort_unless($case->isBooked(), 404);

        if ($create($case) === null && ! $case->paymentPlan()->exists()) {
            return back()->withErrors(['paymentPlan' => __('payments.noQuoteStages')]);
        }

        return back();
    }

    public function addRates(ClientCase $case, Quote $quote, AddQuoteInstallments $add): RedirectResponse
    {
        $this->authorize('managePaymentPlan', $case);

        abort_unless($quote->case_id === $case->id, 404);

        $add($case, $quote, auth('staff')->user());

        return back();
    }

    /** „Nicht nötig“ for one quote, or without one for every accepted quote of the project. */
    public function waive(ClientCase $case, ?Quote $quote = null): RedirectResponse
    {
        $this->authorize('managePaymentPlan', $case);

        abort_unless($quote === null || $quote->case_id === $case->id, 404);

        $case->quotes()->own()->where('status', QuoteStatus::Accepted)
            ->when($quote, fn ($query) => $query->whereKey($quote->id))
            ->get()
            ->each->update(['payments_waived_at' => now()]);

        return back();
    }

    public function update(Request $request, PaymentPlan $paymentPlan, UpdatePaymentPlan $update): RedirectResponse
    {
        $this->authorize('managePaymentPlan', $paymentPlan->case);

        $validator = Validator::make($request->all(), [
            'total' => ['required', 'integer', 'min:0'],
            'installments' => ['required', 'array', 'min:1'],
            // Absent for a row the form has just added; names the row to
            // update in place for every row that already exists (#407).
            'installments.*.public_id' => ['nullable', 'string'],
            'installments.*.due_on' => ['required', 'date'],
            'installments.*.amount' => ['required', 'integer', 'min:0'],
            // An issued row keeps the status it has, so the form has none to
            // send for it; 'invoiced' is never a submission, only an issue.
            'installments.*.status' => ['nullable', 'in:scheduled,paid'],
            'installments.*.paid_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.now(StudioSettings::current()->localTimezone())->toDateString()],
        ]);

        // A friendly 422 rather than the database's own QueryException — the
        // constraint trigger (2026_08_09_002500) is the backstop this leans
        // on, not the only line of defence, the same two-layer shape
        // DiscountCalculator's capping backs up quotes_net_check. Issued rows
        // count with their stored amount: that is the figure the update keeps.
        $validator->after(function ($validator) use ($request, $paymentPlan) {
            $total = (int) $request->input('total');
            // A cancelled row stays in the payload, or UpdatePaymentPlan would try to delete it, but
            // counts zero — the sum trigger excludes it since 2026_09_14_000200.
            $issued = $paymentPlan->installments()->whereNotNull('invoice_id')->get()
                ->mapWithKeys(fn ($row) => [$row->public_id => $row->isCancelled() ? 0 : $row->amount]);
            $sum = collect($request->input('installments', []))
                ->sum(fn ($item) => (int) ($issued[$item['public_id'] ?? ''] ?? $item['amount'] ?? 0));

            if ($sum !== $total) {
                $validator->errors()->add('installments', __('payments.sumDiffers', [
                    'sum' => DocumentMergeData::money($sum),
                    'total' => DocumentMergeData::money($total),
                ]));
            }

            // A new tick names the day the money arrived.
            $ticked = $paymentPlan->installments()->where('status', PaymentInstallmentStatus::Paid)->pluck('public_id');

            foreach ($request->input('installments', []) as $index => $item) {
                if (($item['status'] ?? null) === 'paid' && blank($item['paid_on'] ?? null) && ! $ticked->contains($item['public_id'] ?? null)) {
                    $validator->errors()->add("installments.{$index}.paid_on", __('validation.required', ['attribute' => __('payments.paidOn')]));
                }
            }
        });

        $validated = $validator->validate();

        $update($paymentPlan, $validated['total'], $validated['installments']);

        return back();
    }

    /**
     * #418: the whole plan closed in one call, with one decision per rate
     * that already has money on it. See SettlePaymentPlan for what each
     * state becomes.
     */
    public function settle(Request $request, PaymentPlan $paymentPlan, SettlePaymentPlan $settle): RedirectResponse
    {
        $this->authorize('managePaymentPlan', $paymentPlan->case);

        $validated = $request->validate([
            'decisions' => ['nullable', 'array'],
            'decisions.*.action' => ['required', 'in:keep,credit'],
            'decisions.*.amount' => ['nullable', 'integer', 'min:1'],
        ]);

        $settle($paymentPlan, $validated['decisions'] ?? [], auth('staff')->user());

        return redirect("/auftraege/{$paymentPlan->case->public_id}");
    }
}

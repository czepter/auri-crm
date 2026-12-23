<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Models\AuditLog;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\InvoiceDraft;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Support\AuditLogger;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Takes a studio acceptance back while nothing has been built on it: the quote
 * is sent again and the plan the booking made goes. The booking stays.
 */
class RevokeStudioAcceptance
{
    public function __invoke(Quote $quote): void
    {
        DB::transaction(function () use ($quote) {
            ClientCase::query()->whereKey($quote->case_id)->lockForUpdate()->first();
            $quote = Quote::query()->lockForUpdate()->findOrFail($quote->id);

            if ($quote->status === QuoteStatus::Sent) {
                return;
            }

            $this->refuseIf($quote->status !== QuoteStatus::Accepted, 'notAccepted');

            $acceptance = $quote->acceptances()->latest('id')->first();
            $this->refuseIf($acceptance?->via !== 'staff', 'byClient');

            $before = AuditLog::query()->where('event', 'quote.accepted')->where('subject', $quote->public_id)->latest('id')->first()?->context['before'] ?? null;
            $this->refuseIf($before === null, 'noSnapshot');

            $case = $quote->case;
            $plan = $case->paymentPlan()->lockForUpdate()->first();
            $installments = $plan?->installments()->lockForUpdate()->get() ?? collect();

            $this->refuseIf(InvoiceDraft::query()->where('case_id', $case->id)->exists(), 'draft');
            $this->refuseIf(
                $installments->contains(fn (PaymentInstallment $rate) => $rate->isInvoiced())
                    || $case->invoices()->whereNull('imported_at')->where('created_at', '>=', $acceptance->created_at)->exists(),
                'invoiced',
            );

            if ($plan !== null) {
                $this->removePlan($quote, $plan, $installments);
            }

            $quote->revokingAcceptance = true;
            $quote->update([
                'status' => QuoteStatus::Sent,
                'accepted_at' => null,
                'accepted_ip' => null,
                'accepted_by_contact_id' => null,
                ...Arr::only($before, AcceptQuote::CONFIGURED),
            ]);
            $quote->revokingAcceptance = false;

            foreach ($before['selected'] as $itemId => $selected) {
                QuoteItem::query()->where('quote_id', $quote->id)->where('public_id', $itemId)->update(['selected' => $selected]);
            }

            AuditLogger::record(
                event: 'quote.acceptance_revoked',
                actor: auth('staff')->user(),
                context: ['project' => $case->public_id, 'number' => $quote->number],
                subject: $quote->public_id,
                projectId: $case->id,
            );
        });
    }

    /** @param  Collection<int, PaymentInstallment>  $installments */
    private function removePlan(Quote $quote, PaymentPlan $plan, Collection $installments): void
    {
        $this->refuseIf(
            $plan->settled_at !== null || $installments->contains(fn (PaymentInstallment $rate) => $rate->status === PaymentInstallmentStatus::Paid
                || $rate->paid_amount > 0 || $rate->settled_via !== null || $rate->paid_on !== null),
            'paid',
        );

        $trail = AuditLog::query()->where('subject', $plan->public_id)->get();

        $this->refuseIf(
            ! $trail->contains(fn (AuditLog $log) => $log->event === 'payment_plan.created' && ($log->context['booking_quote'] ?? null) === $quote->public_id),
            'planForeign',
        );
        $this->refuseIf(
            $trail->contains('event', 'payment_plan.updated')
                || $installments->push($plan)->contains(fn ($row) => $row->updated_at->ne($row->created_at) || $row->cancelled_at !== null),
            'planChanged',
        );

        $plan->installments()->delete();
        $plan->delete();

        AuditLogger::record(
            event: 'payment_plan.deleted',
            actor: auth('staff')->user(),
            context: ['total' => $plan->total],
            subject: $plan->public_id,
            projectId: $plan->case_id,
        );
    }

    private function refuseIf(bool $refused, string $reason): void
    {
        if ($refused) {
            throw ValidationException::withMessages(['quote' => __("quotes.revoke.{$reason}")]);
        }
    }
}

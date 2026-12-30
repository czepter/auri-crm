<?php

namespace App\Payments\Actions;

use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\ClientCase;
use App\Documents\Support\DocumentMergeData;
use App\Enums\WorkflowEventType;
use App\Models\StudioSettings;
use App\Models\User;
use App\Models\WorkflowEvent;
use App\Notifications\NotificationService;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Events\InstallmentPaid;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Notifications\PaymentThankYouMail;
use App\Payments\Support\InvoiceMailRecipient;
use App\Payments\Support\InvoicePaymentRule;
use App\Portal\Support\PortalSettings;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordInvoicePayment
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly IssueClientDeepLink $issueLink,
        private readonly PortalSettings $portalSettings,
    ) {}

    public function __invoke(
        Invoice $invoice,
        SettledVia $method,
        string $paidOn,
        ?string $reference,
        ?User $actor = null,
        ?int $amount = null,
        ?int $expectedRemaining = null,
        bool $sendThanks = false,
    ): Invoice {
        $result = DB::transaction(function () use ($invoice, $method, $paidOn, $reference, $actor, $amount, $expectedRemaining) {
            if ($invoice->case_id !== null) {
                ClientCase::query()->whereKey($invoice->case_id)->lockForUpdate()->first();
            }

            $lockedInvoice = Invoice::query()
                ->with(['items', 'creditNotes'])
                ->lockForUpdate()
                ->findOrFail($invoice->id);

            if ($lockedInvoice->isCancelled()) {
                throw ValidationException::withMessages(['installment' => __('payments.cancelledNotPayable')]);
            }

            $installments = PaymentInstallment::query()
                ->where('invoice_id', $lockedInvoice->id)
                ->orderBy('due_on')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->lockForUpdate()
                ->with(['plan.case', 'stripeCheckoutSettlements', 'stripeCheckoutSessions'])
                ->get();

            $installments->each->setRelation('invoice', $lockedInvoice);
            $lockedInvoice->setRelation('installments', $installments);

            if ($method === SettledVia::Stripe) {
                throw ValidationException::withMessages(['method' => __('payments.stripeManualNotAllowed')]);
            }

            if ($installments->contains(fn (PaymentInstallment $row) => $row->isStripeCheckoutSettled() || $row->settled_via === SettledVia::Stripe)) {
                throw ValidationException::withMessages(['installment' => __('payments.manualBlockedByStripe')]);
            }

            $open = $installments
                ->filter(fn (PaymentInstallment $row) => in_array($row->status, PaymentInstallmentStatus::open(), true) && ! $row->isCancelled() && $row->remaining() > 0)
                ->values();

            $totalOpen = (int) $open->sum(fn (PaymentInstallment $row) => $row->remaining());

            if ($expectedRemaining !== null && $totalOpen !== $expectedRemaining) {
                throw ValidationException::withMessages([
                    'amount' => __('payments.paymentChangedWithOpen', ['open' => DocumentMergeData::money($totalOpen)]),
                ]);
            }

            if ($open->isEmpty() || $totalOpen <= 0) {
                throw ValidationException::withMessages([
                    'amount' => __('payments.paymentChangedWithOpen', ['open' => DocumentMergeData::money(0)]),
                ]);
            }

            if (trim($paidOn) === '') {
                throw ValidationException::withMessages(['paid_on' => __('validation.required', ['attribute' => __('payments.paidOn')])]);
            }

            $booked = $amount ?? $totalOpen;

            if ($booked < 1) {
                throw ValidationException::withMessages(['amount' => __('payments.paidAmountRequired')]);
            }

            if ($booked > $totalOpen) {
                throw ValidationException::withMessages([
                    'amount' => __('payments.amountExceedsRemaining', ['open' => DocumentMergeData::money($totalOpen)]),
                ]);
            }

            InvoicePaymentRule::expireOpenStripeSessions($open->first());

            $left = $booked;
            $settledIds = [];

            foreach ($open as $rate) {
                if ($left <= 0) {
                    break;
                }

                $slice = min($left, $rate->remaining());
                $paidAmount = (int) $rate->paid_amount + $slice;
                $credited = $rate->attributedCreditedAmount();
                $status = ($paidAmount + $credited) >= (int) $rate->amount
                    ? PaymentInstallmentStatus::Paid
                    : PaymentInstallmentStatus::Partial;

                $rate->update([
                    'status' => $status,
                    'settled_via' => $method,
                    'paid_on' => $paidOn,
                    'payment_reference' => filled($reference) ? $reference : $rate->payment_reference,
                    'paid_amount' => $paidAmount,
                ]);

                AuditLogger::record(
                    event: 'payment_installment.paid',
                    actor: $actor,
                    context: [
                        'number' => $lockedInvoice->number,
                        'method' => $method->value,
                        'paid_on' => $paidOn,
                        'reference' => $reference,
                        'amount' => $slice,
                        'remaining' => max(0, (int) $rate->amount - $paidAmount - $credited),
                    ],
                    subject: $rate->public_id,
                    projectId: $rate->case()?->id,
                );

                if ($status === PaymentInstallmentStatus::Paid && ! $lockedInvoice->isImported() && $rate->case() !== null) {
                    WorkflowEvent::record(WorkflowEventType::PaymentReceived, $rate->case()->id, [
                        'installment' => $rate->public_id,
                    ]);
                    $settledIds[] = $rate->id;
                }

                $left -= $slice;
            }

            return [
                'booked' => $booked,
                'remaining' => max(0, $totalOpen - $booked),
                'settledIds' => $settledIds,
            ];
        }, 3);

        $freshInvoice = $invoice->fresh(['installments.plan.case', 'contact', 'case']);

        if (! $freshInvoice->isImported()) {
            foreach ($result['settledIds'] as $rateId) {
                $rate = $freshInvoice->installments->firstWhere('id', $rateId);

                if ($rate !== null) {
                    InstallmentPaid::dispatch($rate);
                }
            }

            if ($sendThanks) {
                $recipient = InvoiceMailRecipient::for($freshInvoice, PaymentThankYouMail::class);

                if ($recipient->blocker === null) {
                    $link = $freshInvoice->case !== null
                        && $freshInvoice->case->portal_visible
                        && ! (bool) StudioSettings::current()->portal_maintenance_enabled
                        && $this->portalSettings->paymentStatusEnabled($recipient->contact)
                        ? ($this->issueLink)($recipient->contact, $freshInvoice->case, DeepLinkTarget::Invoice, $freshInvoice->public_id)
                        : null;

                    $this->notifications->send(
                        $recipient->contact,
                        new PaymentThankYouMail($freshInvoice, $result['booked'], $result['remaining'], $link),
                    );
                }
            }
        }

        return $freshInvoice;
    }
}

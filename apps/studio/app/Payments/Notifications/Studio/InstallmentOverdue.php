<?php

namespace App\Payments\Notifications\Studio;

use App\Crm\Models\ClientCase;
use App\Crm\Notifications\Studio\StudioEventNotification;
use App\Payments\Models\PaymentInstallment;
use Illuminate\Support\Collection;

/**
 * T-22: money that has not arrived. Built like InstallmentPaid next door,
 * but over a collection — three overdue installments on one project are one
 * occasion, not three.
 *
 * The reason travels with it: markOverdue() is called both by the due-date
 * scan and by Stripe's async_payment_failed, and a recipient reading
 * "überfällig" about a client whose card was declined calls to chase a
 * payment that was attempted.
 *
 * @param  Collection<int, PaymentInstallment>  $installments
 */
class InstallmentOverdue extends StudioEventNotification
{
    public function __construct(private readonly Collection $installments) {}

    public function title(): string
    {
        return $this->installments->every(fn (PaymentInstallment $installment) => $installment->lacksInvoice())
            ? __('payments.invoiceMissing')
            : 'Offene Raten';
    }

    public function body(): string
    {
        return implode(' · ', $this->lines());
    }

    /** @return list<string> */
    public function lines(): array
    {
        $lines = $this->installments
            ->map(fn (PaymentInstallment $installment) => sprintf(
                '%s — %s, fällig am %s (%s)',
                $installment->plan->case->name,
                number_format($installment->openAmountAfterCredits() / 100, 2, ',', '.').' €',
                $installment->payableOn()->format('d.m.Y'),
                $installment->lacksInvoice()
                    ? __('payments.invoiceMissing')
                    : ($installment->overdue_reason?->label() ?? 'Frist überschritten'),
            ))
            ->values()
            ->all();

        return $this->lacksInvoice() ? [...$lines, __('payments.remindersAwaitInvoice')] : $lines;
    }

    /* Payments have no screen of their own; the project detail carries them. */
    public function url(): string
    {
        if ($this->lacksInvoice()) {
            return $this->case() === null
                ? '/rechnungen/neu'
                : "/rechnungen/neu?projekt={$this->case()->public_id}";
        }

        return $this->case() === null
            ? '/auftraege'
            : "/auftraege/{$this->case()->public_id}";
    }

    public function actionLabel(): string
    {
        return $this->lacksInvoice() ? __('payments.issueInvoice') : parent::actionLabel();
    }

    /** AURIC-326: a rate in here is due and the studio has not billed it yet. */
    private function lacksInvoice(): bool
    {
        return $this->installments->contains(fn (PaymentInstallment $installment) => $installment->lacksInvoice());
    }

    /** One project means its crew; several mean the studio picked the recipients already. */
    public function case(): ?ClientCase
    {
        $projects = $this->installments->map(fn (PaymentInstallment $i) => $i->plan->case)->unique('id');

        return $projects->count() === 1 ? $projects->first() : null;
    }
}

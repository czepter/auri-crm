<?php

namespace App\Payments\Notifications\Studio;

use App\Crm\Models\ClientCase;
use App\Crm\Notifications\Studio\StudioEventNotification;
use App\Documents\Support\DocumentMergeData;
use App\Notifications\Contracts\IgnoresClientMailSwitch;
use App\Payments\Models\PaymentInstallment;

class StripePaymentConflict extends StudioEventNotification implements IgnoresClientMailSwitch
{
    public function __construct(
        private readonly PaymentInstallment $installment,
        private readonly string $kind,
        private readonly string $sessionId,
        private readonly ?string $paymentIntentId,
        private readonly int $amount,
    ) {}

    public function title(): string
    {
        return $this->kind === 'cancelled'
            ? 'Stripe-Zahlung auf stornierte Rate'
            : 'Doppelte Stripe-Zahlung prüfen';
    }

    public function body(): string
    {
        $subject = $this->case()?->name ?? "Rechnung {$this->installment->invoice?->number}";
        $reference = $this->paymentIntentId ?: $this->sessionId;
        $amount = DocumentMergeData::money($this->amount);

        return $this->kind === 'cancelled'
            ? "{$subject}: {$amount} über Stripe eingegangen ({$reference}), Rate ist storniert."
            : "{$subject}: {$amount} über Stripe eingegangen ({$reference}), Rate war bereits als bezahlt markiert.";
    }

    public function url(): string
    {
        $project = $this->case();

        return $project === null ? '/rechnungen' : "/auftraege/{$project->public_id}";
    }

    public function case(): ?ClientCase
    {
        return $this->installment->case();
    }
}

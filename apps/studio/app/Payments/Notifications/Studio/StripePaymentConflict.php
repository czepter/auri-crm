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
        return match ($this->kind) {
            'cancelled' => 'Stripe-Zahlung auf stornierte Rate',
            'exceeds_remaining' => 'Überzahlung über Stripe prüfen',
            'manual_exists' => 'Stripe-Zahlung trotz manueller Zahlung prüfen',
            'amount_mismatch' => 'Abweichende Stripe-Zahlung prüfen',
            default => 'Doppelte Stripe-Zahlung prüfen',
        };
    }

    public function body(): string
    {
        $subject = $this->case()?->name ?? "Rechnung {$this->installment->invoice?->number}";
        $reference = $this->paymentIntentId ?: $this->sessionId;
        $amount = DocumentMergeData::money($this->amount);

        return match ($this->kind) {
            'cancelled' => "{$subject}: {$amount} über Stripe eingegangen ({$reference}), Rate ist storniert.",
            'exceeds_remaining' => "{$subject}: {$amount} über Stripe eingegangen ({$reference}), offen sind nur noch ".DocumentMergeData::money($this->installment->remaining()).'.',
            'manual_exists' => "{$subject}: {$amount} über Stripe eingegangen ({$reference}), auf der Rechnung liegt bereits eine manuelle Zahlung.",
            'amount_mismatch' => "{$subject}: {$amount} über Stripe eingegangen ({$reference}), Rechnungsbetrag weicht ab.",
            default => "{$subject}: {$amount} über Stripe eingegangen ({$reference}), Rate war bereits als bezahlt markiert.",
        };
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

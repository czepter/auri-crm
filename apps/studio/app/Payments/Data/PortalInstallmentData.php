<?php

namespace App\Payments\Data;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** AURIC-94: a rate as the client sees it, with PaymentInstallment::portalState(). */
#[TypeScript]
class PortalInstallmentData extends PaymentInstallmentData
{
    /** planned | open | overdue | paid | cancelled */
    public string $portalState;

    /** AURIC-810: true only when the full unpaid invoice can be paid via Stripe Checkout. */
    public bool $stripePayable = false;

    /** True while an async Stripe payment (e.g. SEPA) is still processing for this invoice. */
    public bool $stripeProcessing = false;
}

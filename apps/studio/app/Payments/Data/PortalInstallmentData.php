<?php

namespace App\Payments\Data;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** AURIC-94: a rate as the client sees it, with PaymentInstallment::portalState(). */
#[TypeScript]
class PortalInstallmentData extends PaymentInstallmentData
{
    /** planned | open | overdue | paid | cancelled */
    public string $portalState;
}

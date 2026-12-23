<?php

namespace App\Payments\Listeners;

use App\Crm\Events\CaseBooked;
use App\Payments\Actions\CreatePaymentPlanFromQuote;

class CreatePaymentPlanOnBooking
{
    public function __construct(private readonly CreatePaymentPlanFromQuote $create) {}

    public function handle(CaseBooked $event): void
    {
        ($this->create)($event->project, onBooking: true);
    }
}

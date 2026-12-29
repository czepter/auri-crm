<?php

namespace App\Crm\Events;

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use Illuminate\Foundation\Events\Dispatchable;

class CaseContactAttached
{
    use Dispatchable;

    public function __construct(
        public readonly ClientCase $case,
        public readonly Contact $contact,
    ) {}
}

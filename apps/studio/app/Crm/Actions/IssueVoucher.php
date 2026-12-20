<?php

namespace App\Crm\Actions;

use App\Crm\Models\ClientCase;
use App\Crm\Models\Voucher;
use App\Enums\WorkflowEventType;
use App\Models\WorkflowEvent;
use Illuminate\Support\Facades\DB;

class IssueVoucher
{
    public function __construct(private readonly CreateContact $contacts) {}

    /** @param  array{code: string, value_cents: int, recipient_name: string, recipient_email: string, issued_on: string, expires_on: string}  $data */
    public function __invoke(ClientCase $case, array $data): Voucher
    {
        return DB::transaction(function () use ($case, $data) {
            $recipient = $this->contacts->resolve(['name' => $data['recipient_name'], 'email' => $data['recipient_email']]);

            if (! $case->contacts()->whereKey($recipient->id)->exists()) {
                $case->attachContact($recipient, Voucher::RECIPIENT_ROLE);
            }

            $voucher = $case->voucher()->create([
                'code' => $data['code'],
                'value_cents' => $data['value_cents'],
                'buyer_contact_id' => $case->primaryContact()?->id,
                'recipient_contact_id' => $recipient->id,
                'issued_on' => $data['issued_on'],
                'expires_on' => $data['expires_on'],
            ]);

            WorkflowEvent::record(WorkflowEventType::VoucherIssued, $case->id, ['voucher' => $voucher->public_id]);

            return $voucher;
        });
    }
}

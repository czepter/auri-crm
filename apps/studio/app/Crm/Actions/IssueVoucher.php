<?php

namespace App\Crm\Actions;

use App\Automation\Actions\RescheduleWaitingRuns;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Voucher;
use App\Enums\WorkflowEventType;
use App\Models\WorkflowEvent;
use Illuminate\Support\Facades\DB;

class IssueVoucher
{
    public function __construct(
        private readonly CreateContact $contacts,
        private readonly RescheduleWaitingRuns $reschedule,
    ) {}

    /**
     * Issues the case's voucher, or corrects the one it has. Only a new one
     * is an event; a corrected expiry moves the reminders already waiting.
     *
     * @param  array{code: string, value_cents: int, recipient_name: string, recipient_email: string, issued_on: string, expires_on: string}  $data
     */
    public function __invoke(ClientCase $case, array $data): Voucher
    {
        return DB::transaction(function () use ($case, $data) {
            $voucher = $case->voucher;
            $recipient = $this->contacts->resolve(['name' => $data['recipient_name'], 'email' => $data['recipient_email']]);

            if ($voucher !== null && $voucher->recipient_contact_id !== $recipient->id) {
                self::detachRecipient($case, $voucher);
            }

            if (! $case->contacts()->whereKey($recipient->id)->exists()) {
                $case->attachContact($recipient, Voucher::RECIPIENT_ROLE);
            }

            $attributes = [
                'code' => $data['code'],
                'value_cents' => $data['value_cents'],
                'recipient_contact_id' => $recipient->id,
                'issued_on' => $data['issued_on'],
                'expires_on' => $data['expires_on'],
            ];

            if ($voucher !== null) {
                $voucher->update($attributes);
                ($this->reschedule)($case, 'voucher_expiry');

                return $voucher;
            }

            $voucher = $case->voucher()->create([...$attributes, 'buyer_contact_id' => $case->primaryContact()?->id]);
            WorkflowEvent::record(WorkflowEventType::VoucherIssued, $case->id, ['voucher' => $voucher->public_id]);

            return $voucher;
        });
    }

    /** The recipient stays a contact; only their place on the case goes, and only if the voucher put them there. */
    public static function detachRecipient(ClientCase $case, Voucher $voucher): void
    {
        $case->contacts()->wherePivot('role', Voucher::RECIPIENT_ROLE)->detach($voucher->recipient_contact_id);
    }
}

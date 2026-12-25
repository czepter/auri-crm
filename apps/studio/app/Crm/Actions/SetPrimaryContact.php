<?php

namespace App\Crm\Actions;

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use Illuminate\Support\Facades\DB;

class SetPrimaryContact
{
    public function __invoke(ClientCase $case, Contact $contact): void
    {
        DB::transaction(function () use ($case, $contact) {
            $rows = fn () => DB::table('case_contacts')->where('case_id', $case->id);
            $next = $rows()->where('contact_id', $contact->id)->lockForUpdate()->first();
            $current = $rows()->where('role', CaseContactRole::Primary->value)->lockForUpdate()->first();

            if ($current?->contact_id === $contact->id) {
                return;
            }

            // The old one first: a partial unique index allows one primary.
            if ($current !== null) {
                $held = $rows()->where('contact_id', $current->contact_id)->where('role', $next->role)->exists();
                $held
                    ? $rows()->where('id', $current->id)->delete()
                    : $rows()->where('id', $current->id)->update(['role' => $next->role, 'updated_at' => now()]);
            }

            $rows()->where('id', $next->id)->update(['role' => CaseContactRole::Primary->value, 'updated_at' => now()]);
        });

        $case->unsetRelation('contacts');
    }
}

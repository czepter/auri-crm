<?php

namespace App\Crm\Actions;

use App\Crm\Events\CaseContactRemoved;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RemoveCaseContact
{
    public function __invoke(ClientCase $case, Contact $contact): void
    {
        DB::transaction(function () use ($case, $contact) {
            $case->contacts()->detach($contact->id);

            // A removed contact's shared addresses stop working. Past the model: a sent quote refuses updates.
            foreach (['quotes', 'formInstances'] as $relation) {
                $case->{$relation}()->whereNotNull('share_token')->pluck('id')
                    ->each(fn (int $id) => $case->{$relation}()->whereKey($id)->toBase()->update(['share_token' => Str::random(40)]));
            }

            CaseContactRemoved::dispatch($case, $contact);
        });
    }
}

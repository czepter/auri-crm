<?php

namespace App\Crm\Http\Controllers;

use App\Crm\Enums\ConsentPurpose;
use App\Crm\Enums\ConsentSource;
use App\Crm\Enums\ConsentStatus;
use App\Crm\Models\Contact;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** AURIC-149: a consent or objection the customer gave the studio by phone, in person or by mail. */
class ContactConsentController extends Controller
{
    public function __invoke(Request $request, Contact $contact): RedirectResponse
    {
        $this->authorize('update', $contact);

        $validated = $request->validate([
            'purpose' => ['required', Rule::enum(ConsentPurpose::class)],
            'status' => ['required', Rule::enum(ConsentStatus::class)],
        ]);

        $contact->consents()->create([
            ...$validated,
            'source' => ConsentSource::Studio,
            'recorded_by' => auth('staff')->id(),
            'recorded_at' => now(),
        ]);

        return back();
    }

    /** @return list<array{purpose: string, label: string, status: ?string, line: ?string}> */
    public static function rows(Contact $contact): array
    {
        return array_map(function (ConsentPurpose $purpose) use ($contact) {
            $consent = $contact->consent($purpose);

            return [
                'purpose' => $purpose->value,
                'label' => $purpose->label(),
                'status' => $consent?->status->value,
                'line' => $consent === null ? null : implode(' · ', [
                    $consent->status->label(),
                    $consent->source->label(),
                    $consent->recorded_at->setTimezone(StudioSettings::current()->localTimezone())->format('d.m.Y H:i'),
                ]),
            ];
        }, ConsentPurpose::cases());
    }
}

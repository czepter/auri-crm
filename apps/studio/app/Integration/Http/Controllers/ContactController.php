<?php

namespace App\Integration\Http\Controllers;

use App\Crm\Actions\CreateContact;
use App\Crm\Actions\MergeContacts;
use App\Crm\Actions\UpdateContact;
use App\Crm\Models\Contact;
use App\Crm\Support\SocialProfiles;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * I-03: "create contact" on the api surface. No existing Action encodes bare
 * contact creation to reuse — App\Crm\Actions\CaptureInquiry's own
 * resolveContact() only ever creates one as a side effect of capturing a
 * lead — so this mirrors App\Crm\Http\Controllers\ContactController::
 * update()'s own validation instead, the closest existing rule set this
 * model has.
 */
class ContactController extends Controller
{
    public function store(Request $request, CreateContact $createContact): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'nullable', 'email', 'max:255',
                // Mirrors the partial unique index on (tenant_id, email).
                Rule::unique('contacts', 'email')->where('tenant_id', config('tenancy.tenant_id')),
            ],
            'phone' => ['nullable', 'string', 'max:64'],
            ...SocialProfiles::rules(),
        ]);

        $validated['social_profiles'] = SocialProfiles::normalize($validated['social_profiles'] ?? null);

        $contact = $createContact($validated);

        return response()->json([
            'id' => $contact->public_id,
            'name' => $contact->name,
            'email' => $contact->email,
            'phone' => $contact->phone,
            'social_profiles' => $contact->social_profiles,
        ], 201);
    }

    /**
     * #400: the api surface's own version of App\Crm\Http\Controllers\
     * ContactController::update(). `sometimes` throughout and update() with
     * only the validated array, so a caller resending name alone never wipes
     * the billing address beside it.
     */
    public function update(Request $request, Contact $contact, UpdateContact $updateContact): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => [
                'sometimes', 'nullable', 'email', 'max:255',
                Rule::unique('contacts', 'email')
                    ->where('tenant_id', config('tenancy.tenant_id'))
                    ->ignore($contact->id),
            ],
            'phone' => ['sometimes', 'nullable', 'string', 'max:64'],
            'street' => ['sometimes', 'nullable', 'string', 'max:255'],
            'postcode' => ['sometimes', 'nullable', 'string', 'max:32'],
            'city' => ['sometimes', 'nullable', 'string', 'max:255'],
            ...SocialProfiles::rules(),
        ]);

        if (array_key_exists('social_profiles', $validated)) {
            $validated['social_profiles'] = SocialProfiles::normalize($validated['social_profiles']);
        }

        $principal = $request->user('api');

        $updateContact($contact, $validated, $principal instanceof User ? $principal : null);

        return response()->json($this->body($contact));
    }

    /** Merge a duplicate contact into this one and delete it. Needs manage_contacts and manage_dsgvo, as the admin twin does. */
    public function merge(Request $request, Contact $contact, MergeContacts $merge): JsonResponse
    {
        $validated = $request->validate(MergeContacts::rules($contact));

        $duplicate = Contact::query()->where('public_id', $validated['duplicate'])->firstOrFail();
        $principal = $request->user('api');

        $merged = $merge($contact, $duplicate, $validated['choices'] ?? [], $principal instanceof User ? $principal : null);

        return response()->json($this->body($merged));
    }

    /** @return array<string, mixed> */
    private function body(Contact $contact): array
    {
        return [
            'id' => $contact->public_id,
            'name' => $contact->name,
            'email' => $contact->email,
            'phone' => $contact->phone,
            'street' => $contact->street,
            'postcode' => $contact->postcode,
            'city' => $contact->city,
            'social_profiles' => $contact->social_profiles,
        ];
    }
}

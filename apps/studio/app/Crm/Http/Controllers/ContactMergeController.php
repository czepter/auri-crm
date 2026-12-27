<?php

namespace App\Crm\Http\Controllers;

use App\Crm\Actions\MergeContacts;
use App\Crm\Models\Contact;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ContactMergeController extends Controller
{
    public function show(Contact $contact, Contact $other): JsonResponse
    {
        $this->authorize('eraseDsgvoData', $contact);
        $this->authorize('update', $contact);
        $this->authorize('update', $other);

        return response()->json([
            'name' => $other->name,
            'email' => $other->email,
            'phone' => $other->phone,
            'street' => $other->street,
            'postcode' => $other->postcode,
            'city' => $other->city,
        ]);
    }

    public function store(Request $request, Contact $contact, MergeContacts $merge): RedirectResponse
    {
        $this->authorize('eraseDsgvoData', $contact);
        $this->authorize('update', $contact);

        $validated = $request->validate(MergeContacts::rules($contact));

        $duplicate = Contact::query()->where('public_id', $validated['duplicate'])->firstOrFail();

        $this->authorize('update', $duplicate);

        $merge($contact, $duplicate, $validated['choices'] ?? [], auth('staff')->user());

        return redirect("/kontakte/{$contact->public_id}");
    }
}

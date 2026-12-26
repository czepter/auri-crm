<?php

namespace App\Crm\Http\Controllers;

use App\Crm\Actions\AttachCaseContact;
use App\Crm\Actions\RemoveCaseContact;
use App\Crm\Actions\SetPrimaryContact;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Http\Controllers\Controller;
use App\Settings\Rules\ValidFormat;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Wer sonst noch an einer Anfrage hängt: Partner, Zahler, die Planerin des
 * Paares. Bis hierher gab es das nur auf der API-Oberfläche
 * (Integration\ProjectContactController) — auf dem Fallbildschirm stand eine
 * 238 Pixel schmale Spalte, in der sich nichts anlegen ließ.
 *
 * Die Rolle ist Freitext. Die Aufzählung bleibt die Liste der Vorschläge und
 * die Heimat der einen Rolle, an der ein Index hängt: auf case_contacts
 * liegt ein partieller Unique-Index über 'primary', und wer bucht, entscheidet
 * die Erfassung.
 */
class LeadContactController extends Controller
{
    public function store(Request $request, ClientCase $case, AttachCaseContact $attach): RedirectResponse
    {
        $this->authorize('manageShoots', $case);

        $attach($case, auth('staff')->user(), $request->validate(self::rules()));

        return back();
    }

    /** @return array<string, list<mixed>> */
    public static function rules(string $prefix = ''): array
    {
        return [
            $prefix.'contact_id' => ['nullable', 'string', 'size:24', 'required_without:'.$prefix.'name'],
            $prefix.'name' => ['nullable', 'string', 'max:255'],
            $prefix.'email' => ['nullable', 'email', 'max:255'],
            $prefix.'phone' => ['nullable', 'string', 'max:64', new ValidFormat('phone')],
            $prefix.'role' => ['nullable', 'string', 'max:60'],
        ];
    }

    public function primary(Request $request, ClientCase $case, SetPrimaryContact $setPrimary): RedirectResponse
    {
        $this->authorize('manageShoots', $case);

        $validated = $request->validate(['contact' => ['required', 'string']]);

        $contact = $case->contacts()->where('contacts.public_id', $validated['contact'])->whereNull('dsgvo_erased_at')->first();

        abort_if($contact === null, 422);

        $setPrimary($case, $contact);

        return back();
    }

    public function destroy(ClientCase $case, Contact $contact, RemoveCaseContact $remove): RedirectResponse
    {
        $this->authorize('manageShoots', $case);

        $role = $case->contacts()->whereKey($contact->id)->first()?->pivot->role;

        abort_if($role === null || $role === CaseContactRole::Primary->value, 422);

        $remove($case, $contact);

        return back();
    }
}

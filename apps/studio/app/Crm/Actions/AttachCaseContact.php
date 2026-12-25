<?php

namespace App\Crm\Actions;

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Enums\Capability;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Hängt einen weiteren Kontakt an eine Anfrage: für sich über „+ Kontakt“
 * oder mit dem Speichern der Kontaktkarte, dort in derselben Transaktion.
 * $prefix ist der Schlüssel, unter dem das Formular die Zeile schickt, damit
 * ein Fehler am richtigen Feld steht. Die Regeln dazu stehen in
 * LeadContactController::rules().
 */
class AttachCaseContact
{
    public function __construct(private CreateContact $createContact) {}

    /**
     * Der Hauptkontakt heißt technisch 'primary' und wird beim Erfassen so
     * angelegt; seine Beschriftung ist, was auf dem Bildschirm steht. Beide
     * Schreibweisen zeigen auf dieselbe Rolle und sind deshalb beide gesperrt.
     */
    public static function isPrimary(string $role): bool
    {
        return $role === CaseContactRole::Primary->value
            || $role === CaseContactRole::Primary->label();
    }

    /** @param  array{contact_id?: ?string, name?: ?string, email?: ?string, phone?: ?string, role?: ?string}  $input */
    public function __invoke(ClientCase $case, User $actor, array $input, string $prefix = ''): void
    {
        $role = $input['role'] ?? CaseContactRole::Partner->label();

        if (self::isPrimary($role)) {
            throw ValidationException::withMessages([$prefix.'role' => __('crm.primaryRole')]);
        }

        $contact = $this->createContact->pickOrResolve($input['contact_id'] ?? null, $input);

        // Ein fremder Kontakt am eigenen Fall wäre sonst der Weg zu seiner
        // Portal-Anmeldung: Contributor sehen nur Fälle, an denen sie crewen.
        if (! $contact->wasRecentlyCreated
            && ! $actor->can(Capability::ManageContacts->value)
            && ! $actor->can(Capability::ViewAllCases->value)) {
            throw new AuthorizationException;
        }

        // Der Bildschirm führt jeden Kontakt in einer Zeile; eine zweite Rolle
        // derselben Person wäre eine doppelte Zeile.
        if ($case->contacts()->whereKey($contact->id)->exists()) {
            $field = filled($input['contact_id'] ?? null) ? 'contact_id' : 'email';

            throw ValidationException::withMessages([$prefix.$field => __('crm.alreadyLinked', ['name' => $contact->name])]);
        }

        $case->attachContact($contact, $role);
    }
}

<?php

namespace App\Portal\Http\Controllers;

use App\Automation\Actions\StopRecurringWorkflows;
use App\Crm\Enums\ConsentPurpose;
use App\Crm\Enums\ConsentSource;
use App\Crm\Enums\ConsentStatus;
use App\Crm\Models\Contact;
use App\Crm\Support\UnsubscribeLink;
use App\Http\Controllers\Controller;
use App\Notifications\Support\NotificationPreferences;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * T-11: the unsubscribe every non-transactional client mail's footer links
 * to (see QuoteSent). Public and unauthenticated by necessity — same
 * reasoning as the magic link and the calendar feed (routes/portal.php) —
 * with the contact's own public_id as the whole credential, exactly as
 * unguessable as any other public_id and never displayed back past its
 * first character.
 *
 * Writes a single '*' row (NotificationPreferences::set($contact, '*',
 * 'mail', false)) rather than one row per notification class — see that
 * class's own docblock — so a class that does not exist yet is covered by
 * the same click.
 */
class UnsubscribeController extends Controller
{
    public function show(Request $request, Contact $contact, NotificationPreferences $preferences): Response|RedirectResponse
    {
        if (! $request->filled('signature')) {
            return redirect('/einstellungen?bereich=post');
        }

        abort_unless(UnsubscribeLink::valid($contact, $request->query('signature')), 403);

        return Inertia::render('Unsubscribe', [
            'contact' => "{$contact->public_id}?signature=".UnsubscribeLink::token($contact),
            'unsubscribed' => $preferences->unsubscribed($contact),
        ]);
    }

    public function store(Request $request, Contact $contact, NotificationPreferences $preferences, StopRecurringWorkflows $stopRecurring): RedirectResponse
    {
        abort_unless(UnsubscribeLink::valid($contact, $request->query('signature')), 403);

        // The page posts on its own when opened; a second visit records nothing twice.
        if ($preferences->unsubscribed($contact)) {
            return redirect(UnsubscribeLink::path($contact));
        }

        $preferences->set($contact, '*', 'mail', false);

        // AURIC-149: the objection is stored per purpose, with its source and time.
        foreach (ConsentPurpose::cases() as $purpose) {
            $contact->consents()->create([
                'purpose' => $purpose,
                'status' => ConsentStatus::Objected,
                'source' => ConsentSource::UnsubscribeLink,
                'recorded_at' => now(),
            ]);
        }

        $stopRecurring($contact);

        AuditLogger::record(
            event: 'notification_preference.unsubscribed',
            context: ['channel' => 'mail'],
            subject: $contact->public_id,
        );

        return redirect(UnsubscribeLink::path($contact));
    }
}

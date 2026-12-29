<?php

namespace App\Portal\Http\Controllers;

use App\Contracts\Models\Contract;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Shoot;
use App\Crm\Support\CrmVocabulary;
use App\Engagement\Models\ThreadParticipant;
use App\Enums\ContractMode;
use App\Gallery\Models\Gallery;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Payments\Data\PortalPaymentPlanData;
use App\Portal\Actions\UpdateCaseDetails;
use App\Portal\Screens\ReadClientNextStep;
use App\Portal\Support\PortalOffers;
use App\Portal\Support\PortalSettings;
use App\Quotes\Enums\QuoteStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One booking, in one of two shapes.
 *
 * P-03 (#222) before anything is reserved: two names, a wished-for date and
 * a kind. No pictures, no appointments, no quote, no contract, no payments —
 * so it is a letter, not a dashboard of empty boxes, and the details the
 * client typed into the inquiry are theirs to correct.
 *
 * P-07 (#226) once it is booked: the picture first, then a sentence saying
 * where things stand, then the pictures, the appointments, and the paperwork
 * last. The old screen had exactly the reverse order and read like a file.
 * The same details are here, read-only, because from `gebucht` the date and
 * the place are contract content — in their place stands the way to ask for
 * a change.
 *
 * Both ask Contact::visibleProjects() the same question the home does, so a
 * project the contact is not on and one the studio has not made
 * portal_visible fail identically — a 404 through firstOrFail(), never a
 * 403: the difference between "not yours" and "does not exist" is not this
 * surface's to give away.
 */
class CaseController extends Controller
{
    public function __invoke(string $case, PortalSettings $settings, PortalOffers $offers, ReadClientNextStep $next): Response
    {
        $contact = auth('portal')->user();

        $found = $this->find($case);
        $editable = $found->clientMayEditDetails();

        $shared = [
            'contact' => ['name' => $contact->name],
            'showSwitcher' => $contact->visibleProjects()->count() > 1,
            // The same contact block the home screen carries: the person to
            // write to stands on every client screen, so it is composed the
            // same way on all of them.
            'studio' => [
                'messagingEnabled' => $settings->messagingEnabled($contact),
                ...$settings->contactLine(),
            ],
        ];

        return $editable
            ? Inertia::render('Projects/Inquiry', [...$shared, 'project' => $this->inquiry($found, $next)])
            : Inertia::render('Projects/Show', [
                ...$shared,
                'project' => $this->booking($found, $settings, $next),
                // Die Übersicht überspringt, wer genau eine Buchung hat —
                // ohne diese Stelle bliebe „Weitere Leistungen" für den
                // häufigsten Fall unsichtbar.
                'offers' => $offers->for(auth('portal')->user()),
            ]);
    }

    /**
     * P-03's write path — the one the portal had none of. Gated twice on
     * purpose: here, so a booked project answers 404 rather than 422, and
     * again inside UpdateCaseDetails, so no second caller can arrive
     * without the check.
     */
    public function update(Request $request, string $case, UpdateCaseDetails $update): RedirectResponse
    {
        $found = $this->find($case);

        abort_unless($found->clientMayEditDetails(), 404);

        $update($found, auth('portal')->user(), $request->validate([
            'date' => ['nullable', 'date'],
            'venue_name' => ['nullable', 'string', 'max:255'],
            'venue_city' => ['nullable', 'string', 'max:255'],
            'inquiry_text' => ['nullable', 'string', 'max:5000'],
        ]));

        return back();
    }

    private function find(string $case): ClientCase
    {
        return auth('portal')->user()->visibleProjects()
            ->where('cases.public_id', $case)
            ->firstOrFail();
    }

    /** What the client told us, as they can still change it. */
    private function inquiry(ClientCase $found, ReadClientNextStep $next): array
    {
        $shoot = $found->primaryShoot ?? $found->shoots()->orderBy('sort_order')->first();
        $quote = $found->latestQuote;

        return [
            'id' => $found->public_id,
            'name' => $found->name,
            'type' => $found->type->name,
            'date' => $shoot?->date?->format('Y-m-d'),
            'venueName' => $shoot?->venue_name,
            'venueCity' => $shoot?->venue_city,
            'inquiryText' => $found->lead?->inquiry_text,
            'quote' => $quote !== null && in_array($quote->status, [QuoteStatus::Sent, QuoteStatus::Accepted], true) ? [
                'href' => "/projekte/{$found->public_id}/angebot",
                'total' => $quote->gross(),
                'validUntil' => $quote->valid_until?->format('Y-m-d'),
                'acceptedOn' => $quote->acceptedOn(),
            ] : null,
            'questionnaires' => $next->questionnaires($found),
            'contact' => [
                'email' => auth('portal')->user()->email,
                'phone' => auth('portal')->user()->phone,
            ],
        ];
    }

    /** The booked booking: cover, one sentence, pictures, dates, paperwork. */
    private function booking(ClientCase $found, PortalSettings $settings, ReadClientNextStep $next): array
    {
        $found->load([
            'shoots' => fn ($query) => $query->uncancelled()->orderByRaw('date is null, date'),
            'latestContract.signature', 'latestQuote', 'paymentPlan.installments',
            'galleries.currentVersion', 'primaryShoot',
        ]);

        $gallery = $found->galleries->first(fn (Gallery $one) => $one->currentVersion !== null && ! $one->isWithdrawn() && ! $one->isExpired());
        $version = $gallery?->currentVersion;

        $stages = app(CrmVocabulary::class);
        $plan = PortalPaymentPlanData::forCase($found);
        $questionnaires = $next->questionnaires($found);

        return [
            'id' => $found->public_id,
            'name' => $found->name,
            'type' => $found->type->name,
            'date' => $found->primaryShoot?->date?->format('Y-m-d'),
            'venue' => $found->primaryShoot?->venue(),
            'shoots' => $found->shoots->map(fn (Shoot $shoot) => [
                'id' => $shoot->public_id,
                'title' => $shoot->label ?? $shoot->kind,
                'date' => $shoot->date?->format('Y-m-d'),
                'callTime' => $shoot->call_time === null ? null : substr((string) $shoot->call_time, 0, 5),
                'venue' => $shoot->venue(),
                // Three fixed states instead of the studio's own stage names:
                // those are internal vocabulary, and renaming one must not
                // change what the client reads.
                'phase' => $stages->phase($shoot->status),
            ])->all(),
            // The entry point that was missing entirely: a strip of the
            // delivered pictures and a way into all of them.
            'gallery' => $gallery === null ? null : [
                'id' => $gallery->public_id,
                'title' => $gallery->title,
                'count' => count($version->assets),
                'expiresAt' => $gallery->expires_at?->format('Y-m-d'),
                'strip' => collect($version->assets)->take(4)
                    ->map(fn (array $asset) => "/galerie-bilder/{$version->public_id}/{$asset['key']}")
                    ->values()->all(),
            ],
            'documents' => $this->documents($found, $settings),
            'payments' => $this->payments($plan, $settings),
            'questionnaires' => $questionnaires,
            'steps' => $next($found, auth('portal')->user(), $plan, $questionnaires),
            'appointment' => $next->appointment($found),
            'details' => [
                'date' => $found->primaryShoot?->date?->format('Y-m-d'),
                'callTime' => $found->primaryShoot?->call_time === null
                    ? null
                    : substr((string) $found->primaryShoot->call_time, 0, 5),
                'venue' => $found->primaryShoot?->venue(),
                'email' => auth('portal')->user()->email,
                'phone' => auth('portal')->user()->phone,
            ],
        ];
    }

    /**
     * The paperwork, with its state in the row rather than behind a click —
     * three grey text links before this. Each entry respects T-08's own
     * switch, so nothing here leads to a route that answers 404.
     */
    private function documents(ClientCase $found, PortalSettings $settings): array
    {
        $rows = [];

        if ($found->latestContract !== null && StudioSettings::current()->contractMode() !== ContractMode::Off) {
            $rows[] = [
                'kind' => 'contract',
                'href' => "/projekte/{$found->public_id}/vertrag",
                'signedOn' => $this->signedOn($found->latestContract),
                'dueOn' => null,
                'amount' => null,
                'settled' => $this->signedOn($found->latestContract) !== null,
            ];
        }

        if ($found->latestQuote !== null) {
            $rows[] = [
                'kind' => 'quote',
                'href' => "/projekte/{$found->public_id}/angebot",
                'dueOn' => $found->latestQuote->valid_until?->format('Y-m-d'),
                'acceptedOn' => $found->latestQuote->status === QuoteStatus::Accepted ? $found->latestQuote->acceptedOn() : null,
                'amount' => $found->latestQuote->gross(),
                'settled' => $found->latestQuote->status === QuoteStatus::Accepted,
            ];
        }

        if ($settings->messagingEnabled(auth('portal')->user())) {
            // The studio wrote last: the same rule the mailbox badge counts.
            $unread = ThreadParticipant::query()
                ->where('contact_id', auth('portal')->id())
                ->active()
                ->whereHas('thread', fn ($query) => $query->where('case_id', $found->id))
                ->get()
                ->filter(function (ThreadParticipant $participant) {
                    $latest = $participant->latestVisibleMessage();

                    return $latest !== null && $latest->contact_id === null;
                })
                ->count();

            $rows[] = [
                'kind' => 'messages',
                'href' => "/nachrichten?betrifft={$found->public_id}",
                'dueOn' => null,
                'amount' => null,
                'unread' => $unread,
                'settled' => $unread === 0,
            ];
        }

        return $rows;
    }

    /**
     * One list for the money: a row per rate with its invoice number, and
     * under it what happened to that invoice. Behind the switch the payment
     * screens are behind.
     */
    private function payments(?PortalPaymentPlanData $plan, PortalSettings $settings): ?array
    {
        if ($plan === null || ! $settings->paymentStatusEnabled(auth('portal')->user())) {
            return null;
        }

        return ['openTotal' => $plan->openTotal, 'rows' => $plan->installments];
    }

    private function signedOn(Contract $contract): ?string
    {
        return $contract->signature?->consented_at?->format('Y-m-d');
    }
}

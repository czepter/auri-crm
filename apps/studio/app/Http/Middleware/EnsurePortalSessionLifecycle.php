<?php

namespace App\Http\Middleware;

use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryVersion;
use App\Payments\Models\PaymentInstallment;
use App\Portal\Support\ReturnTo;
use App\Support\Surface;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Widerruf, Sitzungsende und Vorschau nur lesend gelten für jede Portal-
 * Anfrage, nicht nur für `audience:portal`: die Galerie-Routen liegen
 * außerhalb davon und lesen trotzdem `auth('portal')`.
 */
class EnsurePortalSessionLifecycle
{
    /** Accepting, saving and signing on a project the portal shows; the link routes ask LinkedCase. */
    private const WRITES_NEEDING_A_LIVE_LINK = [
        'portal.quotes.accept',
        'portal.questionnaires.update',
        'portal.questionnaire.upload',
        'portal.questionnaire.file.destroy',
        'portal.contracts.sign',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (Surface::current() !== Surface::PORTAL) {
            return $next($request);
        }

        $guard = Auth::guard(Surface::PORTAL);

        if (! $guard->check()) {
            return $next($request);
        }

        // A revoked contact's guard may still be "checked in" — the object
        // it cached at login is stale by design, see A-04 — but the very
        // next request from it is turned away here, exactly as a
        // portal_visible flip or a detached contact already takes effect on
        // the next click rather than the next login (HomeController).
        if ($this->accessWasRevoked($guard->id()) || $this->sessionWasEnded($request, $guard->id()) || $this->deepLinkWasEnded($request)) {
            $this->endSession($request);

            return $next($request);
        }

        $scope = $request->session()->get('portal_scope_case');

        if ($scope !== null) {
            // A session a mail link opened is for that one project. Changing
            // the address or ending sessions needs a real sign-in, or a
            // forwarded mail could take the account over.
            if ($request->routeIs('portal.account.*') && ! $request->routeIs('portal.account.email.confirm')) {
                $this->endSession($request);

                return redirect('/anmelden'.ReturnTo::query('/einstellungen'));
            }

            if ($request->routeIs('portal.services.*') || ! $this->withinNarrowScope($request)) {
                $this->endSession($request);

                abort_unless($request->isMethod('GET'), 404);

                return redirect('/anmelden'.ReturnTo::query($request->getRequestUri()));
            }

            $this->refuseOtherProjects($request, $scope);

            if ($request->routeIs('portal.home')) {
                return redirect("/projekte/{$scope}");
            }
        }

        // Only a session a mail link opened carries the id; a real sign-in drops it.
        if ($request->routeIs(...self::WRITES_NEEDING_A_LIVE_LINK)) {
            $link = ClientDeepLink::query()->find($request->session()->get('portal_deep_link'));

            if ($link?->expires_at->isPast()) {
                $request->session()->put('portal_renew_link', $link->id);

                return Inertia::location('/link/abgelaufen');
            }
        }

        // P-09 (#228): a preview session reads and nothing else. A studio
        // owner looking at what a client sees must not be able to accept a
        // quote as them, and one check here beats the
        // same check on every write route this surface will ever grow.
        if ($request->session()->get('portal_preview') === true
            && ! $request->isMethodSafe()
            && ! $request->routeIs('portal.logout')) {
            abort(403, __('portal.preview_is_read_only'));
        }

        return $next($request);
    }

    private function endSession(Request $request): void
    {
        Auth::guard(Surface::PORTAL)->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /**
     * A deep-link session follows its link: revoked by the studio or sent to
     * an address the contact no longer has, it ends on the next click. Time
     * running out does not end a session already open, it only stops writes.
     */
    private function deepLinkWasEnded(Request $request): bool
    {
        $id = $request->session()->get('portal_deep_link');

        return $id !== null && ! ClientDeepLink::query()->find($id)?->isStillAddressed();
    }

    /**
     * A gallery link opens that gallery, an invoice link that invoice and
     * paying it; the rest of the project is for a real sign-in.
     */
    private function withinNarrowScope(Request $request): bool
    {
        $session = $request->session();
        $gallery = $session->get('portal_scope_gallery');
        $invoice = $session->get('portal_scope_invoice');

        if ($gallery === null && $invoice === null) {
            return true;
        }

        if ($request->routeIs('portal.logout', 'portal.deep-link*', 'portal.login*', 'portal.branding.*', 'portal.legal-text', 'portal.impressum')) {
            return true;
        }

        if ($gallery !== null) {
            return $request->routeIs('gallery.*', 'portal.gallery.*', 'portal.galleries.*') && $this->routeGallery($request)?->public_id === $gallery;
        }

        if (! $request->routeIs('portal.payments.*')) {
            return false;
        }

        $route = $request->route();

        return match (true) {
            $request->routeIs('portal.payments.show') => true,
            $request->routeIs('portal.payments.checkout') => PaymentInstallment::query()
                ->where('public_id', $route->originalParameter('installment'))
                ->whereHas('invoice', fn ($query) => $query->where('public_id', $invoice))
                ->exists(),
            default => $route->originalParameter('invoice') === $invoice,
        };
    }

    private function routeGallery(Request $request): ?Gallery
    {
        $gallery = $request->route('gallery') ?? ($request->route('galleryVersion') instanceof GalleryVersion ? $request->route('galleryVersion')->gallery : null);

        return $gallery === null || $gallery instanceof Gallery ? $gallery : Gallery::findByReference($gallery);
    }

    private function refuseOtherProjects(Request $request, string $scope): void
    {
        $case = $request->route('case');
        $gallery = $this->routeGallery($request);

        abort_if(is_string($case) && $case !== $scope, 404);
        abort_if($gallery !== null && $gallery->case?->public_id !== $scope, 404);
    }

    /**
     * Read fresh off the contacts table by id rather than off whatever the
     * guard already resolved and cached: the id is stable across a
     * revocation, the cached object's other columns are not.
     */
    private function accessWasRevoked(int|string|null $contactId): bool
    {
        return $contactId !== null
            && Contact::query()->whereKey($contactId)->whereNotNull('portal_access_revoked_at')->exists();
    }

    /**
     * P-05 (#224)'s "sign out on every device". A session records when it
     * began (MagicLinkController::consume); a client who ends their sessions
     * moves contacts.sessions_valid_from forward, and every session older
     * than that stamp is turned away here on its very next request — the
     * same next-click rule revocation above already follows, and one that
     * needs no cooperation from the session driver.
     *
     * A session with no stamp predates this feature and is treated as older
     * than any stamp, which is the safe direction.
     */
    private function sessionWasEnded(Request $request, int|string|null $contactId): bool
    {
        if ($contactId === null) {
            return false;
        }

        $validFrom = Contact::query()->whereKey($contactId)->value('sessions_valid_from');

        if ($validFrom === null) {
            return false;
        }

        $startedAt = $request->session()->get('portal_session_started_at');

        return $startedAt === null || $startedAt < Carbon::parse($validFrom)->timestamp;
    }
}

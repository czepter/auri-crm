<?php

namespace App\Http\Middleware;

use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryVersion;
use App\Models\User;
use App\Payments\Models\PaymentInstallment;
use App\Portal\Screens\DeepLinkDestination;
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
    /** Non-safe routes that carry their own credential or end/renew the session. */
    private const UNAUTHENTICATED_WRITES = [
        'portal.logout',
        'portal.login.request',
        'portal.access.renew',
        'portal.deep-link.redeem',
        'portal.deep-link.renew',
        'portal.unsubscribe.store',
        'portal.quotes.share.*',
        'portal.questionnaires.share.*',
        'gallery.password.store',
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
        if ($this->accessWasRevoked($guard->id()) || $this->sessionWasEnded($request, $guard->id()) || $this->deepLinkWasEnded($request) || $this->previewWasRevoked($request)) {
            $this->endSession($request);

            // A revoked/removed session must not fall through into unguarded gallery writes as a guest.
            if (! $request->isMethodSafe() && ! $request->routeIs(...self::UNAUTHENTICATED_WRITES)) {
                return $this->rejectWrite($request, '/anmelden', 401);
            }

            return $next($request);
        }

        if ($request->routeIs('portal.login', 'portal.login.request') && $this->deepLinkIsExpired($request)) {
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

                return $request->isMethodSafe()
                    ? redirect('/anmelden'.ReturnTo::query('/einstellungen'))
                    : $this->rejectWrite($request, '/anmelden'.ReturnTo::query('/einstellungen'), 401);
            }

            if (! $this->withinNarrowScope($request)) {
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
        // portal.linked.* asks LinkedCase itself so renewal targets that specific link.
        if (! $request->isMethodSafe()
            && ! $request->routeIs('portal.linked.*', ...self::UNAUTHENTICATED_WRITES)
            && $request->session()->get('portal_deep_link') !== null) {
            if ($response = $this->refuseExpiredDeepLinkWrite($request)) {
                return $response;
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

    private function deepLinkIsExpired(Request $request): bool
    {
        $id = $request->session()->get('portal_deep_link');

        if ($id === null) {
            return false;
        }

        $link = ClientDeepLink::query()->find($id);

        return $link !== null && ($link->expires_at->isPast() || $link->isInvoiceLinkTooOld());
    }

    private function refuseExpiredDeepLinkWrite(Request $request): ?Response
    {
        $link = ClientDeepLink::query()->find($request->session()->get('portal_deep_link'));

        if ($link === null || (! $link->expires_at->isPast() && ! $link->isInvoiceLinkTooOld())) {
            return null;
        }

        if ($this->authorizedByNarrowLink($request)) {
            return null;
        }

        if ($link->expires_at->isPast()) {
            $request->session()->put('portal_renew_link', $link->id);

            return $this->rejectWrite($request, '/link/abgelaufen', 403);
        }

        // /anmelden sits behind guest:portal, so the stale session must end before redirecting there.
        $this->endSession($request);

        return $this->rejectWrite(
            $request,
            '/anmelden'.ReturnTo::query(DeepLinkDestination::path($link)),
            403,
        );
    }

    private function authorizedByNarrowLink(Request $request): bool
    {
        $narrow = $request->session()->get('portal_narrow_links', []);

        if ($narrow === []) {
            return false;
        }

        if ($request->routeIs('gallery.*', 'portal.gallery.*', 'portal.galleries.*')) {
            $gallery = $this->routeGallery($request);
            $link = $gallery === null ? null : ClientDeepLink::query()->find($narrow["gallery:{$gallery->public_id}"] ?? null);

            return $link !== null && $link->isUsable();
        }

        if ($request->routeIs('portal.payments.checkout')) {
            $installment = $request->route('installment');
            $invoiceId = $installment instanceof PaymentInstallment
                ? $installment->invoice?->public_id
                : PaymentInstallment::query()->where('public_id', (string) $installment)->first()?->invoice?->public_id;
            $link = $invoiceId === null ? null : ClientDeepLink::query()->find($narrow["invoice:{$invoiceId}"] ?? null);

            return $link !== null && $link->isUsable() && ! $link->isInvoiceLinkTooOld();
        }

        return false;
    }

    private function rejectWrite(Request $request, string $location, int $jsonStatus): Response
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => __('portal.link_dead'),
                'redirect' => $location,
            ], $jsonStatus);
        }

        return Inertia::location($location);
    }

    private function endSession(Request $request): void
    {
        Auth::guard(Surface::PORTAL)->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();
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

        if ($request->routeIs(
            'portal.logout',
            'portal.deep-link*',
            'portal.login*',
            'portal.access.renew',
            'portal.unsubscribe.*',
            'portal.quotes.share.*',
            'portal.questionnaires.share.*',
            'portal.branding.*',
            'portal.legal-text',
            'portal.impressum',
        )) {
            return true;
        }

        if ($gallery !== null) {
            return $request->routeIs('gallery.*', 'portal.gallery.*', 'portal.galleries.*') && $this->routeGallery($request)?->public_id === $gallery;
        }

        // PaymentController::linked answers 404 for any other link and keeps the session.
        if ($request->routeIs('portal.linked.invoice.*')) {
            return true;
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

    /** A preview belongs to the password its studio member had when opening it. */
    private function previewWasRevoked(Request $request): bool
    {
        $by = $request->session()->get('portal_preview_by');

        return $by !== null
            && User::query()->find($by)?->credentialStamp() !== $request->session()->get('portal_preview_stamp');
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

<?php

namespace App\Portal\Http\Controllers;

use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\ClientDeepLink;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Notifications\NotificationService;
use App\Portal\Notifications\DeepLinkRenewed;
use App\Portal\Screens\DeepLinkDestination;
use App\Portal\Support\ReturnTo;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * The page a mail's button opens. The token sits in the URL fragment, so the
 * server never sees it on the GET: the page moves it into a POST body.
 */
class DeepLinkController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('DeepLink');
    }

    public function redeem(Request $request): BaseResponse
    {
        $token = $request->validate(['token' => ['required', 'string', 'size:64']])['token'];
        $link = ClientDeepLink::forToken($token);

        if ($link === null || ! $link->isUsable()) {
            $link?->isRenewable()
                ? $request->session()->put('portal_renew_link', $link->id)
                : $request->session()->forget('portal_renew_link');

            return Inertia::location('/link/abgelaufen');
        }

        if ($link->isInvoiceLinkTooOld()) {
            if ($this->signedInAs($request, $link)) {
                return Inertia::location(DeepLinkDestination::path($link));
            }

            if (Auth::guard('portal')->check()) {
                Auth::guard('portal')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                Inertia::clearHistory();
            }

            return Inertia::location('/anmelden'.ReturnTo::query(DeepLinkDestination::path($link)));
        }

        $this->signIn($request, $link);

        $link->forceFill(['last_used_at' => now()])->save();

        AuditLogger::record(
            event: 'portal.deep_link_used',
            context: ['contact' => $link->contact->public_id, 'ip' => $request->ip()],
            subject: $link->public_id,
            projectId: $link->case_id,
        );

        return Inertia::location(DeepLinkDestination::path($link));
    }

    public function expired(Request $request): Response
    {
        $link = $this->renewable($request);

        return Inertia::render('DeepLinkExpired', [
            'maskedEmail' => $link === null ? null : $this->mask($link->contact->email),
            'address' => $link === null ? null : StudioSettings::current()->clientAddress($link->case->addresseeCount()),
        ]);
    }

    public function renew(Request $request, IssueClientDeepLink $issue, NotificationService $notifications): RedirectResponse
    {
        $link = $this->renewable($request);

        if ($link === null) {
            return redirect('/link/abgelaufen');
        }

        $contact = $link->contact;
        $perLink = "deep-link-renew:{$link->public_id}";
        $perAddress = "deep-link-renew-mail:{$link->email_hash}";

        if (RateLimiter::tooManyAttempts($perLink, 1) || RateLimiter::tooManyAttempts($perAddress, 5)) {
            return redirect('/link/abgelaufen')->withErrors(['link' => __('portal.link_renew_limited')]);
        }

        RateLimiter::hit($perLink, 60);
        RateLimiter::hit($perAddress, 3600);

        $fresh = $issue($contact, $link->case, $link->target, $link->target_id);

        $notifications->send($contact, new DeepLinkRenewed($contact, $link->target, $fresh));

        AuditLogger::record(
            event: 'portal.deep_link_renewed',
            context: ['contact' => $contact->public_id, 'ip' => $request->ip()],
            subject: $link->public_id,
            projectId: $link->case_id,
        );

        return redirect('/link/abgelaufen')->with('status', __('portal.link_renewed'));
    }

    private function renewable(Request $request): ?ClientDeepLink
    {
        $link = ClientDeepLink::query()->find($request->session()->get('portal_renew_link'));

        return $link?->isRenewable() ? $link : null;
    }

    /** "an…@beispiel.de": enough to recognise the address, too little to harvest one. */
    private function mask(string $email): string
    {
        [$local, $domain] = explode('@', $email, 2) + [1 => ''];

        return mb_substr($local, 0, 2).'…@'.$domain;
    }

    private function signIn(Request $request, ClientDeepLink $link): void
    {
        $guard = Auth::guard('portal');
        $session = $request->session();

        // A sign-in the client already holds is worth more than the scoped one this link would give.
        $scope = $session->get('portal_scope_case');
        $gallery = $session->get('portal_scope_gallery');
        $invoice = $session->get('portal_scope_invoice');
        $narrowSession = $gallery !== null || $invoice !== null;
        $narrowLink = in_array($link->target, [DeepLinkTarget::Gallery, DeepLinkTarget::Invoice], true);
        $sameTarget = match (true) {
            ! $narrowSession => true,
            $gallery !== null => $link->target === DeepLinkTarget::Gallery && $link->target_id === $gallery,
            default => $link->target === DeepLinkTarget::Invoice && $link->target_id === $invoice,
        };
        $keep = $guard->id() === $link->contact_id
            && $session->get('portal_preview') !== true
            && ($scope === null || ($scope === $link->case->public_id && $sameTarget));

        if ($keep) {
            // A narrow gallery or invoice link must not extend a broader project session.
            $mayRefresh = $narrowSession || ! $narrowLink;

            if ($mayRefresh && ClientDeepLink::query()->find($session->get('portal_deep_link'))?->expires_at->lt($link->expires_at)) {
                $session->put('portal_deep_link', $link->id);
            } elseif (! $mayRefresh && $scope !== null) {
                $key = "{$link->target->value}:{$link->target_id}";
                $narrowLinks = $session->get('portal_narrow_links', []);
                $existing = ClientDeepLink::query()->find($narrowLinks[$key] ?? null);

                if ($existing === null || ! $existing->isUsable() || $existing->expires_at->lt($link->expires_at)) {
                    $narrowLinks[$key] = $link->id;
                    $session->put('portal_narrow_links', $narrowLinks);
                }
            }

            return;
        }

        $session->invalidate();
        Inertia::clearHistory();
        $guard->login($link->contact);
        $session->regenerate();

        $session->put('portal_session_started_at', now()->timestamp);
        $session->put('portal_scope_case', $link->case->public_id);
        $session->put('portal_session_via', 'deep_link');
        $session->put('portal_deep_link', $link->id);

        match ($link->target) {
            DeepLinkTarget::Gallery => $session->put('portal_scope_gallery', $link->target_id),
            DeepLinkTarget::Invoice => $session->put('portal_scope_invoice', $link->target_id),
            default => null,
        };
    }

    private function signedInAs(Request $request, ClientDeepLink $link): bool
    {
        return Auth::guard('portal')->id() === $link->contact_id
            && $request->session()->get('portal_scope_case') === null
            && $request->session()->get('portal_preview') !== true;
    }
}

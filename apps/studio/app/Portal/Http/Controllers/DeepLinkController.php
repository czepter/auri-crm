<?php

namespace App\Portal\Http\Controllers;

use App\Crm\Models\ClientDeepLink;
use App\Http\Controllers\Controller;
use App\Portal\Screens\DeepLinkDestination;
use App\Support\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
            return Inertia::location('/link/abgelaufen');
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

    public function expired(): Response
    {
        return Inertia::render('DeepLinkExpired');
    }

    private function signIn(Request $request, ClientDeepLink $link): void
    {
        $guard = Auth::guard('portal');
        $session = $request->session();

        // A sign-in the client already holds is worth more than the scoped one this link would give.
        $scope = $session->get('portal_scope_case');
        $keep = $guard->id() === $link->contact_id
            && $session->get('portal_preview') !== true
            && ($scope === null || $scope === $link->case->public_id);

        if ($keep) {
            return;
        }

        $session->invalidate();
        $guard->login($link->contact);
        $session->regenerate();

        $session->put('portal_session_started_at', now()->timestamp);
        $session->put('portal_scope_case', $link->case->public_id);
        $session->put('portal_session_via', 'deep_link');
        $session->put('portal_deep_link', $link->id);
    }
}

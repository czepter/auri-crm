<?php

namespace App\Portal\Http\Controllers;

use App\Gallery\Support\GalleryVisitor;
use App\Http\Controllers\Controller;
use App\Portal\Actions\ConsumeClientAccess;
use App\Portal\Actions\RequestClientAccess;
use App\Portal\Models\ClientAccess;
use App\Portal\Support\ReturnTo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class MagicLinkController extends Controller
{
    public function create(Request $request): Response
    {
        return Inertia::render('Login', [
            'returnTo' => ReturnTo::sanitize($request->query(ReturnTo::PARAM)),
            // AURIC-122: set for one request after a dead link, so the page
            // offers a new one instead of asking for the address.
            'renewToken' => $request->session()->get('renew_token'),
        ]);
    }

    /**
     * Always the same answer. Whether the address is known, whether a link was
     * sent, whether a limit was hit — none of it reaches the response, because
     * any of it would turn this form into a way of asking the studio who its
     * clients are.
     */
    public function store(Request $request, RequestClientAccess $issue): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        $issue($validated['email'], $request->ip(), ReturnTo::sanitize($request->input(ReturnTo::PARAM)));

        return back()->with('status', __('portal.link_sent'));
    }

    /** Same uniform answer as store(): whether the dead token was ever real is not this response's to say. */
    public function renew(Request $request, string $token, RequestClientAccess $issue): RedirectResponse
    {
        $returnTo = ReturnTo::sanitize($request->input(ReturnTo::PARAM));

        $issue->renew($token, $request->ip(), $returnTo);

        return redirect('/anmelden'.ReturnTo::query($returnTo))->with('status', __('portal.link_renewed'));
    }

    public function consume(Request $request, string $token, ConsumeClientAccess $consume): RedirectResponse
    {
        $access = $consume($token, $request->ip());
        $returnTo = ReturnTo::sanitize($request->query(ReturnTo::PARAM));

        if ($access === null) {
            return redirect('/anmelden'.ReturnTo::query($returnTo))->with('renew_token', $token);
        }

        if ($access->gallery_id !== null) {
            return $this->enterGallery($request, $access);
        }

        // Whatever session this browser was holding is not this link's. Kept
        // it would carry the previous contact's `portal_preview` flag into a
        // real client's session.
        $request->session()->invalidate();

        Auth::guard('portal')->login($access->contact);

        // A fresh session id, so a token that was ever visible in a URL bar,
        // a proxy log or a referrer cannot be replayed against the session it
        // created.
        $request->session()->regenerate();

        // P-05 (#224): what "sign out on every device" measures a session
        // against — see EnsureAudience::sessionWasEnded().
        $request->session()->put('portal_session_started_at', now()->timestamp);
        $request->session()->put('portal_session_via', 'sign_in');

        // P-09 (#228): a studio member looking at what a client sees. Marked
        // on the session, refused every write by EnsureAudience, and worn as
        // a banner on every screen so nobody forgets which one they are in.
        if ($access->isPreview()) {
            $request->session()->put('portal_preview', true);
        }

        return redirect($returnTo ?? '/');
    }

    /** A gallery link opens that gallery and nothing else: no login, only a grant in the session. */
    private function enterGallery(Request $request, ClientAccess $access): RedirectResponse
    {
        $path = "/galerien/{$access->gallery->public_id}";

        if (Auth::guard('portal')->id() === $access->contact_id) {
            return redirect($path);
        }

        $request->session()->invalidate();
        $request->session()->regenerate();
        $request->session()->put(GalleryVisitor::grantKey($access->gallery), [
            'contact' => $access->contact_id,
            'at' => now()->timestamp,
        ]);

        return redirect($path);
    }

    /** P-09 (#228): ends a preview, touching none of the client's own sessions. */
    public function leavePreview(Request $request): RedirectResponse
    {
        return $this->destroy($request);
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('portal')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/anmelden');
    }
}

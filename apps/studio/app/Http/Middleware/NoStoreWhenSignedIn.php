<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** A browser answers Back from its cache after sign-out unless it was told to keep nothing. */
class NoStoreWhenSignedIn
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // A rendered view names no type until Symfony prepares it, the 404 page among them.
        $page = $response->headers->has('X-Inertia')
            || str_starts_with($response->headers->get('Content-Type') ?? 'text/html', 'text/html');

        if ($page && (Auth::guard('staff')->check() || Auth::guard('portal')->check())) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}

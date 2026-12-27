<?php

namespace App\Integration\Mcp;

use App\Support\RequestId;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * A tool call is an api call. The MCP server used to be its own Node process
 * and reached routes/api.php over a socket; it now runs inside the same
 * container, and this is what took the socket's place — a request through
 * this app's own HTTP kernel, onto the very route an outside integration
 * would have called.
 *
 * Not a shortcut to the Actions behind those routes, and not an Eloquent
 * query: `audience:api`, `scope:` and `idempotent` are middleware, so only a
 * real request through the router runs them. That is what keeps a tool from
 * reaching further than the token behind it, and what keeps the audit log
 * complete.
 *
 * The bearer travels with it. Over HTTP that is whichever token opened the
 * MCP session (a staff user's own OAuth token, or an ApiToken); over stdio
 * there is no such request, and config('services.mcp.token') is the token
 * the process was started with.
 */
class ApiCall
{
    public function __construct(private readonly Kernel $kernel) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     */
    public function __invoke(string $method, string $path, array $payload = [], array $headers = []): Response
    {
        $outer = app()->bound('request') ? app('request') : null;
        $outerRequest = $outer instanceof Request ? $outer : null;
        $bearer = $outerRequest?->bearerToken() ?? config('services.mcp.token');
        $previousRequestId = RequestId::current();
        $forwardedRequestId = $previousRequestId ?? $outerRequest?->headers->get('X-Request-Id');
        $wasSilent = Context::get('silent_write');

        // "true"/"false", not http_build_query's 1/0: the api surface
        // validates its boolean filters as `in:true,false`, because Laravel's
        // own boolean rule refuses the literal "false" a query string carries.
        $query = $method === 'GET'
            ? array_map(
                fn (mixed $value): mixed => is_bool($value) ? ($value ? 'true' : 'false') : $value,
                array_filter($payload, fn (mixed $value): bool => $value !== null),
            )
            : [];

        $server = ['HTTP_ACCEPT' => 'application/json'];

        if ($outerRequest !== null) {
            $server['REMOTE_ADDR'] = $outerRequest->server->get('REMOTE_ADDR', '127.0.0.1');
            $server['HTTP_USER_AGENT'] = (string) $outerRequest->headers->get('User-Agent', '');
        }

        $request = Request::create(
            uri: '/api'.$path.($query === [] ? '' : '?'.http_build_query($query)),
            method: $method,
            server: $server,
            content: $method === 'GET' ? null : json_encode($payload, JSON_THROW_ON_ERROR),
        );

        $request->headers->set('Content-Type', 'application/json');

        if ($outerRequest !== null) {
            if ($outerRequest->headers->has('X-Forwarded-For')) {
                $request->headers->set('X-Forwarded-For', (string) $outerRequest->headers->get('X-Forwarded-For'));
            }

            $outerRequest->headers->has('User-Agent')
                ? $request->headers->set('User-Agent', (string) $outerRequest->headers->get('User-Agent'))
                : $request->headers->remove('User-Agent');
        }

        if ($forwardedRequestId !== null) {
            $request->headers->set('X-Request-Id', $forwardedRequestId);
        }

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        if ($bearer !== null) {
            $request->headers->set('Authorization', 'Bearer '.$bearer);
        }

        if ($outerRequest !== null
            && $outerRequest->attributes->get('api_token_charged') === true
            && $outerRequest->bearerToken() === $bearer) {
            $outerRequest->attributes->remove('api_token_charged');
            $request->attributes->set('api_token_charged', true);
        }

        Context::forget('silent_write');

        // A guard caches the request it was resolved with, so the api guard
        // has to be dropped on the way in — otherwise the sub-request is
        // authenticated as whoever opened the MCP session rather than by its
        // own header — and again on the way out, so the outer request gets
        // its own guard back.
        Auth::forgetGuards();

        try {
            $response = $this->kernel->handle($request);

            if ($outerRequest !== null && $request->attributes->get('api_token_audited') === true) {
                $outerRequest->attributes->set('api_token_audited', true);
            }

            return $response;
        } finally {
            $wasSilent === true ? Context::add('silent_write', true) : Context::forget('silent_write');
            RequestId::set($previousRequestId);
            $previousRequestId !== null
                ? Log::withContext(['request_id' => $previousRequestId])
                : Log::withoutContext(['request_id']);

            if ($outerRequest !== null) {
                app()->instance('request', $outerRequest);
                Facade::clearResolvedInstance('request');
            }

            Auth::forgetGuards();
        }
    }
}

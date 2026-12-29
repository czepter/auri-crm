<?php

namespace App\Support\Observability;

use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Integration\RequestIntegration;

/**
 * F-11's `before_send` hook (config/sentry.php). `send_default_pii => false`
 * already keeps Sentry's own RequestIntegration from attaching cookies, an
 * IP address, or unredacted Authorization/Cookie/Proxy-Authorization/
 * Set-Cookie headers — this covers what that doesn't: fields inside the
 * request body, a signed URL's signature, and anything email-shaped,
 * wherever an event happens to carry them.
 *
 * Proven against a constructed Event in
 * tests/Feature/Observability/ScrubSensitiveDataTest.php, per F-11's
 * acceptance criterion — an assertion-free implementation was explicitly
 * ruled insufficient.
 */
class ScrubSensitiveData
{
    private const REDACTED = '[Filtered]';

    /** Field names redacted wherever they appear in request data or extra context. */
    private const SENSITIVE_FIELDS = [
        'password',
        'password_confirmation',
        'current_password',
        'view_password',
        'totp', 'totp_code', 'two_factor_code', 'one_time_password', 'otp',
        'recovery_code', 'recovery_codes',
        'pin', 'download_pin', 'code',
        'pass', 'guest_pass',
        'token',
        'secret', 'api_key',
    ];

    /** @see RequestIntegration::DEFAULT_SENSITIVE_HEADERS */
    private const SENSITIVE_HEADERS = ['authorization', 'cookie', 'proxy-authorization', 'set-cookie', 'x-guest-pass', 'x-download-pass', 'x-studio-preview'];

    public function __invoke(Event $event, ?EventHint $hint = null): ?Event
    {
        $request = $event->getRequest();

        if ($request !== []) {
            $event->setRequest($this->scrubRequest($request));
        }

        $event->setExtra($this->scrubFields($event->getExtra()));

        $tags = $event->getTags();

        if ($tags !== []) {
            $event->setTags(array_map(
                fn (string $value) => $this->scrubUrl($value),
                $tags,
            ));
        }

        foreach ($event->getContexts() as $name => $context) {
            if (is_array($context)) {
                $event->setContext($name, $this->scrubFields($context));
            }
        }

        if ($event->getMessage() !== null) {
            $event->setMessage($this->scrubUrl($event->getMessage()), $event->getMessageParams(), $event->getMessageFormatted() === null ? null : $this->scrubUrl($event->getMessageFormatted()));
        }

        if ($event->getTransaction() !== null) {
            $event->setTransaction($this->scrubUrl($event->getTransaction()));
        }

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue($this->scrubUrl($exception->getValue()));
        }

        $event->setBreadcrumb(array_map(
            fn (Breadcrumb $crumb) => $this->scrubBreadcrumb($crumb),
            $event->getBreadcrumbs(),
        ));

        $user = $event->getUser();

        if ($user !== null && $user->getEmail() !== null) {
            $user->setEmail(self::REDACTED);
        }

        return $event;
    }

    private function scrubRequest(array $request): array
    {
        if (isset($request['headers']) && is_array($request['headers'])) {
            $request['headers'] = $this->scrubHeaders($request['headers']);
        }

        if (isset($request['cookies'])) {
            $request['cookies'] = self::REDACTED;
        }

        if (isset($request['url']) && is_string($request['url'])) {
            $request['url'] = $this->scrubUrl($request['url']);
        }

        if (isset($request['query_string']) && is_string($request['query_string'])) {
            $request['query_string'] = $this->scrubUrl($request['query_string']);
        }

        if (isset($request['data']) && is_array($request['data'])) {
            $request['data'] = $this->scrubFields($request['data']);
        }

        return $request;
    }

    private function scrubHeaders(array $headers): array
    {
        foreach ($headers as $name => $value) {
            if (in_array(strtolower((string) $name), self::SENSITIVE_HEADERS, true)) {
                $headers[$name] = self::REDACTED;
            } elseif (is_string($value)) {
                $headers[$name] = $this->scrubUrl($value);
            } elseif (is_array($value)) {
                $headers[$name] = array_map(fn ($line) => is_string($line) ? $this->scrubUrl($line) : $line, $value);
            }
        }

        return $headers;
    }

    /**
     * Laravel signed URLs carry the proof in `signature`; the gallery's mail,
     * preview and pass links carry theirs in a query key or a path segment.
     * Referer and the message text repeat them, so every string that can hold
     * a URL goes through here.
     */
    private function scrubUrl(string $value): string
    {
        // A key written as %70ass or pass%5B%5D is still `pass` / `pass[]` to the server.
        $value = preg_replace_callback(
            '/%(4[1-9A-F]|5[0-9ABD]|6[1-9A-F]|7[0-9A])/i',
            fn (array $match) => chr((int) hexdec($match[1])),
            $value,
        ) ?? $value;

        $value = preg_replace(
            '/(^|[?&])(signature|expires|bestaetigung|preview|pass|token|code)((?:\[[^\]]*\])?)=[^&#\s"\']*/i',
            '$1$2$3='.self::REDACTED,
            $value,
        ) ?? $value;

        $value = preg_replace(
            '#(/download-mail/|/downloads/|/download/mail/|/download/email/|/gast/email/|/preview/|/zugang/|/fragebogen/|/einladung/|/passwort/neu/|/e-mail-bestaetigen/)[^/?\#\s"\']+#i',
            '$1'.self::REDACTED,
            $value,
        ) ?? $value;

        $value = preg_replace(
            '#(/angebot/)[^/?\#\s"\']+(?=/teilen(?:[/?\#\s"\']|$))#i',
            '$1'.self::REDACTED,
            $value,
        ) ?? $value;

        $value = preg_replace(
            '#(/kalender/)[^/?\#\s"\']+(?=/shootings\.ics(?:[?\#\s"\']|$))#i',
            '$1'.self::REDACTED,
            $value,
        ) ?? $value;

        return preg_replace(
            '#(/download/)(?:[0-9a-f]{64}(?=[/?\#\s"\']|$)|(?!(?:link|bild|pin|email|vorbereiten|mail)(?:[/?\#\s"\']|$))[^/?\#\s"\']+(?=/?(?:[?\#\s"\']|$)))#i',
            '$1'.self::REDACTED,
            $value,
        ) ?? $value;
    }

    private function scrubBreadcrumb(Breadcrumb $crumb): Breadcrumb
    {
        if ($crumb->getMessage() !== null) {
            $crumb = $crumb->withMessage($this->scrubUrl($crumb->getMessage()));
        }

        foreach ($this->scrubFields($crumb->getMetadata()) as $name => $value) {
            $crumb = $crumb->withMetadata($name, $value);
        }

        return $crumb;
    }

    private function scrubFields(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->scrubFields($value);

                continue;
            }

            if (is_string($value)) {
                $data[$key] = $value = $this->scrubUrl($value);
            }

            $name = strtolower((string) $key);

            if (in_array($name, self::SENSITIVE_FIELDS, true)
                || str_contains($name, 'email')
                || (is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL))) {
                $data[$key] = self::REDACTED;
            }
        }

        return $data;
    }
}

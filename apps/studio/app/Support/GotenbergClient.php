<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;

/**
 * The one place that talks to the `gotenberg` Compose service (M-01;
 * docker-compose.yml). Chromium's HTML-to-PDF conversion form takes a
 * multipart upload named `index.html` — see
 * https://gotenberg.dev/docs/routes#html-file-into-pdf-route.
 *
 * Nothing else in the app calls Http against Gotenberg directly, which is
 * what lets a test mock this one boundary (Http::fake()) rather than every
 * caller of it. Lives beside AuditLogger in App\Support rather than under
 * a domain: quotes, invoices and E-04's timeline PDF all call it.
 */
class GotenbergClient
{
    public function __construct(private readonly string $baseUrl = '') {}

    public function htmlToPdf(string $html): string
    {
        $url = $this->baseUrl ?: config('services.gotenberg.url');

        // Gotenberg defaults to US Letter; the @page rule in the document sets
        // the margins and wins through preferCssPageSize.
        return Http::asMultipart()
            ->connectTimeout(5)
            ->timeout(60)
            ->attach('files', $html, 'index.html')
            ->attach('paperWidth', '8.27')
            ->attach('paperHeight', '11.7')
            ->attach('preferCssPageSize', 'true')
            ->post(rtrim($url, '/').'/forms/chromium/convert/html')
            ->throw()
            ->body();
    }
}

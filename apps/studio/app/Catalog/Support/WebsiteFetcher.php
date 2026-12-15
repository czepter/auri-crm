<?php

namespace App\Catalog\Support;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/** Fetches a URL a user typed, so every hop is held to a public address. */
class WebsiteFetcher
{
    private const MAX_BYTES = 2_000_000;

    private const MAX_REDIRECTS = 3;

    public function __invoke(string $url): string
    {
        // Umlaut domains: the pinned name has to be the one curl looks up.
        $url = preg_replace_callback('~^(https?://)([^/:?#\[\]@]+)(?=[/:?#]|$)~i', fn (array $m) => $m[1].(idn_to_ascii($m[2]) ?: $m[2]), $url);

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            [$host, $port, $ip] = $this->resolve($url);

            $buffer = Utils::streamFor('');
            // A short write aborts the transfer, so an oversized page is never held in memory.
            $sink = FnStream::decorate($buffer, [
                'write' => fn (string $chunk) => $buffer->getSize() + strlen($chunk) > self::MAX_BYTES ? 0 : $buffer->write($chunk),
            ]);

            try {
                $response = Http::connectTimeout(5)->timeout(10)->withOptions([
                    'allow_redirects' => false,
                    'sink' => $sink,
                    'proxy' => '',
                    // Pinned to the checked address, or a second DNS answer could point inward.
                    'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]],
                ])->get($url);
            } catch (ConnectionException) {
                $this->fail('Seite nicht erreichbar.');
            }

            if ($response->redirect() && $response->header('Location') !== '') {
                $url = (string) UriResolver::resolve(new Uri($url), new Uri($response->header('Location')));

                continue;
            }

            if (! $response->successful() || strlen($response->body()) > self::MAX_BYTES) {
                $this->fail('Seite nicht erreichbar.');
            }

            return $response->body();
        }

        $this->fail('Seite nicht erreichbar.');
    }

    /** @return array{string, int, string} */
    private function resolve(string $url): array
    {
        $parts = parse_url($url) ?: [];
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? '';

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            $this->fail('Adresse nicht erlaubt.');
        }

        $literal = trim($host, '[]');
        $ips = filter_var($literal, FILTER_VALIDATE_IP)
            ? [$literal]
            : array_map(fn (array $record) => $record['ip'] ?? $record['ipv6'], @dns_get_record($host, DNS_A | DNS_AAAA) ?: []);

        if ($ips === []) {
            $this->fail('Seite nicht erreichbar.');
        }

        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                $this->fail('Adresse nicht erlaubt.');
            }
        }

        return [$host, $parts['port'] ?? ($scheme === 'https' ? 443 : 80), $ips[0]];
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['url' => $message]);
    }
}

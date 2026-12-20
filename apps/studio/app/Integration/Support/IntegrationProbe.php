<?php

namespace App\Integration\Support;

use App\Integration\Enums\IntegrationKind;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** The cheapest authenticated read each provider offers. */
class IntegrationProbe
{
    /** @return array{0: string, 1: string}|null [code, message], null when the key works */
    public function __invoke(ResolvedIntegration $integration): ?array
    {
        try {
            $response = $this->request($integration);
        } catch (ConnectionException) {
            return ['unreachable', 'Anbieter nicht erreichbar'];
        }

        return match (true) {
            $response->successful() => null,
            in_array($response->status(), [401, 403], true) => ['unauthorized', 'Schlüssel abgelehnt'],
            default => ['http_'.$response->status(), 'Anbieter antwortet mit '.$response->status()],
        };
    }

    private function request(ResolvedIntegration $integration): Response
    {
        $http = Http::timeout(10)->acceptJson();

        return match ($integration->kind) {
            IntegrationKind::Ai => $this->ai($http, $integration),
            IntegrationKind::WhatsappZernio => $http->withToken($integration->secret())->get('https://zernio.com/api/v1/accounts'),
        };
    }

    private function ai(PendingRequest $http, ResolvedIntegration $integration): Response
    {
        return match ($integration->config['provider'] ?? 'anthropic') {
            'openai' => $http->withToken($integration->secret())->get('https://api.openai.com/v1/models'),
            'mistral' => $http->withToken($integration->secret())->get('https://api.mistral.ai/v1/models'),
            default => $http->withHeaders(['x-api-key' => $integration->secret(), 'anthropic-version' => '2023-06-01'])
                ->get('https://api.anthropic.com/v1/models'),
        };
    }
}

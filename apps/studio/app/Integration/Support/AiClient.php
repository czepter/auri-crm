<?php

namespace App\Integration\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * One completion per call, built from the studio's own key. Fixed hosts
 * only: a free base URL would let a studio point the server anywhere.
 */
class AiClient
{
    public const PROVIDERS = ['anthropic', 'openai', 'mistral'];

    public const MODELS = [
        'anthropic' => ['claude-sonnet-5-5', 'claude-haiku-5-5'],
        'openai' => ['gpt-5', 'gpt-5-mini'],
        'mistral' => ['mistral-large-latest', 'mistral-small-latest'],
    ];

    private const MAX_TOKENS = 1024;

    /** @throws AiUnavailable */
    public function complete(ResolvedIntegration $integration, string $system, string $prompt): string
    {
        $provider = $integration->config['provider'] ?? 'anthropic';
        $model = ($integration->config['model'] ?? null) ?: self::MODELS[$provider][0] ?? self::MODELS['anthropic'][0];
        $http = Http::timeout(20)->acceptJson()
            ->retry(2, 500, fn ($e) => $e instanceof ConnectionException || ($e->response?->serverError() ?? false) || $e->response?->status() === 429, throw: false);

        try {
            $response = $provider === 'anthropic'
                ? $this->anthropic($http, $integration, $model, $system, $prompt)
                : $this->chat($http, $integration, $provider, $model, $system, $prompt);
        } catch (ConnectionException) {
            throw new AiUnavailable('unreachable');
        }

        if (in_array($response->status(), [401, 403], true)) {
            throw new AiUnavailable('unauthorized');
        }

        $text = $provider === 'anthropic'
            ? $response->json('content.0.text')
            : $response->json('choices.0.message.content');

        if (! $response->successful() || ! is_string($text) || trim($text) === '') {
            throw new AiUnavailable('http_'.$response->status());
        }

        return trim($text);
    }

    private function anthropic(PendingRequest $http, ResolvedIntegration $integration, string $model, string $system, string $prompt): Response
    {
        return $http->withHeaders(['x-api-key' => $integration->secret(), 'anthropic-version' => '2023-06-01'])
            ->post('https://api.anthropic.com/v1/messages', [
                'model' => $model,
                'max_tokens' => self::MAX_TOKENS,
                'system' => $system,
                'messages' => [['role' => 'user', 'content' => $prompt]],
            ]);
    }

    private function chat(PendingRequest $http, ResolvedIntegration $integration, string $provider, string $model, string $system, string $prompt): Response
    {
        $url = $provider === 'mistral' ? 'https://api.mistral.ai/v1/chat/completions' : 'https://api.openai.com/v1/chat/completions';

        return $http->withToken($integration->secret())->post($url, [
            'model' => $model,
            ($provider === 'openai' ? 'max_completion_tokens' : 'max_tokens') => self::MAX_TOKENS,
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $prompt]],
        ]);
    }
}

<?php

namespace App\Integration\Actions;

use App\Integration\Enums\IntegrationKind;
use App\Integration\Enums\IntegrationStatus;
use App\Integration\Models\StudioIntegration;
use App\Integration\Support\AiClient;
use App\Integration\Support\AiUnavailable;
use App\Models\StudioSettings;
use App\Support\DraftImprovement;
use App\Support\DraftImprover;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * AURIC-173. The provider sees the text with every fact masked as a
 * placeholder and never sends anything itself. Any placeholder lost, added
 * or repeated, or any digit appearing, keeps the original text.
 */
class ImproveDraft implements DraftImprover
{
    private const PLACEHOLDER = '/\{[^{}]+\}/u';

    // URLs and mail addresses first: their digits must not be masked separately.
    private const FACT = '/https?:\/\/\S+|[^\s@]+@[^\s@]+\.[^\s@]+|\d(?:[\d.,:\/-]*\d)?/u';

    public function __construct(private ResolveIntegration $resolve, private AiClient $client) {}

    public function __invoke(string $studioId, string $text): DraftImprovement
    {
        $integration = StudioIntegration::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $studioId)->where('kind', IntegrationKind::Ai)->first();

        if (! $integration?->enabled || $integration->status === IntegrationStatus::Error) {
            return new DraftImprovement($text, false, DraftImprovement::UNAVAILABLE);
        }

        try {
            $resolved = ($this->resolve)($studioId, IntegrationKind::Ai);
        } catch (Throwable) {
            $resolved = null;
        }

        if ($resolved === null) {
            return new DraftImprovement($text, false, DraftImprovement::UNAVAILABLE);
        }

        [$masked, $facts] = self::mask($text);

        try {
            $answer = $this->client->complete($resolved, $this->system(), $masked);
        } catch (AiUnavailable $e) {
            Log::warning('AI draft improvement unavailable.', ['code' => $e->getMessage(), 'provider' => $resolved->config['provider'] ?? null]);

            if ($e->getMessage() === 'unauthorized') {
                $integration->recordCheck('unauthorized', 'Schlüssel abgelehnt');
            }

            return new DraftImprovement($text, false, DraftImprovement::UNAVAILABLE);
        }

        if (! self::keepsFacts($masked, $answer)) {
            return new DraftImprovement($text, false, DraftImprovement::REJECTED);
        }

        return new DraftImprovement(strtr($answer, $facts), true);
    }

    /** @return array{0: string, 1: array<string, string>} the masked text and token => fact */
    public static function mask(string $text): array
    {
        $facts = [];
        $masked = preg_replace_callback(self::FACT, function (array $match) use (&$facts) {
            $token = '{#'.(count($facts) + 1).'}';
            $facts[$token] = $match[0];

            return $token;
        }, $text);

        return [$masked, $facts];
    }

    public static function keepsFacts(string $masked, string $answer): bool
    {
        $placeholders = function (string $s): array {
            preg_match_all(self::PLACEHOLDER, $s, $m);
            sort($m[0]);

            return $m[0];
        };

        return $placeholders($masked) === $placeholders($answer)
            && ! preg_match('/\d/', (string) preg_replace(self::PLACEHOLDER, '', $answer));
    }

    private function system(): string
    {
        $address = StudioSettings::current()->client_register === 'formal' ? 'Sie' : 'du';

        return <<<PROMPT
            Du überarbeitest den Text einer E-Mail, die ein Fotostudio an seine Kunden schickt. Er soll natürlich und persönlich klingen, freundlich und knapp, auf Deutsch, Anrede „{$address}“.
            Begriffe in geschweiften Klammern wie {Vorname} oder {#1} sind Platzhalter. Übernimm jeden genau so oft und unverändert, füge keine hinzu.
            Schreib keine Ziffern, Daten, Uhrzeiten, Preise, Beträge, Links oder Adressen dazu und erfinde keine Fakten. Ändere nichts an Terminen oder Bedingungen.
            Keine Anrede am Anfang und keinen Gruß am Ende, die setzt das Studio selbst.
            Antworte nur mit dem überarbeiteten Text.
            PROMPT;
    }
}

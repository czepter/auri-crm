<?php

namespace App\Integration\Support;

use App\Integration\Enums\IntegrationKind;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * AES-256-GCM under the installation KEK. The AAD binds every ciphertext to
 * its studio and kind, so a row copied into another studio does not decrypt.
 */
class IntegrationCipher
{
    /** @var array<int, string> version => 32-byte key, newest first */
    private array $keys;

    public function __construct(?string $kek)
    {
        $this->keys = self::parse((string) $kek);
    }

    public static function fromConfig(): self
    {
        return new self(config('integrations.kek'));
    }

    public function configured(): bool
    {
        return $this->keys !== [];
    }

    public function currentVersion(): int
    {
        $this->ensureConfigured();

        return array_key_first($this->keys);
    }

    /** @return array{ciphertext: string, nonce: string, version: int} */
    public function encrypt(#[\SensitiveParameter] string $plaintext, string $studioId, IntegrationKind $kind): array
    {
        $version = $this->currentVersion();
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $this->keys[$version], OPENSSL_RAW_DATA, $nonce, $tag, self::aad($studioId, $kind));

        if ($ciphertext === false) {
            throw new RuntimeException('Integration secret could not be encrypted.');
        }

        return ['ciphertext' => base64_encode($ciphertext.$tag), 'nonce' => base64_encode($nonce), 'version' => $version];
    }

    public function decrypt(string $ciphertext, string $nonce, int $version, string $studioId, IntegrationKind $kind): string
    {
        $this->ensureConfigured();
        $key = $this->keys[$version] ?? throw new RuntimeException("Integration KEK version {$version} is not configured.");
        $raw = base64_decode($ciphertext, true) ?: '';

        $plaintext = openssl_decrypt(
            substr($raw, 0, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
            base64_decode($nonce, true) ?: '', substr($raw, -16), self::aad($studioId, $kind),
        );

        if ($plaintext === false) {
            throw new RuntimeException('Integration secret could not be decrypted.');
        }

        return $plaintext;
    }

    /** @return array{ciphertext: string, nonce: string, version: int} */
    public function reseal(string $ciphertext, string $nonce, int $version, string $studioId, IntegrationKind $kind): array
    {
        return $this->encrypt($this->decrypt($ciphertext, $nonce, $version, $studioId, $kind), $studioId, $kind);
    }

    private static function aad(string $studioId, IntegrationKind $kind): string
    {
        return $studioId.'|'.$kind->value;
    }

    private function ensureConfigured(): void
    {
        if (! $this->configured()) {
            throw new IntegrationsNotConfigured;
        }
    }

    /** @return array<int, string> */
    private static function parse(string $kek): array
    {
        $keys = [];

        foreach (array_filter(array_map('trim', explode(',', $kek))) as $entry) {
            [$version, $encoded] = preg_match('/^(\d+):(.+)$/', $entry, $m) ? [(int) $m[1], $m[2]] : [1, $entry];
            $key = base64_decode(str_starts_with($encoded, 'base64:') ? substr($encoded, 7) : $encoded, true);

            // Malformed reads as unset: the feature reports "not configured"
            // instead of taking every request that touches it down.
            if ($key === false || strlen($key) !== 32) {
                Log::error('INTEGRATIONS_KEK is malformed; integrations stay unconfigured.', ['version' => $version]);

                return [];
            }

            $keys[$version] = $key;
        }

        krsort($keys);

        return $keys;
    }
}

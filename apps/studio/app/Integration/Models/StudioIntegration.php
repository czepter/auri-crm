<?php

namespace App\Integration\Models;

use App\Concerns\BelongsToTenant;
use App\Integration\Enums\IntegrationKind;
use App\Integration\Enums\IntegrationStatus;
use Illuminate\Database\Eloquent\Model;

class StudioIntegration extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $hidden = ['secret_ciphertext', 'secret_nonce'];

    protected function casts(): array
    {
        return [
            'kind' => IntegrationKind::class,
            'status' => IntegrationStatus::class,
            'enabled' => 'boolean',
            'config' => 'array',
            'status_checked_at' => 'immutable_datetime',
        ];
    }

    public function hasSecret(): bool
    {
        return $this->secret_ciphertext !== null;
    }

    /**
     * The result of a connection test, the daily check, or a provider
     * refusing the key in operation (a 401 from 152's or 154's client).
     * The message is ours, never the provider's body: a body may echo the key.
     */
    public function recordCheck(?string $errorCode = null, ?string $error = null): void
    {
        $this->forceFill([
            'status' => $errorCode === null ? IntegrationStatus::Connected : IntegrationStatus::Error,
            'status_checked_at' => now(),
            'status_error_code' => $errorCode,
            'status_error' => $error,
        ])->save();
    }
}

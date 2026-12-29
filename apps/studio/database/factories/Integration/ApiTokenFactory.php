<?php

namespace Database\Factories\Integration;

use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApiToken>
 */
class ApiTokenFactory extends Factory
{
    protected $model = ApiToken::class;

    public function definition(): array
    {
        return [
            'name' => fake()->words(2, true),
            'scopes' => [Capability::ManageContacts->value],
            'rate_limit_per_minute' => 60,
            'user_id' => fn () => User::query()->where('role', StaffRole::Admin->value)->value('id')
                ?? User::factory()->create(['role' => StaffRole::Admin])->id,
        ];
    }

    public function legacy(): static
    {
        return $this->state(fn () => ['user_id' => null]);
    }

    public function withScopes(Capability ...$capabilities): static
    {
        return $this->state(fn () => ['scopes' => array_map(fn (Capability $c) => $c->value, $capabilities)]);
    }

    public function revoked(): static
    {
        return $this->state(fn () => ['revoked_at' => now()]);
    }
}

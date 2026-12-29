<?php

namespace App\Integration\Console\Commands;

use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * I-01's minting path from the console; the studio mints through
 * App\Staff\Http\Controllers\ApiTokenController. The plaintext secret is
 * shown exactly this one time (Sanctum never stores it).
 */
class CreateApiTokenCommand extends Command
{
    protected $signature = 'api-token:create
        {name : A label for who or what holds this token}
        {--scope=* : One or more App\Enums\Capability values this token may reach}
        {--user= : Public ID or email of the staff user owning this token (defaults to the sole active admin)}
        {--rate-limit=60 : Requests per minute this token is allowed}';

    protected $description = 'Mints a new ApiToken machine credential on the api surface and prints its plaintext secret once.';

    public function handle(): int
    {
        $owner = $this->resolveOwner();

        if ($owner === null) {
            return self::FAILURE;
        }

        $scopes = $this->option('scope');

        foreach ($scopes as $scope) {
            if (Capability::tryFrom($scope) === null) {
                $known = implode(', ', array_map(fn (Capability $c) => $c->value, Capability::cases()));
                $this->error("Unknown capability scope \"{$scope}\". Known scopes: {$known}.");

                return self::FAILURE;
            }
        }

        $disallowed = array_values(array_filter(
            $scopes,
            fn (string $scope) => ! $owner->role->allows(Capability::from($scope)),
        ));

        if ($disallowed !== []) {
            $this->error("Scopes exceed role \"{$owner->role->value}\": ".implode(', ', $disallowed).'.');

            return self::FAILURE;
        }

        $token = ApiToken::create([
            'name' => $this->argument('name'),
            'scopes' => $scopes,
            'rate_limit_per_minute' => (int) $this->option('rate-limit'),
            'user_id' => $owner->id,
        ]);

        $plainTextToken = $token->createToken($token->name)->plainTextToken;

        $this->info("Created ApiToken \"{$token->name}\" ({$token->public_id}).");
        $this->line("Token (shown once): {$plainTextToken}");

        return self::SUCCESS;
    }

    private function resolveOwner(): ?User
    {
        $userOption = $this->option('user');

        if (is_string($userOption) && trim($userOption) !== '') {
            $identifier = trim($userOption);
            $user = User::query()
                ->where('public_id', $identifier)
                ->orWhereRaw('lower(email) = ?', [mb_strtolower($identifier)])
                ->first();

            if ($user === null) {
                $this->error("No staff user found for \"{$identifier}\".");
            }

            return $user;
        }

        $admins = User::query()->where('role', StaffRole::Admin->value)->get();

        if ($admins->count() === 0) {
            $this->error('No active admin user found. Specify --user or create an admin first.');

            return null;
        }

        if ($admins->count() > 1) {
            $this->error('Multiple active admin users found. Specify --user explicitly.');

            return null;
        }

        return $admins->first();
    }
}

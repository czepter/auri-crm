<?php

use App\Enums\StaffRole;
use App\Integration\Enums\IntegrationKind;
use App\Integration\Enums\IntegrationStatus;
use App\Integration\Models\StudioIntegration;
use App\Integration\Support\IntegrationCipher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['integrations.kek' => 'base64:'.base64_encode(random_bytes(32))]);
    Http::preventStrayRequests();
});

function connectAi(): void
{
    $sealed = IntegrationCipher::fromConfig()->encrypt('sk-panel-test-key-4321', config('tenancy.tenant_id'), IntegrationKind::Ai);
    StudioIntegration::query()->create([
        'kind' => IntegrationKind::Ai,
        'enabled' => true,
        'config' => ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5'],
        'secret_ciphertext' => $sealed['ciphertext'],
        'secret_nonce' => $sealed['nonce'],
        'secret_key_version' => $sealed['version'],
        'secret_last4' => '4321',
        'status' => IntegrationStatus::Connected,
    ]);
}

it('shows the panel to every staff role, editable only with ManageSettings', function (StaffRole $role, bool $canManage) {
    connectAi();

    $this->actingAs(staffMember($role), 'staff')->get('/einstellungen/ki')
        ->assertInertia(fn ($page) => $page->component('Settings/Ai')
            ->where('canManage', $canManage)
            ->where('configured', true)
            ->where('ai.active', true)
            ->where('ai.last4', '4321')
            ->missing('ai.secret_ciphertext'));
})->with([
    'admin' => [StaffRole::Admin, true],
    'contributor' => [StaffRole::Contributor, false],
]);

it('shows the panel as not configured without a KEK', function () {
    config(['integrations.kek' => null]);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->get('/einstellungen/ki')
        ->assertInertia(fn ($page) => $page->where('configured', false)->where('ai.active', false));
});

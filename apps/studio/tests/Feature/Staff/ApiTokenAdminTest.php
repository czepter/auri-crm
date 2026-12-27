<?php

use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Integration\Models\OAuthClient;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('shows the plaintext token once, hashed at rest, and revoking cuts off API access', function () {
    test()->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post('/profil/api-token', ['name' => 'n8n', 'scopes' => ['manage_contacts']])
        ->assertRedirect('/profil/api-token');

    $secret = props('/profil/api-token')['flash']['secret'];
    $token = ApiToken::query()->sole();

    expect($secret)->toBeString()->toContain('|')
        ->and($token->tokens()->sole()->token)->toBe(hash('sha256', explode('|', $secret, 2)[1]))
        ->and(props('/profil/api-token')['flash']['secret'])->toBeNull();

    test()->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->delete("/profil/api-token/{$token->public_id}")
        ->assertRedirect('/profil/api-token');

    useSurface(Surface::API);
    test()->withHeader('Authorization', 'Bearer '.$secret)->getJson('/api/contacts')->assertUnauthorized();
});

it('hides api tokens and OAuth connections from non-owner roles', function (StaffRole $role) {
    $token = ApiToken::factory()->create();
    $client = OAuthClient::create(['client_id' => 'abc', 'client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/cb']]);

    test()->actingAs(staffMember($role), 'staff')->get('/profil/api-token')->assertNotFound();
    test()->actingAs(staffMember($role), 'staff')->post('/profil/api-token', ['name' => 'x', 'scopes' => ['manage_contacts']])->assertNotFound();
    test()->actingAs(staffMember($role), 'staff')->delete("/profil/api-token/{$token->public_id}")->assertNotFound();
    test()->actingAs(staffMember($role), 'staff')->delete("/profil/api-token/verbindungen/{$client->public_id}")->assertNotFound();

    expect($token->fresh()->isRevoked())->toBeFalse()
        ->and(OAuthClient::query()->count())->toBe(1);
})->with([StaffRole::Manager, StaffRole::Contributor]);

it('refuses a redirect uri that is neither https nor loopback', function () {
    test()->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post('/profil/api-token/verbindungen', [
            'client_name' => 'Evil',
            'redirect_uris' => ['http://evil.example/callback'],
        ])->assertInvalid(['redirect_uris.0']);
});

it('cuts off the tokens a deleted OAuth connection issued and keeps the others', function () {
    $user = staffMember(StaffRole::Admin);
    $client = OAuthClient::create(['client_id' => 'abc', 'client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/cb']]);
    $user->createToken('mcp', ['manage_contacts'])->accessToken->forceFill(['oauth_client_id' => 'abc'])->save();
    $user->createToken('mcp', ['manage_contacts']);

    test()->actingAs($user, 'staff')->delete("/profil/api-token/verbindungen/{$client->public_id}");

    expect($user->tokens()->count())->toBe(1);
});

it('narrows token scopes live and refuses editing a revoked token', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageContacts)->create();
    $bearer = 'Bearer '.bearerToken($token);
    $revoked = ApiToken::factory()->create();
    $revoked->revoke();

    test()->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch("/profil/api-token/{$revoked->public_id}", ['name' => 'x', 'scopes' => ['manage_leads']])
        ->assertNotFound();

    test()->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch("/profil/api-token/{$token->public_id}", ['name' => 'Zapier', 'scopes' => ['manage_leads']])
        ->assertRedirect('/profil/api-token');

    useSurface(Surface::API);
    test()->withHeader('Authorization', $bearer)->getJson('/api/contacts')->assertForbidden();
});

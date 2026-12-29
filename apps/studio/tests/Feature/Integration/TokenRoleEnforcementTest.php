<?php

use App\Crm\Models\ClientCase;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\InternalNote;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\Surface;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function tokenMatrixAdmin(): User
{
    return User::factory()->withMfa()->create([
        'role' => StaffRole::Admin,
        'password' => Hash::make('correct-horse'),
    ]);
}

function tokenMatrixUiApiToken(User $admin, array $scopes): array
{
    useSurface(Surface::ADMIN);

    test()->actingAs($admin, 'staff')
        ->post('/profil/api-token', ['name' => 'UI-Token', 'scopes' => $scopes])
        ->assertRedirect('/profil/api-token');

    $secret = props('/profil/api-token')['flash']['secret'];

    return [ApiToken::query()->latest('id')->firstOrFail(), $secret];
}

function tokenMatrixLegacyApiToken(array $scopes, ?CarbonInterface $createdAt = null): array
{
    $token = ApiToken::factory()->legacy()->create([
        'scopes' => $scopes,
        ...($createdAt ? ['created_at' => $createdAt, 'updated_at' => $createdAt] : []),
    ]);

    return [$token, bearerToken($token)];
}

function tokenMatrixMcpTool(string $name): ApiTool
{
    return new ApiTool(collect(CrmServer::definitions())->firstWhere('name', $name));
}

function tokenMatrixUseBearer(string $plainTextToken): void
{
    Auth::forgetGuards();
    request()->headers->set('Authorization', 'Bearer '.$plainTextToken);
}

function tokenMatrixPkce(): array
{
    $verifier = bin2hex(random_bytes(32));
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    return [$verifier, $challenge];
}

it('revokes every user token and restricts new and legacy api tokens on ownership transfer across api and mcp', function () {
    Notification::fake();

    $admin = tokenMatrixAdmin();
    $successor = staffMember(StaffRole::Manager);
    $adminScopes = [
        Capability::ManageSettings->value,
        Capability::BookProject->value,
        Capability::ManageContacts->value,
    ];

    $mcpUserBearer = $admin->createToken('mcp', $adminScopes)->plainTextToken;
    $otherUserBearer = $admin->createToken('custom-api', $adminScopes)->plainTextToken;
    [, $newApiBearer] = tokenMatrixUiApiToken($admin, $adminScopes);
    [, $legacyApiBearer] = tokenMatrixLegacyApiToken($adminScopes, now()->subMinutes(10));

    useSurface(Surface::ADMIN);
    $this->actingAs($admin, 'staff')
        ->post("/team/{$successor->public_id}/inhaber", ['current_password' => 'correct-horse'])
        ->assertRedirect();

    expect($admin->fresh()->role)->toBe(StaffRole::Manager)
        ->and($admin->tokens()->count())->toBe(0);

    $case = ClientCase::factory()->create();
    useSurface(Surface::API);

    foreach ([$mcpUserBearer, $otherUserBearer] as $bearer) {
        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)->getJson('/api/studio-settings')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)->getJson('/api/contacts')->assertUnauthorized();

        tokenMatrixUseBearer($bearer);
        CrmServer::tool(tokenMatrixMcpTool('get_studio_settings'))->assertHasErrors()->assertSee('401');
        tokenMatrixUseBearer($bearer);
        CrmServer::tool(tokenMatrixMcpTool('search_contacts'))->assertHasErrors()->assertSee('401');
    }

    Auth::forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$newApiBearer)->getJson('/api/studio-settings')->assertForbidden();
    Auth::forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$newApiBearer)
        ->withHeader('Idempotency-Key', 'transfer-book-1')
        ->postJson("/api/cases/{$case->public_id}/book")
        ->assertForbidden();
    Auth::forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$newApiBearer)->getJson('/api/contacts')->assertOk();

    tokenMatrixUseBearer($newApiBearer);
    CrmServer::tool(tokenMatrixMcpTool('get_studio_settings'))->assertHasErrors()->assertSee('403');
    tokenMatrixUseBearer($newApiBearer);
    CrmServer::tool(tokenMatrixMcpTool('book_project'), ['case' => $case->public_id])->assertHasErrors()->assertSee('403');
    tokenMatrixUseBearer($newApiBearer);
    CrmServer::tool(tokenMatrixMcpTool('search_contacts'))->assertOk();

    Auth::forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$legacyApiBearer)->getJson('/api/studio-settings')->assertUnauthorized();
    Auth::forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$legacyApiBearer)->getJson('/api/contacts')->assertUnauthorized();
    Auth::forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$legacyApiBearer)
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertUnauthorized();

    tokenMatrixUseBearer($legacyApiBearer);
    CrmServer::tool(tokenMatrixMcpTool('get_studio_settings'))->assertHasErrors()->assertSee('401');
    tokenMatrixUseBearer($legacyApiBearer);
    CrmServer::tool(tokenMatrixMcpTool('search_contacts'))->assertHasErrors()->assertSee('401');
});

it('restricts user, new api, and legacy api tokens on direct role downgrade across api and mcp', function () {
    $admin = tokenMatrixAdmin();
    $otherAdmin = tokenMatrixAdmin();
    $scopes = [
        Capability::ManageSettings->value,
        Capability::BookProject->value,
        Capability::ManageContacts->value,
    ];

    $userBearer = $admin->createToken('mcp', $scopes)->plainTextToken;
    [, $newApiBearer] = tokenMatrixUiApiToken($admin, $scopes);
    [, $legacyApiBearer] = tokenMatrixLegacyApiToken($scopes, now()->subMinutes(10));

    $admin->update(['role' => StaffRole::Manager]);

    $case = ClientCase::factory()->create();
    useSurface(Surface::API);

    foreach ([$userBearer, $newApiBearer] as $index => $bearer) {
        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)->getJson('/api/studio-settings')->assertForbidden();
        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)
            ->withHeader('Idempotency-Key', "direct-book-{$index}")
            ->postJson("/api/cases/{$case->public_id}/book")
            ->assertForbidden();
        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)->getJson('/api/contacts')->assertOk();

        tokenMatrixUseBearer($bearer);
        CrmServer::tool(tokenMatrixMcpTool('get_studio_settings'))->assertHasErrors()->assertSee('403');
        tokenMatrixUseBearer($bearer);
        CrmServer::tool(tokenMatrixMcpTool('book_project'), ['case' => $case->public_id])->assertHasErrors()->assertSee('403');
        tokenMatrixUseBearer($bearer);
        CrmServer::tool(tokenMatrixMcpTool('search_contacts'))->assertOk();
    }

    Auth::forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$legacyApiBearer)->getJson('/api/studio-settings')->assertUnauthorized();
    Auth::forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$legacyApiBearer)->getJson('/api/contacts')->assertUnauthorized();

    tokenMatrixUseBearer($legacyApiBearer);
    CrmServer::tool(tokenMatrixMcpTool('get_studio_settings'))->assertHasErrors()->assertSee('401');
    tokenMatrixUseBearer($legacyApiBearer);
    CrmServer::tool(tokenMatrixMcpTool('search_contacts'))->assertHasErrors()->assertSee('401');

    expect($otherAdmin->fresh()->role)->toBe(StaffRole::Admin);
});

it('enforces the same case scopes on new api tokens as on user tokens when downgraded to contributor', function () {
    $admin = tokenMatrixAdmin();
    $scopes = [
        Capability::ManageSettings->value,
        Capability::ManageNotes->value,
        Capability::ManageLeads->value,
    ];

    $userBearer = $admin->createToken('mcp', $scopes)->plainTextToken;
    [, $newApiBearer] = tokenMatrixUiApiToken($admin, $scopes);

    $crewedCase = ClientCase::factory()->create();
    $uncrewedCase = ClientCase::factory()->create();
    InternalNote::factory()->for($crewedCase, 'case')->create(['body' => 'Crewed note']);
    InternalNote::factory()->for($uncrewedCase, 'case')->create(['body' => 'Secret note']);
    Lead::factory()->for($crewedCase, 'case')->create();
    Lead::factory()->for($uncrewedCase, 'case')->create();
    CrewAssignment::factory()->for(Shoot::factory()->for($crewedCase, 'case')->create())->for($admin)->create();

    $admin->update(['role' => StaffRole::Contributor]);

    useSurface(Surface::API);

    foreach ([$userBearer, $newApiBearer] as $bearer) {
        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)->getJson('/api/studio-settings')->assertForbidden();
        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)->getJson("/api/cases/{$uncrewedCase->public_id}/notes")->assertForbidden();
        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)->getJson("/api/cases/{$crewedCase->public_id}/notes")->assertOk();
        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)->getJson('/api/leads')->assertOk()->assertJsonCount(1, 'data');

        tokenMatrixUseBearer($bearer);
        CrmServer::tool(tokenMatrixMcpTool('list_internal_notes'), ['case' => $uncrewedCase->public_id])
            ->assertHasErrors()->assertSee('403');
        tokenMatrixUseBearer($bearer);
        CrmServer::tool(tokenMatrixMcpTool('list_internal_notes'), ['case' => $crewedCase->public_id])
            ->assertOk();
        tokenMatrixUseBearer($bearer);
        CrmServer::tool(tokenMatrixMcpTool('list_leads'))
            ->assertOk()
            ->assertSee($crewedCase->public_id)
            ->assertDontSee($uncrewedCase->public_id);
    }
});

it('rejects all tokens when an admin is deleted and never turns a bound api token into a legacy token', function () {
    $admin = tokenMatrixAdmin();
    $otherAdmin = tokenMatrixAdmin();
    $scopes = [Capability::ManageSettings->value, Capability::ManageContacts->value];

    $userBearer = $admin->createToken('mcp', $scopes)->plainTextToken;
    [$newApiToken, $newApiBearer] = tokenMatrixUiApiToken($admin, $scopes);
    [, $legacyApiBearer] = tokenMatrixLegacyApiToken($scopes, now()->subMinutes(10));

    $deletedId = $admin->id;
    $admin->delete();

    expect(DB::table('api_tokens')->where('id', $newApiToken->id)->value('user_id'))->toBe($deletedId)
        ->and($otherAdmin->fresh()->role)->toBe(StaffRole::Admin);

    useSurface(Surface::API);

    foreach ([$userBearer, $newApiBearer, $legacyApiBearer] as $bearer) {
        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)->getJson('/api/contacts')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)->getJson('/api/studio-settings')->assertUnauthorized();

        tokenMatrixUseBearer($bearer);
        CrmServer::tool(tokenMatrixMcpTool('search_contacts'))->assertHasErrors()->assertSee('401');
        tokenMatrixUseBearer($bearer);
        CrmServer::tool(tokenMatrixMcpTool('get_studio_settings'))->assertHasErrors()->assertSee('401');
    }
});

it('distinguishes legacy api tokens with and without a historical admin downgrade since creation', function () {
    $admin = tokenMatrixAdmin();
    $scopes = [Capability::ManageSettings->value, Capability::ManageContacts->value];

    $this->travel(-60)->minutes();
    AuditLogger::record('staff.ownership_transferred', $admin, subject: $admin->public_id);
    $this->travelBack();

    [, $beforeTransferBearer] = tokenMatrixLegacyApiToken($scopes, now()->subMinutes(90));
    [, $afterTransferBearer] = tokenMatrixLegacyApiToken($scopes, now()->subMinutes(30));

    useSurface(Surface::API);

    Auth::forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$beforeTransferBearer)->getJson('/api/studio-settings')->assertUnauthorized();
    Auth::forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$beforeTransferBearer)->getJson('/api/contacts')->assertUnauthorized();
    tokenMatrixUseBearer($beforeTransferBearer);
    CrmServer::tool(tokenMatrixMcpTool('get_studio_settings'))->assertHasErrors()->assertSee('401');

    Auth::forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$afterTransferBearer)->getJson('/api/studio-settings')->assertOk();
    Auth::forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$afterTransferBearer)->getJson('/api/contacts')->assertOk();
    tokenMatrixUseBearer($afterTransferBearer);
    CrmServer::tool(tokenMatrixMcpTool('get_studio_settings'))->assertOk();
});

it('narrows an in-flight oauth authorization code to the user\'s current role on redemption', function () {
    $admin = tokenMatrixAdmin();
    $redirectUri = 'http://127.0.0.1:33418/callback';

    [$verifier1, $challenge1] = tokenMatrixPkce();
    $approve1 = $this->actingAs($admin, 'staff')->post('/oauth/authorize', [
        'client_id' => 'studio-mcp',
        'redirect_uri' => $redirectUri,
        'code_challenge' => $challenge1,
        'scope' => Capability::ManageSettings->value.' '.Capability::ManageContacts->value,
        'decision' => 'approve',
    ]);
    parse_str((string) parse_url((string) $approve1->headers->get('Location'), PHP_URL_QUERY), $params1);

    [$verifier2, $challenge2] = tokenMatrixPkce();
    $approve2 = $this->actingAs($admin, 'staff')->post('/oauth/authorize', [
        'client_id' => 'studio-mcp',
        'redirect_uri' => $redirectUri,
        'code_challenge' => $challenge2,
        'scope' => Capability::ManageSettings->value,
        'decision' => 'approve',
    ]);
    parse_str((string) parse_url((string) $approve2->headers->get('Location'), PHP_URL_QUERY), $params2);

    $admin->update(['role' => StaffRole::Manager]);

    $token1 = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => 'studio-mcp',
        'code' => $params1['code'],
        'redirect_uri' => $redirectUri,
        'code_verifier' => $verifier1,
    ])->assertOk()->json();

    expect($token1['scope'])->toBe(Capability::ManageContacts->value);

    $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => 'studio-mcp',
        'code' => $params2['code'],
        'redirect_uri' => $redirectUri,
        'code_verifier' => $verifier2,
    ])->assertStatus(400)->assertJson(['error' => 'invalid_scope']);

    useSurface(Surface::API);
    Auth::forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$token1['access_token'])->getJson('/api/studio-settings')->assertForbidden();
    Auth::forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$token1['access_token'])->getJson('/api/contacts')->assertOk();
});

it('keeps current admin tokens working unchanged across api and mcp', function () {
    $admin = tokenMatrixAdmin();
    $scopes = [Capability::ManageSettings->value, Capability::BookProject->value];

    $userBearer = $admin->createToken('mcp', $scopes)->plainTextToken;
    [, $newApiBearer] = tokenMatrixUiApiToken($admin, $scopes);
    [, $legacyApiBearer] = tokenMatrixLegacyApiToken($scopes, now()->subMinutes(10));

    useSurface(Surface::API);

    foreach ([$userBearer, $newApiBearer, $legacyApiBearer] as $index => $bearer) {
        $case = ClientCase::factory()->create();

        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)->getJson('/api/studio-settings')->assertOk();
        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)
            ->withHeader('Idempotency-Key', "admin-book-{$index}")
            ->postJson("/api/cases/{$case->public_id}/book")
            ->assertOk();

        $mcpCase = ClientCase::factory()->create();
        tokenMatrixUseBearer($bearer);
        CrmServer::tool(tokenMatrixMcpTool('get_studio_settings'))->assertOk();
        tokenMatrixUseBearer($bearer);
        CrmServer::tool(tokenMatrixMcpTool('book_project'), ['case' => $mcpCase->public_id])->assertOk();
    }
});

it('binds api-token:create to the sole admin by default, refuses ambiguous or missing admins, and enforces --user role scopes', function () {
    $this->artisan('api-token:create', ['name' => 'NoAdmin', '--scope' => [Capability::ManageContacts->value]])
        ->assertFailed();
    expect(ApiToken::query()->count())->toBe(0);

    $admin = tokenMatrixAdmin();
    $this->artisan('api-token:create', ['name' => 'SoleAdmin', '--scope' => [Capability::ManageSettings->value]])
        ->assertSuccessful();
    expect(DB::table('api_tokens')->where('name', 'SoleAdmin')->value('user_id'))->toBe($admin->id);

    $secondAdmin = tokenMatrixAdmin();
    $this->artisan('api-token:create', ['name' => 'Ambiguous', '--scope' => [Capability::ManageSettings->value]])
        ->assertFailed();
    expect(ApiToken::query()->where('name', 'Ambiguous')->exists())->toBeFalse();

    $this->artisan('api-token:create', [
        'name' => 'ExplicitAdmin',
        '--scope' => [Capability::ManageSettings->value],
        '--user' => $secondAdmin->public_id,
    ])->assertSuccessful();
    expect(DB::table('api_tokens')->where('name', 'ExplicitAdmin')->value('user_id'))->toBe($secondAdmin->id);

    $manager = staffMember(StaffRole::Manager);
    $this->artisan('api-token:create', [
        'name' => 'ManagerOverreach',
        '--scope' => [Capability::ManageSettings->value],
        '--user' => $manager->public_id,
    ])->assertFailed();
    expect(ApiToken::query()->where('name', 'ManagerOverreach')->exists())->toBeFalse();

    $this->artisan('api-token:create', [
        'name' => 'ManagerAllowed',
        '--scope' => [Capability::ManageContacts->value],
        '--user' => $manager->email,
    ])->assertSuccessful();
    expect(DB::table('api_tokens')->where('name', 'ManagerAllowed')->value('user_id'))->toBe($manager->id);
});

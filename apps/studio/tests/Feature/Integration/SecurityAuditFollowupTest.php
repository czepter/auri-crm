<?php

use App\Crm\Enums\LeadOutcome;
use App\Crm\Enums\LeadStage;
use App\Crm\Enums\TaskAudience;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Engagement\Enums\InboundMessageState;
use App\Engagement\Models\InboundMessage;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\User;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

uses(RefreshDatabase::class);

function auditFollowupAdmin(): User
{
    return User::factory()->withMfa()->create([
        'role' => StaffRole::Admin,
        'password' => Hash::make('correct-horse'),
    ]);
}

function auditFollowupInbound(?string $from = 'lena@example.test'): InboundMessage
{
    return InboundMessage::create([
        'message_id' => '<'.bin2hex(random_bytes(8)).'@example.test>',
        'from_address' => $from,
        'to_address' => 'studio@in.nordlicht.test',
        'subject' => 'Frage',
        'body' => 'Hallo Studio',
        'state' => InboundMessageState::Triage,
        'thread_id' => null,
    ]);
}

function auditFollowupMcpTool(string $name): ApiTool
{
    return new ApiTool(collect(CrmServer::definitions())->firstWhere('name', $name));
}

function auditFollowupBearer(string $token): void
{
    Auth::forgetGuards();
    request()->headers->set('Authorization', 'Bearer '.$token);
}

it('attaches an unassigned inbound mail without 500 for admin tokens and enforces target case scope for contributors across api and mcp', function () {
    $admin = auditFollowupAdmin();
    $adminApiToken = ApiToken::factory()->withScopes(Capability::ManageMessages)->create(['user_id' => $admin->id]);
    $adminApiBearer = bearerToken($adminApiToken);
    $adminUserBearer = $admin->createToken('mcp', [Capability::ManageMessages->value])->plainTextToken;

    $contributor = staffMember(StaffRole::Contributor);
    $contributorApiToken = ApiToken::factory()->withScopes(Capability::ManageMessages)->create(['user_id' => $contributor->id]);
    $contributorApiBearer = bearerToken($contributorApiToken);
    $contributorUserBearer = $contributor->createToken('mcp', [Capability::ManageMessages->value])->plainTextToken;

    $uncrewedThread = inboundThread('uncrewed@example.test');
    $crewedThread = inboundThread('crewed@example.test');
    CrewAssignment::factory()->for(Shoot::factory()->for($crewedThread->case, 'case')->create())->for($contributor)->create();

    useSurface(Surface::API);

    foreach ([$adminApiBearer, $adminUserBearer] as $index => $bearer) {
        $apiInbound = auditFollowupInbound('uncrewed@example.test');
        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)
            ->withHeader('Idempotency-Key', "attach-admin-{$index}")
            ->postJson("/api/inbox/messages/{$apiInbound->public_id}/attach", ['thread' => $uncrewedThread->public_id])
            ->assertCreated();

        $mcpInbound = auditFollowupInbound('uncrewed@example.test');
        auditFollowupBearer($bearer);
        CrmServer::tool(auditFollowupMcpTool('attach_inbound_mail'), [
            'inbound_message' => $mcpInbound->public_id,
            'thread' => $uncrewedThread->public_id,
        ])->assertOk();
    }

    foreach ([$contributorApiBearer, $contributorUserBearer] as $index => $bearer) {
        $blockedApi = auditFollowupInbound('uncrewed@example.test');
        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)
            ->withHeader('Idempotency-Key', "attach-denied-{$index}")
            ->postJson("/api/inbox/messages/{$blockedApi->public_id}/attach", ['thread' => $uncrewedThread->public_id])
            ->assertForbidden();

        $blockedMcp = auditFollowupInbound('uncrewed@example.test');
        auditFollowupBearer($bearer);
        CrmServer::tool(auditFollowupMcpTool('attach_inbound_mail'), [
            'inbound_message' => $blockedMcp->public_id,
            'thread' => $uncrewedThread->public_id,
        ])->assertHasErrors()->assertSee('403');

        $allowedApi = auditFollowupInbound('crewed@example.test');
        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)
            ->withHeader('Idempotency-Key', "attach-allowed-{$index}")
            ->postJson("/api/inbox/messages/{$allowedApi->public_id}/attach", ['thread' => $crewedThread->public_id])
            ->assertCreated();

        $allowedMcp = auditFollowupInbound('crewed@example.test');
        auditFollowupBearer($bearer);
        CrmServer::tool(auditFollowupMcpTool('attach_inbound_mail'), [
            'inbound_message' => $allowedMcp->public_id,
            'thread' => $crewedThread->public_id,
        ])->assertOk();
    }
});

it('redacts studio email setting values in new audit log entries while keeping non-email values', function (string $key) {
    $admin = auditFollowupAdmin();
    $update = app(UpdateStudioSetting::class);

    $update($key, 'alt-studio@example.test', $admin);
    $update($key, 'neu-studio@example.test', $admin);
    $update($key, null, $admin);
    $update('display_name', 'Atelier Nordlicht', $admin);

    $logs = AuditLog::query()->where('event', 'studio_settings.updated')->orderBy('id')->get();
    $emailLogs = $logs->where('context.key', $key)->values();

    expect($emailLogs)->toHaveCount(3)
        ->and($emailLogs[0]->context)->toMatchArray(['key' => $key, 'old' => null, 'new' => '[redacted]'])
        ->and($emailLogs[1]->context)->toMatchArray(['key' => $key, 'old' => '[redacted]', 'new' => '[redacted]'])
        ->and($emailLogs[2]->context)->toMatchArray(['key' => $key, 'old' => '[redacted]', 'new' => null])
        ->and($logs->last()->context)->toMatchArray(['key' => 'display_name', 'new' => 'Atelier Nordlicht'])
        ->and($logs->toJson())
        ->not->toContain('alt-studio@example.test')
        ->not->toContain('neu-studio@example.test');
})->with([
    'email',
    'mail_reply_to',
    'mail_bcc',
    'mail_from_address',
    'portal_contact_email',
]);

it('records only ownership_transferred without a duplicate staff.role_changed on ownership transfer', function () {
    Notification::fake();

    $admin = auditFollowupAdmin();
    $successor = staffMember(StaffRole::Manager);

    $this->actingAs($admin, 'staff')
        ->post("/team/{$successor->public_id}/inhaber", ['current_password' => 'correct-horse'])
        ->assertRedirect();

    expect(AuditLog::query()->where('event', 'staff.ownership_transferred')->count())->toBe(1)
        ->and(AuditLog::query()->where('event', 'staff.role_changed')->count())->toBe(0);

    $secondAdmin = auditFollowupAdmin();
    $secondAdmin->update(['role' => StaffRole::Manager]);

    expect(AuditLog::query()->where('event', 'staff.role_changed')->count())->toBe(1);
});

it('revokes all personal user tokens on password reset and profile password change without touching studio api tokens', function () {
    $admin = auditFollowupAdmin();
    $studioApiToken = ApiToken::factory()->withScopes(Capability::ManageContacts)->create(['user_id' => $admin->id]);
    $studioApiBearer = bearerToken($studioApiToken);

    $profileMcp = $admin->createToken('mcp', [Capability::ManageContacts->value])->plainTextToken;
    $profileOther = $admin->createToken('custom', [Capability::ManageContacts->value])->plainTextToken;

    $this->actingAs($admin, 'staff')
        ->put('/profil/passwort', [
            'current_password' => 'correct-horse',
            'password' => 'new-password-42',
            'password_confirmation' => 'new-password-42',
        ])
        ->assertRedirect();

    expect($admin->tokens()->count())->toBe(0)
        ->and($studioApiToken->fresh()->isRevoked())->toBeFalse();

    useSurface(Surface::API);
    foreach ([$profileMcp, $profileOther] as $bearer) {
        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)->getJson('/api/contacts')->assertUnauthorized();
    }
    Auth::forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$studioApiBearer)->getJson('/api/contacts')->assertOk();

    useSurface(Surface::ADMIN);
    $resetMcp = $admin->createToken('mcp', [Capability::ManageContacts->value])->plainTextToken;
    $resetOther = $admin->createToken('cli-oauth', [Capability::ManageContacts->value])->plainTextToken;
    $resetBrokerToken = Password::broker()->createToken($admin);

    $this->post('/passwort/neu', [
        'token' => $resetBrokerToken,
        'email' => $admin->email,
        'password' => 'reset-password-99',
        'password_confirmation' => 'reset-password-99',
    ])->assertRedirect('/login');

    expect($admin->tokens()->count())->toBe(0)
        ->and($studioApiToken->fresh()->isRevoked())->toBeFalse();

    useSurface(Surface::API);
    foreach ([$resetMcp, $resetOther] as $bearer) {
        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bearer)->getJson('/api/contacts')->assertUnauthorized();
    }
    Auth::forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$studioApiBearer)->getJson('/api/contacts')->assertOk();
});

it('fails closed for legacy api tokens when the users table is empty', function () {
    expect(User::query()->count())->toBe(0);

    $legacy = ApiToken::factory()->create([
        'scopes' => [Capability::ManageSettings->value],
        'user_id' => null,
    ]);
    $bearer = bearerToken($legacy);

    expect($legacy->isUsable())->toBeFalse();

    useSurface(Surface::API);
    Auth::forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$bearer)->getJson('/api/studio-settings')->assertUnauthorized();

    auditFollowupBearer($bearer);
    CrmServer::tool(auditFollowupMcpTool('get_studio_settings'))->assertHasErrors()->assertSee('401');
});

it('marks unusable api tokens on the profile screen and refuses editing unusable tokens or exceeding the owner role', function () {
    Notification::fake();

    $admin = auditFollowupAdmin();
    $successor = staffMember(StaffRole::Manager);
    $deletedAdmin = auditFollowupAdmin();

    $activeToken = ApiToken::factory()->withScopes(Capability::ManageContacts)->create(['name' => 'Active', 'user_id' => $successor->id]);
    $deletedOwnerToken = ApiToken::factory()->withScopes(Capability::ManageContacts)->create(['name' => 'DeletedOwner', 'user_id' => $deletedAdmin->id]);
    $legacyToken = ApiToken::factory()->withScopes(Capability::ManageContacts)->create([
        'name' => 'LegacyInvalid',
        'user_id' => null,
        'created_at' => now()->subMinutes(10),
        'updated_at' => now()->subMinutes(10),
    ]);
    $downgradedOwnerToken = ApiToken::factory()->withScopes(Capability::ManageContacts)->create(['name' => 'DowngradedOwner', 'user_id' => $admin->id]);

    $deletedAdmin->delete();

    $this->actingAs($admin, 'staff')
        ->post("/team/{$successor->public_id}/inhaber", ['current_password' => 'correct-horse'])
        ->assertRedirect();

    $tokens = collect(
        $this->actingAs($successor->fresh(), 'staff')
            ->get('/profil/api-token')
            ->assertOk()
            ->viewData('page')['props']['tokens']
    )->keyBy('name');

    expect($tokens['Active']['usable'])->toBeTrue()
        ->and($tokens['DowngradedOwner']['usable'])->toBeTrue()
        ->and($tokens['DeletedOwner']['usable'])->toBeFalse()
        ->and($tokens['LegacyInvalid']['usable'])->toBeFalse();

    $this->actingAs($successor->fresh(), 'staff')
        ->patch("/profil/api-token/{$deletedOwnerToken->public_id}", ['name' => 'Edited', 'scopes' => [Capability::ManageLeads->value]])
        ->assertStatus(409);

    $this->actingAs($successor->fresh(), 'staff')
        ->patch("/profil/api-token/{$legacyToken->public_id}", ['name' => 'Edited', 'scopes' => [Capability::ManageLeads->value]])
        ->assertStatus(409);

    $this->actingAs($successor->fresh(), 'staff')
        ->patch("/profil/api-token/{$downgradedOwnerToken->public_id}", ['name' => 'DowngradedOwner', 'scopes' => [Capability::ManageSettings->value]])
        ->assertSessionHasErrors('scopes');

    expect($deletedOwnerToken->fresh()->scopes)->toBe([Capability::ManageContacts->value])
        ->and($legacyToken->fresh()->scopes)->toBe([Capability::ManageContacts->value])
        ->and($downgradedOwnerToken->fresh()->scopes)->toBe([Capability::ManageContacts->value]);

    $this->actingAs($successor->fresh(), 'staff')
        ->patch("/profil/api-token/{$downgradedOwnerToken->public_id}", ['name' => 'DowngradedOwner', 'scopes' => [Capability::ManageLeads->value]])
        ->assertRedirect('/profil/api-token');

    expect($downgradedOwnerToken->fresh()->scopes)->toBe([Capability::ManageLeads->value]);
});

it('F-02: enforces Contributor visibility across LeadStageController, /anfragen, week/conflicts, and projectless studio tasks in UI, API, and MCP', function () {
    $admin = auditFollowupAdmin();
    $contributor = staffMember(StaffRole::Contributor);

    $date = '2027-08-14';
    $crewedLeadCase = ClientCase::factory()->create(['name' => 'Eigene Anfrage']);
    $crewedLeadShoot = Shoot::factory()->for($crewedLeadCase, 'case')->create(['date' => $date, 'is_primary' => true]);
    Lead::factory()->for($crewedLeadCase, 'case')->create(['stage' => LeadStage::New->value]);
    CrewAssignment::create(['shoot_id' => $crewedLeadShoot->id, 'user_id' => $contributor->id]);

    $foreignLeadCase = ClientCase::factory()->create(['name' => 'Fremde Anfrage']);
    Shoot::factory()->for($foreignLeadCase, 'case')->create(['date' => $date, 'is_primary' => true]);
    Lead::factory()->for($foreignLeadCase, 'case')->create(['stage' => LeadStage::New->value]);

    $foreignBookedCase = ClientCase::factory()->booked()->create(['name' => 'Fremdes Gebuchtes Projekt']);
    $foreignBookedShoot = Shoot::factory()->for($foreignBookedCase, 'case')->create(['date' => $date, 'is_primary' => true]);
    Lead::factory()->for($foreignBookedCase, 'case')->create(['stage' => LeadStage::Booked->value]);

    $secretContact = Contact::factory()->create(['name' => 'Geheim Kontakt', 'phone' => '+49 170 99988877']);
    $adminStudioTask = Task::factory()->create([
        'case_id' => null,
        'title' => 'Vertrauliche Admin-Aufgabe',
        'audience' => TaskAudience::Internal,
        'assignee_id' => $admin->id,
        'contact_id' => $secretContact->id,
        'send_channel' => 'whatsapp',
    ]);
    $unassignedStudioTask = Task::factory()->create([
        'case_id' => null,
        'title' => 'Unzugewiesene Studio-Aufgabe',
        'audience' => TaskAudience::Internal,
        'assignee_id' => null,
    ]);
    $ownStudioTask = Task::factory()->create([
        'case_id' => null,
        'title' => 'Eigene Contributor-Aufgabe',
        'audience' => TaskAudience::Internal,
        'assignee_id' => $contributor->id,
    ]);

    // 1. UI LeadStageController: foreign inquiry and foreign booked project MUST return 403, never cancel shoots.
    $this->actingAs($contributor, 'staff')
        ->post("/anfragen/{$foreignBookedCase->public_id}/schliessen", [
            'outcome' => LeadOutcome::Lost->value,
            'reason' => 'Unbefugt',
        ])
        ->assertForbidden();

    expect($foreignBookedCase->fresh()->closed_at)->toBeNull()
        ->and($foreignBookedShoot->fresh()->cancelled_at)->toBeNull();

    $this->actingAs($contributor, 'staff')
        ->post("/anfragen/{$foreignLeadCase->public_id}/stufe", ['stage' => LeadStage::Booked->value])
        ->assertForbidden();

    $this->actingAs($contributor, 'staff')
        ->post("/anfragen/{$foreignLeadCase->public_id}/wieder-oeffnen")
        ->assertForbidden();

    // 2. UI /anfragen (OpenLeads): Contributor sees ONLY crewed inquiry, never foreign inquiries or foreign booked conflict names.
    $boardProps = $this->actingAs($contributor, 'staff')
        ->get('/anfragen?stand=alle')
        ->assertOk()
        ->viewData('page')['props'];
    $boardJson = json_encode($boardProps, JSON_UNESCAPED_UNICODE);

    expect(collect($boardProps['rows'])->pluck('id')->all())->toBe([$crewedLeadCase->public_id])
        ->and($boardJson)->not->toContain('Fremde Anfrage')
        ->and($boardJson)->not->toContain('Fremdes Gebuchtes Projekt');

    // 3. UI LeadCaseController::show week/conflicts MUST NOT leak foreign booked projects.
    $showProps = $this->actingAs($contributor, 'staff')
        ->get("/anfragen/{$crewedLeadCase->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    $showJson = json_encode(['week' => $showProps['week'], 'conflicts' => $showProps['conflicts']], JSON_UNESCAPED_UNICODE);

    expect($showJson)->not->toContain('Fremdes Gebuchtes Projekt')
        ->and($showJson)->not->toContain('Fremde Anfrage');

    // 4. UI /aufgaben & TaskController: Contributor sees ONLY own studio task, cannot mutate/delete foreign studio tasks.
    $tasksProps = $this->actingAs($contributor, 'staff')
        ->get('/aufgaben')
        ->assertOk()
        ->viewData('page')['props'];
    $tasksJson = json_encode($tasksProps, JSON_UNESCAPED_UNICODE);

    expect($tasksJson)->toContain('Eigene Contributor-Aufgabe')
        ->not->toContain('Vertrauliche Admin-Aufgabe')
        ->not->toContain('Unzugewiesene Studio-Aufgabe')
        ->not->toContain('+49 170 99988877');

    $this->actingAs($contributor, 'staff')
        ->delete("/aufgaben/{$adminStudioTask->public_id}")
        ->assertForbidden();
    $this->actingAs($contributor, 'staff')
        ->patch("/aufgaben/{$adminStudioTask->public_id}", ['title' => 'Hacked'])
        ->assertForbidden();
    expect($adminStudioTask->fresh())->not->toBeNull();

    // 5. API & MCP: foreign booked project close and foreign studio task list/delete MUST be 403 / omitted.
    useSurface(Surface::API);
    $contribBearer = $contributor->createToken('f02-contrib', [
        Capability::ManageLeads->value,
        Capability::ManageTasks->value,
    ])->plainTextToken;

    $this->withHeader('Authorization', 'Bearer '.$contribBearer)
        ->withHeader('Idempotency-Key', 'f02-close-foreign')
        ->postJson("/api/cases/{$foreignBookedCase->public_id}/lead/lost", [
            'outcome' => LeadOutcome::Lost->value,
            'reason' => 'Unbefugt API',
        ])
        ->assertForbidden();

    expect($foreignBookedCase->fresh()->closed_at)->toBeNull()
        ->and($foreignBookedShoot->fresh()->cancelled_at)->toBeNull();

    auditFollowupBearer($contribBearer);
    CrmServer::tool(auditFollowupMcpTool('close_lead'), [
        'case' => $foreignBookedCase->public_id,
        'outcome' => LeadOutcome::Lost->value,
        'reason' => 'Unbefugt MCP',
    ])->assertHasErrors()->assertSee('403');

    Auth::forgetGuards();
    $apiTasks = $this->withHeader('Authorization', 'Bearer '.$contribBearer)
        ->getJson('/api/tasks')
        ->assertOk()
        ->json('data');

    expect(collect($apiTasks)->pluck('id')->all())->toBe([$ownStudioTask->public_id]);

    $this->withHeader('Authorization', 'Bearer '.$contribBearer)
        ->withHeader('Idempotency-Key', 'f02-del-foreign-task')
        ->deleteJson("/api/tasks/{$adminStudioTask->public_id}")
        ->assertForbidden();

    expect($adminStudioTask->fresh())->not->toBeNull();
});

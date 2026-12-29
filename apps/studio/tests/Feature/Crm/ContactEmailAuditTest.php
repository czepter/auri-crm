<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('audits a contact email change from the address book without plaintext addresses', function () {
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $contact = Contact::factory()->create(['name' => 'Anna Beispiel', 'email' => 'alt@example.test']);

    $this->actingAs($staff, 'staff')
        ->patch("/kontakte/{$contact->public_id}", [
            'name' => 'Anna Beispiel',
            'email' => 'neu@example.test',
        ])
        ->assertRedirect("/kontakte/{$contact->public_id}");

    $audit = AuditLog::where('event', 'contact.email_changed')->sole();

    expect($audit->actor_id)->toBe($staff->id)
        ->and($audit->subject)->toBe($contact->public_id)
        ->and($audit->created_at)->not->toBeNull()
        ->and($audit->context)->toBe([])
        ->and(AuditLog::query()->get()->toJson())
        ->not->toContain('alt@example.test')
        ->not->toContain('neu@example.test');
});

it('audits a contact email change from a case without plaintext addresses', function () {
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $contact = Contact::factory()->create(['name' => 'Anna Beispiel', 'email' => 'alt@example.test']);
    $case = ClientCase::factory()->create();
    Lead::factory()->for($case, 'case')->create();
    $case->attachContact($contact, CaseContactRole::Primary);

    $this->actingAs($staff, 'staff')
        ->patch("/anfragen/{$case->public_id}", [
            'people' => [[
                'id' => $contact->public_id,
                'name' => 'Anna Beispiel',
                'email' => 'neu@example.test',
                'phone' => null,
            ]],
        ])
        ->assertRedirect();

    $audit = AuditLog::where('event', 'contact.email_changed')->sole();

    expect($audit->actor_id)->toBe($staff->id)
        ->and($audit->subject)->toBe($contact->public_id)
        ->and($audit->created_at)->not->toBeNull()
        ->and($audit->context)->toBe([])
        ->and(AuditLog::query()->get()->toJson())
        ->not->toContain('alt@example.test')
        ->not->toContain('neu@example.test');
});

it('does not record an email change audit entry when the email stays unchanged', function () {
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $contact = Contact::factory()->create(['name' => 'Anna Beispiel', 'email' => 'alt@example.test']);

    $this->actingAs($staff, 'staff')
        ->patch("/kontakte/{$contact->public_id}", [
            'name' => 'Anna Neu',
            'email' => 'alt@example.test',
        ])
        ->assertRedirect("/kontakte/{$contact->public_id}");

    expect(AuditLog::where('event', 'contact.email_changed')->exists())->toBeFalse();
});

it('audits a contact email change via the api without plaintext addresses', function () {
    useSurface(Surface::API);

    $staff = staffMember(StaffRole::Admin);
    $bearer = 'Bearer '.$staff->createToken('mcp', [Capability::ManageContacts->value])->plainTextToken;
    $contact = Contact::factory()->create(['email' => 'alt@example.test']);

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'email-api-staff')
        ->patchJson("/api/contacts/{$contact->public_id}", ['email' => 'neu@example.test'])
        ->assertOk();

    $audit = AuditLog::where('event', 'contact.email_changed')->sole();

    expect($audit->actor_id)->toBe($staff->id)
        ->and($audit->subject)->toBe($contact->public_id)
        ->and($audit->created_at)->not->toBeNull()
        ->and($audit->context)->toBe([])
        ->and(AuditLog::query()->get()->toJson())
        ->not->toContain('alt@example.test')
        ->not->toContain('neu@example.test');
});

it('audits a contact email change via an api token without plaintext addresses', function () {
    useSurface(Surface::API);

    $token = ApiToken::factory()->withScopes(Capability::ManageContacts)->create();
    $contact = Contact::factory()->create(['email' => 'alt@example.test']);

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'email-api-token')
        ->patchJson("/api/contacts/{$contact->public_id}", ['email' => 'neu@example.test'])
        ->assertOk();

    $audit = AuditLog::where('event', 'contact.email_changed')->sole();

    expect($audit->actor_id)->toBeNull()
        ->and($audit->subject)->toBe($contact->public_id)
        ->and($audit->created_at)->not->toBeNull()
        ->and($audit->context)->toBe([])
        ->and(AuditLog::query()->get()->toJson())
        ->not->toContain('alt@example.test')
        ->not->toContain('neu@example.test');
});

it('audits a contact merge via the api without plaintext addresses', function () {
    useSurface(Surface::API);

    $staff = staffMember(StaffRole::Admin);
    $bearer = 'Bearer '.$staff->createToken('mcp', [
        Capability::ManageContacts->value,
        Capability::ManageDsgvo->value,
    ])->plainTextToken;

    $survivor = Contact::factory()->create(['email' => 'alt@example.test']);
    $duplicate = Contact::factory()->create(['email' => 'neu@example.test']);

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'merge-api')
        ->postJson("/api/contacts/{$survivor->public_id}/merge", [
            'duplicate' => $duplicate->public_id,
            'choices' => ['email' => 'duplicate'],
        ])
        ->assertOk();

    $emailAudit = AuditLog::where('event', 'contact.email_changed')->sole();
    $mergeAudit = AuditLog::where('event', 'contact.merged')->sole();

    expect($emailAudit->actor_id)->toBe($staff->id)
        ->and($emailAudit->subject)->toBe($survivor->public_id)
        ->and($emailAudit->created_at)->not->toBeNull()
        ->and($emailAudit->context)->toBe([])
        ->and($mergeAudit->actor_id)->toBe($staff->id)
        ->and($mergeAudit->subject)->toBe($survivor->public_id)
        ->and($mergeAudit->created_at)->not->toBeNull()
        ->and($mergeAudit->context['duplicate'])->toBe($duplicate->public_id)
        ->and($mergeAudit->context['choices']['email'])->toBe('duplicate')
        ->and(AuditLog::query()->get()->toJson())
        ->not->toContain('alt@example.test')
        ->not->toContain('neu@example.test');
});

it('audits a contact email change via mcp without plaintext addresses', function () {
    useSurface(Surface::API);

    $staff = staffMember(StaffRole::Admin);
    $bearer = 'Bearer '.$staff->createToken('mcp', [Capability::ManageContacts->value])->plainTextToken;
    request()->headers->set('Authorization', $bearer);

    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'update_contact'));
    $contact = Contact::factory()->create(['email' => 'mcp-alt@example.test']);

    CrmServer::tool($tool, [
        'contact' => $contact->public_id,
        'email' => 'mcp-neu@example.test',
    ])->assertOk();

    $audit = AuditLog::where('event', 'contact.email_changed')->where('subject', $contact->public_id)->sole();

    expect($audit->actor_id)->toBe($staff->id)
        ->and($audit->created_at)->not->toBeNull()
        ->and($audit->context)->toBe([])
        ->and(AuditLog::query()->get()->toJson())
        ->not->toContain('mcp-alt@example.test')
        ->not->toContain('mcp-neu@example.test');
});

it('audits a contact merge via mcp without plaintext addresses', function () {
    useSurface(Surface::API);

    $staff = staffMember(StaffRole::Admin);
    $bearer = 'Bearer '.$staff->createToken('mcp', [
        Capability::ManageContacts->value,
        Capability::ManageDsgvo->value,
    ])->plainTextToken;
    request()->headers->set('Authorization', $bearer);

    $tool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'merge_contacts'));
    $survivor = Contact::factory()->create(['email' => 'merge-alt@example.test']);
    $duplicate = Contact::factory()->create(['email' => 'merge-neu@example.test']);

    CrmServer::tool($tool, [
        'contact' => $survivor->public_id,
        'duplicate' => $duplicate->public_id,
        'choices' => ['email' => 'duplicate'],
    ])->assertOk();

    $emailAudit = AuditLog::where('event', 'contact.email_changed')->where('subject', $survivor->public_id)->sole();
    $mergeAudit = AuditLog::where('event', 'contact.merged')->where('subject', $survivor->public_id)->sole();

    expect($emailAudit->actor_id)->toBe($staff->id)
        ->and($emailAudit->created_at)->not->toBeNull()
        ->and($emailAudit->context)->toBe([])
        ->and($mergeAudit->actor_id)->toBe($staff->id)
        ->and($mergeAudit->created_at)->not->toBeNull()
        ->and($mergeAudit->context['duplicate'])->toBe($duplicate->public_id)
        ->and(AuditLog::query()->get()->toJson())
        ->not->toContain('merge-alt@example.test')
        ->not->toContain('merge-neu@example.test');
});

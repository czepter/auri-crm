<?php

use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Numbering\Actions\AllocateDocumentNumber;
use App\Numbering\Enums\DocumentType;
use App\Numbering\Enums\NumberRangeResetRule;
use App\Numbering\Models\NumberRange;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('hides number ranges and updates from roles without ManageSettings', function (StaffRole $role) {
    $range = NumberRange::query()->where('document_type', DocumentType::Invoice)->firstOrFail();

    $this->actingAs(staffMember($role), 'staff')
        ->get('/einstellungen/nummernkreise')
        ->assertNotFound();

    $this->actingAs(staffMember($role), 'staff')
        ->patch("/einstellungen/nummernkreise/{$range->public_id}", [
            'prefix' => 'XX',
            'reset_rule' => NumberRangeResetRule::Yearly->value,
            'starting_counter' => 99,
        ])
        ->assertNotFound();

    expect($range->fresh()->prefix)->not->toBe('XX')
        ->and($range->fresh()->starting_counter)->toBe(1);
})->with([
    StaffRole::Manager,
    StaffRole::Contributor,
    StaffRole::Reader,
]);

it('locks starting_counter in the studio timezone once a number has been issued for that year', function () {
    $admin = staffMember(StaffRole::Admin);
    app(UpdateStudioSetting::class)('timezone', 'Europe/Berlin', $admin);
    // 00:30 on 1 January 2032 in Berlin, still 31 December 2031 in UTC.
    $this->travelTo(CarbonImmutable::parse('2031-12-31 23:30', 'UTC'));

    $invoiceRange = NumberRange::query()->where('document_type', DocumentType::Invoice)->firstOrFail();
    $creditRange = NumberRange::query()->where('document_type', DocumentType::CreditNote)->firstOrFail();

    app(AllocateDocumentNumber::class)(config('tenancy.tenant_id'), null, DocumentType::Invoice);

    expect($invoiceRange->fresh()->hasIssued())->toBeTrue()
        ->and($creditRange->fresh()->hasIssued())->toBeFalse();

    $this->actingAs($admin, 'staff')
        ->patch("/einstellungen/nummernkreise/{$invoiceRange->public_id}", [
            'prefix' => $invoiceRange->prefix,
            'reset_rule' => $invoiceRange->reset_rule->value,
            'starting_counter' => 42,
        ])
        ->assertSessionHasErrors('starting_counter');

    $this->actingAs($admin, 'staff')
        ->patch("/einstellungen/nummernkreise/{$creditRange->public_id}", [
            'prefix' => $creditRange->prefix,
            'reset_rule' => $creditRange->reset_rule->value,
            'starting_counter' => 10,
        ])
        ->assertRedirect('/einstellungen/nummernkreise');

    expect($invoiceRange->fresh()->starting_counter)->toBe(1)
        ->and($creditRange->fresh()->starting_counter)->toBe(10);
});

it('rejects editing a number range belonging to another tenant', function () {
    $admin = staffMember(StaffRole::Admin);
    $otherTenant = (string) Str::uuid();
    $foreign = NumberRange::factory()->create([
        'tenant_id' => $otherTenant,
        'document_type' => DocumentType::Invoice,
        'prefix' => 'FR',
        'starting_counter' => 1,
    ]);

    $this->actingAs($admin, 'staff')
        ->patch("/einstellungen/nummernkreise/{$foreign->public_id}", [
            'prefix' => 'ZZ',
            'reset_rule' => NumberRangeResetRule::Yearly->value,
            'starting_counter' => 50,
        ])
        ->assertNotFound();

    expect(NumberRange::withoutGlobalScope('tenant')->whereKey($foreign->id)->value('prefix'))->toBe('FR')
        ->and(NumberRange::withoutGlobalScope('tenant')->whereKey($foreign->id)->value('starting_counter'))->toBe(1);
});

it('rejects a stale tab saving starting_counter after another tab issued the first number', function () {
    $admin = staffMember(StaffRole::Admin);
    $range = NumberRange::query()->where('document_type', DocumentType::Quote)->firstOrFail();

    $initial = $this->actingAs($admin, 'staff')
        ->get('/einstellungen/nummernkreise')
        ->assertOk()
        ->viewData('page')['props']['ranges'];

    $quoteRow = collect($initial)->firstWhere('documentType', DocumentType::Quote->value);
    expect($quoteRow['canSetStartingCounter'])->toBeTrue();

    // Another tab issues the first quote before this tab submits.
    app(AllocateDocumentNumber::class)(config('tenancy.tenant_id'), null, DocumentType::Quote);

    $this->actingAs($admin, 'staff')
        ->patch("/einstellungen/nummernkreise/{$range->public_id}", [
            'prefix' => $range->prefix,
            'reset_rule' => $range->reset_rule->value,
            'starting_counter' => 50,
        ])
        ->assertSessionHasErrors('starting_counter');

    expect($range->fresh()->starting_counter)->toBe(1);
});

it('scopes api number-ranges reads to the current tenant and exposes no api write route', function () {
    $admin = staffMember(StaffRole::Admin);
    $manager = staffMember(StaffRole::Manager);
    $otherTenant = (string) Str::uuid();

    NumberRange::factory()->create([
        'tenant_id' => $otherTenant,
        'document_type' => DocumentType::Invoice,
        'prefix' => 'OT',
        'starting_counter' => 99,
    ]);

    $ownRange = NumberRange::query()->where('document_type', DocumentType::Invoice)->firstOrFail();
    $adminBearer = 'Bearer '.$admin->createToken('mcp', [Capability::ManageSettings->value])->plainTextToken;
    $managerBearer = 'Bearer '.$manager->createToken('mcp', [Capability::ManageSettings->value])->plainTextToken;

    useSurface(Surface::API);

    $response = $this->withHeader('Authorization', $adminBearer)
        ->getJson('/api/number-ranges')
        ->assertOk();

    expect(collect($response->json('data'))->pluck('prefix'))->not->toContain('OT');

    Auth::forgetGuards();

    $this->withHeader('Authorization', $managerBearer)
        ->getJson('/api/number-ranges')
        ->assertForbidden();

    Auth::forgetGuards();

    $this->withHeader('Authorization', $adminBearer)
        ->withHeader('Idempotency-Key', 'nr-write')
        ->patchJson("/api/number-ranges/{$ownRange->public_id}", [
            'prefix' => 'ZZ',
            'reset_rule' => NumberRangeResetRule::Yearly->value,
            'starting_counter' => 20,
        ])
        ->assertNotFound();
});

<?php

use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\WorkflowDefinition;
use App\Catalog\Models\Package;
use App\Crm\Models\ProjectType;
use App\Crm\Models\Stage;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Gallery\Models\GalleryPreset;
use App\Integration\Enums\IntegrationKind;
use App\Integration\Models\StudioIntegration;
use App\Models\StaffInvitation;
use App\Models\StudioSettings;
use App\Numbering\Actions\AllocateDocumentNumber;
use App\Numbering\Enums\DocumentType;
use App\Numbering\Models\NumberRange;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('serves the settings overview to an admin without integer ids or secrets', function () {
    $admin = staffMember(StaffRole::Admin);
    app(UpdateStudioSetting::class)('display_name', 'Nordlicht Fotografie', $admin);
    app(UpdateStudioSetting::class)('bank_iban', 'DE02120300000000202051', $admin);
    StudioSettings::query()->update([
        'payments_stripe_test_secret_key' => 'sk_test_secret_123456',
        'payments_stripe_live_secret_key' => 'sk_live_secret_654321',
    ]);
    StudioSettings::forgetCurrent();

    $page = $this->actingAs($admin, 'staff')
        ->get('/einstellungen')
        ->assertOk()
        ->viewData('page');

    $props = $page['props'];
    $overviewEncoded = json_encode(Arr::only($props, ['missing', 'missingForQuote', 'missingForInvoice', 'areas', 'team']));
    $allEncoded = json_encode($props);

    expect($page['component'])->toBe('Settings/Overview')
        ->and(integerIdPaths($props))->toBe([])
        ->and($overviewEncoded)->not->toContain('DE02120300000000202051')
        ->and($allEncoded)->not->toContain('sk_test_secret_123456')
        ->and($allEncoded)->not->toContain('sk_live_secret_654321')
        ->and($props)->toHaveKeys(['missing', 'missingForQuote', 'missingForInvoice', 'areas', 'team']);
});

it('hides the settings overview from roles without ManageSettings', function (StaffRole $role) {
    $this->actingAs(staffMember($role), 'staff')
        ->get('/einstellungen')
        ->assertNotFound();
})->with([
    StaffRole::Manager,
    StaffRole::Contributor,
    StaffRole::Reader,
]);

it('reports readiness gaps from StudioReadiness and clears them once filled', function () {
    $admin = staffMember(StaffRole::Admin);

    StudioSettings::query()->update([
        'legal_name' => null,
        'legal_form' => 'GmbH',
        'representative' => null,
        'street' => null,
        'postcode' => null,
        'city' => null,
        'tax_number' => null,
        'vat_id' => null,
        'register_number' => null,
        'register_court' => null,
        'bank_account_holder' => null,
        'bank_iban' => null,
        'portal_legal_widerruf_url' => null,
        'portal_legal_widerruf_family' => null,
    ]);
    StudioSettings::forgetCurrent();

    $props = $this->actingAs($admin, 'staff')->get('/einstellungen')->assertOk()->viewData('page')['props'];
    $missingByKey = collect($props['missing'])->keyBy('key');

    expect($props['missingForQuote'])->toContain('legal_name', 'representative', 'street', 'postcode', 'city', 'widerruf')
        ->and($props['missingForInvoice'])->toContain('bank_account_holder', 'bank_iban', 'tax_number', 'register_number', 'register_court')
        ->and($missingByKey->keys()->all())->toEqualCanonicalizing(['legal_entity', 'tax', 'register', 'bank', 'widerruf'])
        ->and($missingByKey['bank']['href'])->toBe('/einstellungen/zahlung')
        ->and($missingByKey['widerruf']['href'])->toBe('/einstellungen/impressum-agb')
        ->and($missingByKey['legal_entity']['href'])->toBe('/einstellungen/allgemein');

    StudioSettings::query()->update([
        'legal_name' => 'Nordlicht Fotografie GmbH',
        'representative' => 'Lena Licht',
        'street' => 'Markt 1',
        'postcode' => '07743',
        'city' => 'Jena',
        'tax_number' => '162/123/45678',
        'register_number' => 'HRB 12345',
        'register_court' => 'Amtsgericht Jena',
        'bank_account_holder' => 'Nordlicht Fotografie GmbH',
        'bank_iban' => 'DE89370400440532013000',
        'portal_legal_widerruf_url' => 'https://example.test/widerruf',
    ]);
    StudioSettings::forgetCurrent();

    $cleared = $this->actingAs($admin, 'staff')->get('/einstellungen')->assertOk()->viewData('page')['props'];

    expect($cleared['missing'])->toBe([])
        ->and($cleared['missingForQuote'])->toBe([])
        ->and($cleared['missingForInvoice'])->toBe([]);
});

it('summarises every settings area and team status from live studio state', function () {
    $admin = staffMember(StaffRole::Admin);
    $member = staffMember(StaffRole::Contributor);
    $member->forceFill(['telegram_chat_id' => '12345678'])->save();

    StaffInvitation::create([
        'email' => 'bald@nordlicht.test',
        'name' => 'Mara Brandt',
        'role' => StaffRole::Contributor,
        'token_hash' => StaffInvitation::hash('soon-token'),
        'expires_at' => now()->addHours(20),
        'invited_by_id' => $admin->id,
    ]);
    StaffInvitation::create([
        'email' => 'spaeter@nordlicht.test',
        'name' => 'Tom Spät',
        'role' => StaffRole::Reader,
        'token_hash' => StaffInvitation::hash('later-token'),
        'expires_at' => now()->addDays(6),
        'invited_by_id' => $admin->id,
    ]);

    StudioSettings::query()->update([
        'display_name' => 'Nordlicht Fotografie',
        'city' => 'Jena',
        'mail_from_address' => 'hallo@nordlicht.test',
        'payment_term_days' => 14,
        'bank_iban' => 'DE89370400440532013000',
        'portal_maintenance_enabled' => false,
        'portal_accept_quotes_enabled' => true,
        'portal_legal_agb_url' => 'https://example.test/agb',
        'portal_legal_widerruf_url' => null,
        'portal_legal_widerruf_family' => null,
        'retention_months' => 24,
        'workflows_paused' => true,
    ]);
    StudioSettings::forgetCurrent();

    Package::factory()->count(2)->create(['is_active' => true]);
    Package::factory()->create(['is_active' => false]);
    DocumentTemplate::factory()->count(2)->create(['type' => DocumentTemplateType::Contract, 'is_current' => true]);
    GalleryPreset::factory()->count(3)->create();
    WorkflowDefinition::create([
        'key' => 'test-wf-active',
        'name' => 'Aktiv',
        'mode' => WorkflowMode::Automatic,
    ]);
    WorkflowDefinition::create([
        'key' => 'test-wf-off',
        'name' => 'Aus',
        'mode' => WorkflowMode::Off,
    ]);
    StudioIntegration::create([
        'kind' => IntegrationKind::Ai,
        'enabled' => true,
        'config' => ['provider' => 'anthropic', 'model' => 'claude-sonnet'],
    ]);

    $invoiceRange = NumberRange::query()->where('document_type', DocumentType::Invoice)->firstOrFail();
    $expectedNextInvoice = app(AllocateDocumentNumber::class)->preview($invoiceRange);

    $props = $this->actingAs($admin, 'staff')->get('/einstellungen')->assertOk()->viewData('page')['props'];
    $areas = $props['areas'];

    expect($areas['general'])->toMatchArray([
        'href' => '/einstellungen/allgemein',
        'displayName' => 'Nordlicht Fotografie',
        'city' => 'Jena',
    ])
        ->and($areas['email'])->toMatchArray([
            'href' => '/einstellungen/email',
            'fromAddress' => 'hallo@nordlicht.test',
        ])
        ->and($areas['payment'])->toMatchArray([
            'href' => '/einstellungen/zahlung',
            'paymentTermDays' => 14,
            'ibanPresent' => true,
        ])
        ->and($areas['layout']['href'])->toBe('/einstellungen/layout')
        ->and($areas['numbering'])->toMatchArray([
            'href' => '/einstellungen/nummernkreise',
            'nextInvoiceNumber' => $expectedNextInvoice,
        ])
        ->and($areas['portal'])->toMatchArray([
            'href' => '/einstellungen/portal',
            'open' => true,
            'acceptQuotesEnabled' => true,
        ])
        ->and($areas['portalContact']['href'])->toBe('/einstellungen/portal/kontakt')
        ->and($areas['imprintTerms'])->toMatchArray([
            'href' => '/einstellungen/impressum-agb',
            'impressum' => true,
            'agb' => true,
            'widerruf' => false,
        ])
        ->and($areas['stages']['href'])->toBe('/auftraege/einstellungen/stufen')
        ->and($areas['contracts'])->toMatchArray([
            'href' => '/einstellungen/vertraege',
            'templateCount' => 2,
        ])
        ->and($areas['packages'])->toMatchArray([
            'href' => '/pakete',
            'activeCount' => 2,
        ])
        ->and($areas['templates'])->toMatchArray([
            'href' => '/vorlagen',
            'galleryPresetCount' => 3,
        ])
        ->and($areas['workflows'])->toMatchArray([
            'href' => '/workflows',
            'paused' => true,
        ])
        ->and($areas['retention'])->toMatchArray([
            'href' => '/einstellungen/aufbewahrung',
            'months' => 24,
        ])
        ->and($areas['telegram'])->toMatchArray([
            'href' => '/einstellungen/telegram',
            'connectedCount' => 1,
        ])
        ->and($areas['export']['href'])->toBe('/einstellungen/export')
        ->and($areas['ai'])->toMatchArray([
            'href' => '/einstellungen/ki',
            'enabled' => true,
        ])
        ->and($areas['audit'])->toMatchArray([
            'href' => '/einstellungen/protokoll',
            'available' => true,
        ])
        ->and($areas['deletion'])->toMatchArray([
            'href' => '/einstellungen/studio-loeschen',
            'available' => true,
            'scheduledAt' => null,
        ])
        ->and($props['team'])->toMatchArray([
            'href' => '/team',
            'memberCount' => 2,
            'pendingInvitationCount' => 2,
            'expiringInvitationCount' => 1,
        ]);
});

it('excludes rows from another tenant in overview counts', function () {
    $admin = staffMember(StaffRole::Admin);
    $otherTenant = (string) Str::uuid();

    $baseline = $this->actingAs($admin, 'staff')->get('/einstellungen')->assertOk()->viewData('page')['props'];

    $otherUserId = DB::table('users')->insertGetId([
        'tenant_id' => $otherTenant,
        'public_id' => strtolower(Str::random(24)),
        'name' => 'Fremder Fotograf',
        'email' => 'fremd@other.test',
        'password' => bcrypt('secret'),
        'role' => StaffRole::Admin->value,
        'telegram_chat_id' => '99999999',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('staff_invitations')->insert([
        'tenant_id' => $otherTenant,
        'public_id' => strtolower(Str::random(24)),
        'email' => 'fremd-inv@other.test',
        'name' => 'Fremd Eingeladen',
        'role' => StaffRole::Contributor->value,
        'token_hash' => StaffInvitation::hash('other-tenant-token'),
        'expires_at' => now()->addHours(12),
        'invited_by_id' => $otherUserId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Package::factory()->create(['tenant_id' => $otherTenant, 'is_active' => true]);
    GalleryPreset::factory()->create(['tenant_id' => $otherTenant]);
    Stage::factory()->create(['tenant_id' => $otherTenant, 'is_active' => true]);
    ProjectType::factory()->create(['tenant_id' => $otherTenant, 'is_active' => true]);

    $after = $this->actingAs($admin, 'staff')->get('/einstellungen')->assertOk()->viewData('page')['props'];

    expect($after['team'])->toBe($baseline['team'])
        ->and($after['areas']['packages']['activeCount'])->toBe($baseline['areas']['packages']['activeCount'])
        ->and($after['areas']['templates']['galleryPresetCount'])->toBe($baseline['areas']['templates']['galleryPresetCount'])
        ->and($after['areas']['stages'])->toBe($baseline['areas']['stages'])
        ->and($after['areas']['telegram']['connectedCount'])->toBe($baseline['areas']['telegram']['connectedCount']);
});

it('keeps the admin overview off the api surface and enforces ManageSettings on api reads', function () {
    $admin = staffMember(StaffRole::Admin);
    $manager = staffMember(StaffRole::Manager);

    $adminBearer = 'Bearer '.$admin->createToken('mcp', [Capability::ManageSettings->value])->plainTextToken;
    $managerBearer = 'Bearer '.$manager->createToken('mcp', [Capability::ManageSettings->value])->plainTextToken;

    useSurface(Surface::API);

    $this->withHeader('Authorization', $adminBearer)->getJson('/api/einstellungen')->assertNotFound();
    $this->withHeader('Authorization', $adminBearer)->getJson('/einstellungen')->assertNotFound();
    $this->withHeader('Authorization', $adminBearer)->getJson('/api/studio-settings')->assertOk();
    $this->withHeader('Authorization', $adminBearer)->getJson('/api/number-ranges')->assertOk();

    Auth::forgetGuards();

    $this->withHeader('Authorization', $managerBearer)->getJson('/api/studio-settings')->assertForbidden();
    $this->withHeader('Authorization', $managerBearer)->getJson('/api/number-ranges')->assertForbidden();
});

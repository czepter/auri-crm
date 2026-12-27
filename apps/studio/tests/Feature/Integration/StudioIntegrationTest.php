<?php

use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Actions\ResolveIntegration;
use App\Integration\Enums\IntegrationKind;
use App\Integration\Models\ApiToken;
use App\Integration\Models\StudioIntegration;
use App\Integration\Support\IntegrationCipher;
use App\Models\AuditLog;
use App\Support\Observability\ScrubSensitiveData;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Sentry\Event as SentryEvent;

uses(RefreshDatabase::class);

const PLAIN_KEY = 'sk-ant-test-0123456789-WXYZ';

function integrationTestKek(): string
{
    return 'base64:'.base64_encode(random_bytes(32));
}

beforeEach(fn () => config(['integrations.kek' => integrationTestKek()]));

it('reports not configured without a KEK instead of failing', function () {
    config(['integrations.kek' => null]);
    $admin = staffMember(StaffRole::Admin);

    $this->actingAs($admin, 'staff')->getJson('/integrationen/status')
        ->assertOk()
        ->assertJsonPath('data.configured', false)
        ->assertJsonPath('data.integrations.0.active', false);

    $this->actingAs($admin, 'staff')->putJson('/einstellungen/integrationen/ai', ['secret' => PLAIN_KEY])->assertStatus(409);
    $this->artisan('integrations:check')->assertSuccessful();
    expect(app(ResolveIntegration::class)(config('tenancy.tenant_id'), IntegrationKind::Ai))->toBeNull();
});

it('treats a malformed KEK as not configured', function () {
    config(['integrations.kek' => 'base64:short']);

    expect(IntegrationCipher::fromConfig()->configured())->toBeFalse();
});

it('keeps the plaintext out of the row, responses, audit log and logs', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
        $logged[] = $e->message.json_encode($e->context);
    });
    Http::fake(['api.anthropic.com/*' => Http::response(['error' => PLAIN_KEY], 401)]);
    $admin = staffMember(StaffRole::Admin);

    $saved = $this->actingAs($admin, 'staff')
        ->putJson('/einstellungen/integrationen/ai', ['secret' => PLAIN_KEY, 'enabled' => true, 'config' => ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5']])
        ->assertOk()
        ->assertJsonPath('data.last4', 'WXYZ')
        ->assertJsonPath('data.config.model', 'claude-sonnet-5-5');
    $tested = $this->actingAs($admin, 'staff')->postJson('/einstellungen/integrationen/ai/test')
        ->assertOk()
        ->assertJsonPath('data.status', 'error')
        ->assertJsonPath('data.errorCode', 'unauthorized');
    $status = $this->actingAs($admin, 'staff')->getJson('/integrationen/status')->assertOk();

    $row = json_encode(DB::table('studio_integrations')->first());
    $audit = AuditLog::query()->where('event', 'like', 'integration.%')->get()->toJson();

    foreach ([$saved->getContent(), $tested->getContent(), $status->getContent(), $row, $audit, implode("\n", $logged)] as $haystack) {
        expect($haystack)->not->toContain(PLAIN_KEY)->not->toContain('0123456789');
    }
    expect(AuditLog::query()->where('event', 'integration.saved')->sole()->context)
        ->toBe(['kind' => 'ai', 'changed' => ['secret', 'config', 'enabled']]);
});

it('marks a working key connected', function () {
    Http::fake(['zernio.com/*' => Http::response(['accounts' => []])]);
    $admin = staffMember(StaffRole::Admin);

    $this->actingAs($admin, 'staff')->putJson('/einstellungen/integrationen/whatsapp_zernio', ['secret' => PLAIN_KEY, 'enabled' => true])->assertOk();
    $this->artisan('integrations:check')->assertSuccessful();

    expect(StudioIntegration::query()->sole())->status->value->toBe('connected')->status_checked_at->not->toBeNull();
    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer '.PLAIN_KEY));
    $this->actingAs($admin, 'staff')->getJson('/integrationen/status')
        ->assertJsonPath('data.integrations.1.kind', 'whatsapp_zernio')
        ->assertJsonPath('data.integrations.1.active', true);
});

it('does not decrypt a secret under another studio or kind', function () {
    $cipher = IntegrationCipher::fromConfig();
    $sealed = $cipher->encrypt(PLAIN_KEY, 'studio-a', IntegrationKind::Ai);

    expect($cipher->decrypt($sealed['ciphertext'], $sealed['nonce'], $sealed['version'], 'studio-a', IntegrationKind::Ai))->toBe(PLAIN_KEY);
    expect(fn () => $cipher->decrypt($sealed['ciphertext'], $sealed['nonce'], $sealed['version'], 'studio-b', IntegrationKind::Ai))->toThrow(RuntimeException::class);
    expect(fn () => $cipher->decrypt($sealed['ciphertext'], $sealed['nonce'], $sealed['version'], 'studio-a', IntegrationKind::WhatsappZernio))->toThrow(RuntimeException::class);
});

it('re-encrypts every secret under a rotated KEK', function () {
    $old = integrationTestKek();
    $new = integrationTestKek();
    config(['integrations.kek' => $old]);
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->putJson('/einstellungen/integrationen/ai', ['secret' => PLAIN_KEY])->assertOk();
    $before = StudioIntegration::query()->sole()->secret_ciphertext;

    config(['integrations.kek' => "2:{$new},1:{$old}"]);
    $this->artisan('integrations:rotate-key')->assertSuccessful();

    $row = StudioIntegration::query()->sole();
    expect($row->secret_key_version)->toBe(2)->and($row->secret_ciphertext)->not->toBe($before);

    config(['integrations.kek' => "2:{$new}"]);
    expect(app(ResolveIntegration::class)(config('tenancy.tenant_id'), IntegrationKind::Ai)->secret())->toBe(PLAIN_KEY);
});

it('lets only the admin change, test or remove an integration', function (StaffRole $role) {
    $this->actingAs(staffMember($role), 'staff')->getJson('/integrationen/status')->assertOk();
    $this->actingAs(staffMember($role), 'staff')->putJson('/einstellungen/integrationen/ai', ['secret' => PLAIN_KEY])->assertNotFound();
    $this->actingAs(staffMember($role), 'staff')->postJson('/einstellungen/integrationen/ai/test')->assertNotFound();
    $this->actingAs(staffMember($role), 'staff')->deleteJson('/einstellungen/integrationen/ai')->assertNotFound();

    expect(StudioIntegration::query()->count())->toBe(0);
})->with([StaffRole::Manager, StaffRole::Contributor, StaffRole::Reader]);

it('removes an integration and audits it', function () {
    $admin = staffMember(StaffRole::Admin);
    $this->actingAs($admin, 'staff')->putJson('/einstellungen/integrationen/ai', ['secret' => PLAIN_KEY])->assertOk();

    $this->actingAs($admin, 'staff')->deleteJson('/einstellungen/integrationen/ai')->assertNoContent();

    expect(StudioIntegration::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('event', 'integration.removed')->exists())->toBeTrue();
});

it('lets an api token read the status but never set a key', function () {
    StudioIntegration::query()->create(['kind' => IntegrationKind::Ai, 'enabled' => true, 'secret_last4' => 'WXYZ']);
    useSurface(Surface::API);
    $token = bearerToken(ApiToken::factory()->withScopes(...Capability::cases())->create());

    $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/integrations/status')
        ->assertOk()
        ->assertJsonPath('data.integrations.0.last4', 'WXYZ');
    $this->withHeader('Authorization', 'Bearer '.$token)->putJson('/api/einstellungen/integrationen/ai', ['secret' => PLAIN_KEY])->assertNotFound();
    $this->withHeader('Authorization', 'Bearer '.$token)->putJson('/einstellungen/integrationen/ai', ['secret' => PLAIN_KEY])->assertNotFound();
});

it('scrubs a secret field before it reaches error tracking', function () {
    $event = SentryEvent::createEvent();
    $event->setRequest(['data' => ['secret' => PLAIN_KEY, 'api_key' => PLAIN_KEY]]);

    expect((new ScrubSensitiveData)($event)->getRequest()['data'])->toBe(['secret' => '[Filtered]', 'api_key' => '[Filtered]']);
});

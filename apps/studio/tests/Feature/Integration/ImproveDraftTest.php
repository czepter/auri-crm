<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Integration\Actions\ImproveDraft;
use App\Integration\Enums\IntegrationKind;
use App\Integration\Enums\IntegrationStatus;
use App\Integration\Models\StudioIntegration;
use App\Integration\Support\IntegrationCipher;
use App\Support\DraftImprovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['integrations.kek' => 'base64:'.base64_encode(random_bytes(32))]);
    Http::preventStrayRequests();
});

function aiKey(): string
{
    return 'sk-test-ai-secret-9876';
}

function aiIntegration(string $provider = 'anthropic', array $attributes = []): StudioIntegration
{
    $sealed = IntegrationCipher::fromConfig()->encrypt(aiKey(), config('tenancy.tenant_id'), IntegrationKind::Ai);

    return StudioIntegration::query()->create([
        'kind' => IntegrationKind::Ai,
        'enabled' => true,
        'config' => ['provider' => $provider, 'model' => ''],
        'secret_ciphertext' => $sealed['ciphertext'],
        'secret_nonce' => $sealed['nonce'],
        'secret_key_version' => $sealed['version'],
        'secret_last4' => '9876',
        'status' => IntegrationStatus::Connected,
        ...$attributes,
    ]);
}

function aiAnswers(string $text): void
{
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => $text]]])]);
}

function improve(string $text): DraftImprovement
{
    return app(ImproveDraft::class)(config('tenancy.tenant_id'), $text);
}

it('sends the provider masked facts and puts them back afterwards', function () {
    aiIntegration();
    aiAnswers('Wir freuen uns auf dich, {Vorname}: am {#1} für {#2} €.');

    $result = improve('Hallo {Vorname}, Termin 12.06.2027, Preis 1.200,00 €.');

    expect($result->aiUsed)->toBeTrue()
        ->and($result->text)->toBe('Wir freuen uns auf dich, {Vorname}: am 12.06.2027 für 1.200,00 €.');
    Http::assertSent(fn (Request $request) => $request->hasHeader('x-api-key', aiKey())
        && ! str_contains($request->body(), '12.06.2027')
        && str_contains($request->body(), '{#1}'));
});

it('keeps the template when the answer changes the placeholders', function (string $answer) {
    aiIntegration();
    aiAnswers($answer);

    $result = improve('Hallo {Vorname}, dein Termin ist am {Wunschtermin}.');

    expect($result)->aiUsed->toBeFalse()
        ->text->toBe('Hallo {Vorname}, dein Termin ist am {Wunschtermin}.')
        ->notice->toBe(DraftImprovement::REJECTED);
})->with([
    'removed' => 'Hallo {Vorname}, bis bald.',
    'renamed' => 'Hallo {Vorname}, dein Termin ist am {Termin}.',
    'repeated' => 'Hallo {Vorname} {Vorname}, am {Wunschtermin}.',
    'new digits' => 'Hallo {Vorname}, am {Wunschtermin} um 14 Uhr.',
]);

it('keeps the template after a timeout, retrying once', function () {
    aiIntegration();
    $attempts = 0;
    Http::fake(function () use (&$attempts) {
        $attempts++;

        throw new ConnectionException('timed out');
    });

    $result = improve('Danke, {Vorname}.');

    expect($result)->aiUsed->toBeFalse()->text->toBe('Danke, {Vorname}.')->notice->toBe(DraftImprovement::UNAVAILABLE)
        ->and($attempts)->toBe(2);
});

it('uses no AI without a key, when off or without a KEK', function (Closure $setup) {
    $setup();
    Http::fake();

    expect(improve('Danke.'))->aiUsed->toBeFalse()->text->toBe('Danke.');
    Http::assertNothingSent();
})->with([
    'no row' => fn () => fn () => null,
    'off' => fn () => fn () => aiIntegration(attributes: ['enabled' => false]),
    'no secret' => fn () => fn () => aiIntegration(attributes: ['secret_ciphertext' => null]),
    'no KEK' => fn () => function () {
        aiIntegration();
        config(['integrations.kek' => null]);
    },
]);

it('marks the integration failed on a refused key and logs no key', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
        $logged[] = $e->message.json_encode($e->context);
    });
    $integration = aiIntegration();
    Http::fake(['api.anthropic.com/*' => Http::response(['error' => aiKey()], 401)]);

    expect(improve('Danke.'))->text->toBe('Danke.');

    expect($integration->fresh())->status->toBe(IntegrationStatus::Error)->status_error_code->toBe('unauthorized')
        ->and(implode("\n", $logged))->not->toBeEmpty()->not->toContain(aiKey());
});

it('calls each allowed provider at its fixed host', function (string $provider, string $host) {
    aiIntegration($provider);
    Http::fake([$host.'/*' => Http::response(['choices' => [['message' => ['content' => 'Danke dir.']]]])]);

    expect(improve('Danke.'))->text->toBe('Danke dir.');
    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), "https://{$host}/v1/chat/completions")
        && $request->hasHeader('Authorization', 'Bearer '.aiKey()));
})->with([
    ['openai', 'api.openai.com'],
    ['mistral', 'api.mistral.ai'],
]);

function aiWorkflowRun(array $params): WorkflowRun
{
    $case = ClientCase::factory()->create();
    $case->attachContact(Contact::factory()->create(['name' => 'Lena Berger', 'email' => 'lena@example.com']), CaseContactRole::Primary);
    $definition = WorkflowDefinition::create(['key' => 'anfrage', 'name' => 'Anfrage', 'mode' => WorkflowMode::Draft]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'a'],
            ['id' => 'a', 'type' => 'action', 'params' => $params, 'next' => 'end'],
            ['id' => 'end', 'type' => 'end', 'params' => []],
        ]],
        'published_at' => now(),
    ]);

    return app(AdvanceWorkflowRun::class)(WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => 'start',
        'dedupe_key' => 'inquiry_received:1',
    ]));
}

it('drafts the improved mail and notes it in the run log', function () {
    Notification::fake();
    aiIntegration();
    aiAnswers('Schön, dass du dich meldest, {Vorname}.');

    $run = aiWorkflowRun(['kind' => 'message', 'channel' => 'mail', 'subject' => 'Anfrage', 'body' => 'Danke für deine Anfrage, {Vorname}.', 'stop_on_reply' => false, 'ai' => true]);

    expect(WorkflowDraft::query()->sole())
        ->body->toContain("\n\nSchön, dass du dich meldest, Lena.\n\n")
        ->ai_used->toBeTrue()
        ->and($run->logs()->sole())->ai_used->toBeTrue()->reason_text->toBe('mit KI verbessert');
});

it('drafts the template text when the AI is unavailable', function () {
    Notification::fake();
    Http::fake();

    $run = aiWorkflowRun(['kind' => 'message', 'channel' => 'mail', 'subject' => 'Anfrage', 'body' => 'Danke, {Vorname}.', 'stop_on_reply' => false, 'ai' => true]);

    expect(WorkflowDraft::query()->sole())
        ->body->toContain("\n\nDanke, Lena.\n\n")
        ->ai_used->toBeFalse()
        ->ai_notice->toBe(DraftImprovement::UNAVAILABLE)
        ->and($run->logs()->sole())->ai_used->toBeFalse()->reason_text->toBe(DraftImprovement::UNAVAILABLE);
    Http::assertNothingSent();
});

it('drops the AI mark when the draft is written anew from its template', function () {
    Notification::fake();
    aiIntegration();
    aiAnswers('Schön, dass du dich meldest, {Vorname}.');
    aiWorkflowRun(['kind' => 'message', 'channel' => 'mail', 'subject' => 'Anfrage', 'body' => 'Danke, {Vorname}.', 'stop_on_reply' => false, 'ai' => true]);
    $draft = WorkflowDraft::query()->sole();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/posteingang/workflow-entwuerfe/{$draft->public_id}/erneuern");

    expect($draft->fresh())->ai_used->toBeFalse()->ai_notice->toBeNull()->body->toContain("\n\nDanke, Lena.\n\n");
});

it('offers the AI action under Entwürfe only while AI is active', function (bool $connected) {
    Notification::fake();
    if ($connected) {
        aiIntegration();
    }

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->get('/posteingang/entwuerfe')
        ->assertInertia(fn ($page) => $page->where('aiActive', $connected));
})->with(['active' => true, 'off' => false]);

it('rewrites an open draft from its template with AI, sending only the template', function () {
    Notification::fake();
    aiWorkflowRun(['kind' => 'message', 'channel' => 'mail', 'subject' => 'Anfrage', 'body' => 'Danke, {Vorname}.', 'stop_on_reply' => false]);
    $draft = WorkflowDraft::query()->sole();
    aiIntegration();
    aiAnswers('Wie schön, von dir zu hören, {Vorname}.');

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/posteingang/workflow-entwuerfe/{$draft->public_id}/ki")
        ->assertRedirect("/posteingang/entwuerfe?entwurf={$draft->public_id}");

    expect($draft->fresh())->ai_used->toBeTrue()->body->toContain("\n\nWie schön, von dir zu hören, Lena.\n\n");
    Http::assertSent(fn (Request $request) => str_contains($request->body(), 'Danke, {Vorname}.') && ! str_contains($request->body(), 'Lena'));
});

it('keeps the template text and shows why when the AI answer breaks a placeholder', function () {
    Notification::fake();
    aiWorkflowRun(['kind' => 'message', 'channel' => 'mail', 'subject' => 'Anfrage', 'body' => 'Danke, {Vorname}.', 'stop_on_reply' => false]);
    $draft = WorkflowDraft::query()->sole();
    aiIntegration();
    aiAnswers('Danke dir.');

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/posteingang/workflow-entwuerfe/{$draft->public_id}/ki");

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->get('/posteingang/entwuerfe')
        ->assertInertia(fn ($page) => $page->where('drafts.0.aiUsed', false)
            ->where('drafts.0.aiNotice', DraftImprovement::REJECTED)
            ->where('drafts.0.body', fn (string $body) => str_contains($body, 'Danke, Lena.')));
});

it('tells the workflow editor whether AI is active', function (bool $connected) {
    if ($connected) {
        aiIntegration();
    }
    $workflow = WorkflowDefinition::create(['key' => 'anfrage', 'name' => 'Anfrage']);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->get("/einstellungen/workflows/{$workflow->public_id}")
        ->assertInertia(fn ($page) => $page->where('studio.ai', $connected));
})->with(['active' => true, 'off' => false]);

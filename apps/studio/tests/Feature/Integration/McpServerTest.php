<?php

use App\Catalog\Models\Package;
use App\Catalog\Models\PackageItem;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadStage;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Crm\Models\FormTemplate;
use App\Crm\Models\InternalNote;
use App\Crm\Models\Lead;
use App\Crm\Models\ProjectField;
use App\Crm\Models\Shoot;
use App\Crm\Notifications\Studio\InquiryReceived;
use App\Enums\Capability;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\User;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Mcp\Request as McpRequest;
use Opis\JsonSchema\Validator;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::API);
});

function mcpTool(string $name): ApiTool
{
    return new ApiTool(collect(CrmServer::definitions())->firstWhere('name', $name));
}

/**
 * The bearer a tool call travels with. Over HTTP it is whichever token
 * opened the MCP session, and ApiCall reads it off the request — so a test
 * puts it there rather than on the sub-request it cannot see.
 */
function mcpBearer(Capability ...$scopes): ApiToken
{
    $token = ApiToken::factory()->withScopes(...$scopes)->create();

    request()->headers->set('Authorization', 'Bearer '.bearerToken($token));

    return $token;
}

it('describes every tool it registers', function () {
    $tools = collect(CrmServer::definitions())->map(fn ($definition) => new ApiTool($definition));

    expect($tools->map->name()->duplicates())->toBeEmpty();

    $tools->each(function (ApiTool $tool) {
        expect($tool->toArray())
            ->toHaveKeys(['name', 'title', 'description', 'inputSchema'])
            ->and($tool->description())->not->toBeEmpty();
    });
});

it('answers a read tool from the api surface', function () {
    mcpBearer(Capability::ManageLeads);

    Lead::factory()->for(ClientCase::factory(), 'case')->create(['stage' => LeadStage::New]);

    CrmServer::tool(mcpTool('pipeline_snapshot'))
        ->assertOk()
        ->assertSee('"stage":"new"');
});

it('refuses a tool the token holds no scope for', function () {
    mcpBearer(Capability::ManageContacts);

    CrmServer::tool(mcpTool('pipeline_snapshot'))
        ->assertHasErrors()
        ->assertSee('403');
});

it('reports what the api surface refused', function () {
    mcpBearer(Capability::ViewAllCases);

    CrmServer::tool(mcpTool('get_case'), ['case' => 'nobody'])
        ->assertHasErrors()
        ->assertSee('404');
});

it('writes through the api surface', function () {
    User::factory()->create();
    Notification::fake();
    mcpBearer(Capability::ManageLeads);

    CrmServer::tool(mcpTool('capture_lead'), captureArguments())->assertOk();

    expect(Lead::count())->toBe(1);
    Notification::assertSentTimes(InquiryReceived::class, 1);
});

/**
 * The idempotency key is built out of the arguments, so a client that repeats
 * a call — the retry of a dropped answer — writes once. EnsureIdempotentWrite
 * replays the first answer for the second call.
 */
it('writes once when the same call arrives twice', function () {
    User::factory()->create();
    mcpBearer(Capability::ManageLeads);

    CrmServer::tool(mcpTool('capture_lead'), captureArguments())->assertOk();
    CrmServer::tool(mcpTool('capture_lead'), captureArguments())->assertOk();

    expect(Lead::count())->toBe(1);
});

it('keeps the studio quiet for a silent write', function () {
    User::factory()->create();
    Notification::fake();
    mcpBearer(Capability::ManageLeads);

    CrmServer::tool(mcpTool('capture_lead'), [...captureArguments(), 'silent' => true])->assertOk();

    expect(Lead::count())->toBe(1);
    Notification::assertNothingSent();
});

it('does not leak silent write state into a subsequent loud tool call', function () {
    User::factory()->create();
    Notification::fake();
    mcpBearer(Capability::ManageLeads);

    CrmServer::tool(mcpTool('capture_lead'), [...captureArguments(), 'silent' => true])->assertOk();
    Notification::assertNothingSent();

    CrmServer::tool(mcpTool('capture_lead'), [
        ...captureArguments(),
        'contact_name' => 'Tom Berg',
        'contact_email' => 'tom@example.test',
        'project_name' => 'Berg — Portrait',
        'silent' => false,
    ])->assertOk();

    expect(Lead::count())->toBe(2);
    Notification::assertSentTimes(InquiryReceived::class, 1);
});

it('charges rate limits and audits once per HTTP MCP tool call with the outer client IP and user agent', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageLeads)->create(['rate_limit_per_minute' => 1]);
    $bearer = bearerToken($token);
    Lead::factory()->for(ClientCase::factory(), 'case')->create(['stage' => LeadStage::New]);

    $payload = [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => [
            'name' => 'pipeline_snapshot',
            'arguments' => (object) [],
        ],
    ];

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
        ->withHeaders([
            'Authorization' => "Bearer {$bearer}",
            'X-Forwarded-For' => '203.0.113.77',
            'User-Agent' => 'Claude-MCP/1.2',
            'X-Request-Id' => 'req-mcp-outer-1',
        ])
        ->postJson('/mcp', $payload)
        ->assertOk()
        ->assertHeader('X-Request-Id', 'req-mcp-outer-1');

    $calls = AuditLog::query()->where('event', 'api_token.call')->where('subject', $token->public_id)->get();
    expect($calls)->toHaveCount(1)
        ->and($calls[0]->ip_address)->toBe('203.0.113.77')
        ->and($calls[0]->user_agent)->toBe('Claude-MCP/1.2')
        ->and($calls[0]->context['route'])->toBe('api.pipeline-snapshot');

    $this->withHeaders(['Authorization' => "Bearer {$bearer}"])
        ->postJson('/mcp', $payload)
        ->assertStatus(429);
});

/**
 * The same invariant NoInternalIdsTest holds for an Inertia prop and a JSON
 * body, on the one shape neither reaches: what a tool hands back.
 */
it('never puts an integer identifier into a tool result', function () {
    User::factory()->create();
    mcpBearer(Capability::ManageLeads);

    $result = app()->call([mcpTool('capture_lead'), 'handle'], ['request' => new McpRequest(captureArguments())]);

    expect(integerIdPaths(json_decode((string) $result->content(), true)))->toBe([]);
});

/** Over stdio there is no request to take a bearer from — see ApiCall. */
it('falls back to the token the process was started with', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageLeads)->create();
    config(['services.mcp.token' => bearerToken($token)]);

    Lead::factory()->for(ClientCase::factory(), 'case')->create(['stage' => LeadStage::New]);

    CrmServer::tool(mcpTool('pipeline_snapshot'))
        ->assertOk()
        ->assertSee('"stage":"new"');
});

it('turns a client away without a bearer the api surface accepts', function () {
    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate');
});

it('says where tokens for this resource come from', function () {
    config(['services.mcp.url' => 'https://api.studio.test/mcp', 'services.admin.url' => 'https://admin.studio.test']);

    $this->getJson('/.well-known/oauth-protected-resource/mcp')
        ->assertOk()
        ->assertExactJson([
            'resource' => 'https://api.studio.test/mcp',
            'authorization_servers' => ['https://admin.studio.test'],
            'bearer_methods_supported' => ['header'],
        ]);
});

function captureArguments(): array
{
    return [
        'contact_name' => 'Nina Voss',
        'contact_email' => 'nina@example.test',
        'project_name' => 'Voss — Portrait',
        'type' => 'portrait',
        'source' => 'website',
        'captured_via' => 'other',
    ];
}

it('returns an empty field map as an object', function () {
    mcpBearer(Capability::ViewAllCases);
    $case = ClientCase::factory()->booked()->create(['field_values' => []]);

    $detail = app()->call([mcpTool('get_case'), 'handle'], ['request' => new McpRequest(['case' => $case->public_id])]);
    $projects = app()->call([mcpTool('list_projects'), 'handle'], ['request' => new McpRequest([])]);

    expect(mcpTool('get_case')->toArray()['outputSchema']['properties']['case']['properties']['fields']['type'])->toBe('object')
        ->and(json_decode(json_encode($detail->getStructuredContent()))->case->fields)->toBeInstanceOf(stdClass::class)
        ->and(json_decode(json_encode($projects->getStructuredContent()))->projects[0]->fields)->toBeInstanceOf(stdClass::class);
});

/** What the client sees: the structured content after the wire, against the schema the tool declared. */
function validateAgainstOutputSchema(string $tool, array $arguments = []): void
{
    $response = app()->call([mcpTool($tool), 'handle'], ['request' => new McpRequest($arguments)]);

    $schema = json_decode(json_encode(mcpTool($tool)->toArray()['outputSchema']));
    $result = (new Validator)->validate(json_decode(json_encode($response->getStructuredContent())), $schema);

    expect($result->isValid())->toBeTrue(json_encode($result->error()?->message()));
}

function seedFullCase(): ClientCase
{
    Storage::fake('documents');
    $case = ClientCase::factory()->booked()->create(['field_values' => ['gaeste' => 80]]);
    ProjectField::factory()->create();
    $case->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    Lead::factory()->for($case, 'case')->create();
    Shoot::factory()->for($case, 'case')->create();
    QuoteItem::factory()->for(Quote::factory()->for($case, 'case')->create(), 'quote')->create();
    InternalNote::factory()->for($case, 'case')->create();
    PaymentInstallment::factory()->for(PaymentPlan::factory()->for($case, 'case')->create(['total' => 100000]), 'plan')->create();
    PackageItem::factory()->for(Package::factory()->create(), 'package')->create();

    $form = FormInstance::factory()->for($case, 'case')->create();
    FormInstanceField::factory()->for($form, 'formInstance')->create(['label' => 'Wer kommt?', 'help' => 'Auch Kinder.', 'sort_order' => 0])->answer('Oma');
    FormInstanceField::factory()->for($form, 'formInstance')->select(['Ja', 'Nein'])->create(['label' => 'Fotos?', 'sort_order' => 1]);
    FormInstanceField::factory()->for($form, 'formInstance')->create([
        'label' => 'Gruppen', 'type' => 'group_photos', 'help' => 'Wählt die Gruppen.', 'options' => ['suggestions' => ['Eltern'], 'minutesPerGroup' => 2], 'sort_order' => 2,
    ]);
    FormInstanceField::factory()->for($form, 'formInstance')->create([
        'label' => 'Plan', 'type' => 'file', 'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false], 'sort_order' => 3,
    ])->attachFile(UploadedFile::fake()->create('ablauf.pdf', 10, 'application/pdf'));

    $gallery = Gallery::factory()->create();
    $gallery->sets()->first()->assets()->create(['gallery_id' => $gallery->id, 'key' => 'originals/a/one.jpg', 'filename' => 'one.jpg', 'status' => 'ready']);
    AssetFavorite::query()->create(['gallery_version_id' => $gallery->publish()->id, 'asset_key' => 'originals/a/one.jpg', 'guest_identifier' => 'guest-1']);

    return $case;
}

it('validates get_case against its output schema with and without field values', function () {
    mcpBearer(Capability::ViewAllCases);

    validateAgainstOutputSchema('get_case', ['case' => ClientCase::factory()->booked()->create(['field_values' => []])->public_id]);
    validateAgainstOutputSchema('get_case', ['case' => seedFullCase()->public_id]);
});

/** @return array<string, mixed> */
function formArguments(string $tool): array
{
    $form = FormInstance::query()->with('fields')->first();
    $fields = $form->fields->map(fn (FormInstanceField $field) => [
        'id' => $field->public_id, 'label' => $field->label, 'type' => $field->type->value, 'required' => false, 'help' => $field->help,
        'options' => $field->type->value === 'select' ? $field->options : null,
    ])->all();

    return match ($tool) {
        'update_form' => ['form' => $form->public_id, 'name' => $form->name, 'fields' => $fields],
        'create_form_template' => ['name' => 'Ablauf', 'fields' => [['label' => 'Wer kommt?', 'type' => 'text', 'required' => false]]],
        'update_form_template' => ['template' => FormTemplate::factory()->create()->public_id, 'fields' => []],
        'propose_packages_from_website' => ['url' => 'http://93.184.215.14/preise'],
        'share_form' => ['form' => $form->public_id, 'shared' => true],
        'close_form' => ['form' => $form->public_id, 'closed' => true],
        'answer_form_field' => ['field' => $form->fields->first()->public_id, 'value' => 'Oma und Opa'],
        default => [],
    };
}

it('validates every tool with an output schema against it', function (string $tool) {
    mcpBearer(
        Capability::ViewAllCases, Capability::ManageLeads, Capability::ManageContacts, Capability::ManageNotes,
        Capability::ManageContracts, Capability::ManagePackages, Capability::ManageQuotes, Capability::ManageShoots,
        Capability::ManagePortalAccess, Capability::ManageFormTemplates,
    );
    $case = seedFullCase();
    Http::fake(['*' => Http::response(file_get_contents(__DIR__.'/../Catalog/fixtures/studio-prices.html'))]);

    validateAgainstOutputSchema($tool, ['case' => $case->public_id, 'gallery' => Gallery::query()->value('public_id'), ...formArguments($tool)]);
})->with(fn () => collect(CrmServer::definitions())->filter(fn ($definition) => $definition->outputSchema !== null)->pluck('name')->all());

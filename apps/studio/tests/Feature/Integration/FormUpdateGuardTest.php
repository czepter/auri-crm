<?php

use App\Crm\Actions\SyncFormInstanceFields;
use App\Crm\Enums\FormFieldType;
use App\Crm\Models\ClientCase;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Enums\Capability;
use App\Integration\Http\Controllers\FormInstanceController;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Support\Surface;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::API);
});

function formGuardMcpTool(string $name): ApiTool
{
    return new ApiTool(collect(CrmServer::definitions())->firstWhere('name', $name));
}

function formGuardMcpBearer(Capability ...$scopes): ApiToken
{
    $token = ApiToken::factory()->withScopes(...$scopes)->create();
    request()->headers->set('Authorization', 'Bearer '.bearerToken($token));

    return $token;
}

function formGuardRow(FormInstanceField $field, bool $includeId = true): array
{
    return [
        ...($includeId ? ['id' => $field->public_id] : []),
        'label' => $field->label,
        'type' => $field->type->value,
        'required' => $field->required,
        'help' => $field->help,
        'options' => $field->type === FormFieldType::Select ? $field->options : null,
    ];
}

// --- API path ---

it('rejects API update_form removing a field with a text or file answer and changes nothing', function (string $kind) {
    Storage::fake('documents');
    $token = ApiToken::factory()->withScopes(Capability::ManageFormTemplates)->create();
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);

    if ($kind === 'file') {
        $answered = FormInstanceField::factory()->for($instance, 'formInstance')->create([
            'label' => 'Ablaufplan',
            'type' => FormFieldType::File,
            'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false],
            'sort_order' => 0,
        ]);
        $file = $answered->attachFile(UploadedFile::fake()->create('plan.pdf', 10, 'application/pdf'));
    } else {
        $answered = FormInstanceField::factory()->for($instance, 'formInstance')->create([
            'label' => 'Wünsche',
            'type' => FormFieldType::ShortText,
            'sort_order' => 0,
        ]);
        $answered->answer('Familienfoto zuerst');
    }

    $kept = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Notiz',
        'type' => FormFieldType::ShortText,
        'sort_order' => 1,
    ]);

    $this->withToken(bearerToken($token))
        ->withHeader('Idempotency-Key', "api-guard-{$kind}")
        ->patchJson("/api/forms/{$instance->public_id}", [
            'name' => 'Geändert',
            'fields' => [formGuardRow($kept)],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['fields']);

    expect($instance->fresh()->name)->toBe('Ablauf')
        ->and($instance->fields()->pluck('id')->all())->toBe([$answered->id, $kept->id]);

    if ($kind === 'file') {
        expect($answered->files()->count())->toBe(1)
            ->and(Storage::disk('documents')->exists($file->path))->toBeTrue();
    } else {
        expect($answered->fresh()->currentAnswer()->first()?->value)->toBe('Familienfoto zuerst');
    }
})->with(['text', 'file']);

it('rejects API update_form sending fields without ids when an answered field exists', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageFormTemplates)->create();
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $answered = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Wünsche',
        'type' => FormFieldType::ShortText,
        'sort_order' => 0,
    ]);
    $answered->answer('Sonnenuntergang');

    $this->withToken(bearerToken($token))
        ->withHeader('Idempotency-Key', 'api-guard-no-ids')
        ->patchJson("/api/forms/{$instance->public_id}", [
            'name' => 'Umbenannt',
            'fields' => [formGuardRow($answered, includeId: false)],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['fields']);

    expect($instance->fresh()->name)->toBe('Ablauf')
        ->and($instance->fields()->count())->toBe(1)
        ->and($answered->fresh()->currentAnswer()->first()?->value)->toBe('Sonnenuntergang');
});

it('allows API update_form to remove unanswered fields while keeping answered fields', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageFormTemplates)->create();
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Alt']);
    $answered = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Wünsche',
        'type' => FormFieldType::ShortText,
        'sort_order' => 0,
    ]);
    $answered->answer('Bleibt');
    $unanswered = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Leer',
        'type' => FormFieldType::ShortText,
        'sort_order' => 1,
    ]);

    $this->withToken(bearerToken($token))
        ->withHeader('Idempotency-Key', 'api-guard-unanswered')
        ->patchJson("/api/forms/{$instance->public_id}", [
            'name' => 'Neu',
            'fields' => [
                formGuardRow($answered),
                ['label' => 'Zusatzfrage', 'type' => FormFieldType::ShortText->value, 'required' => false],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Neu');

    expect($instance->fresh()->name)->toBe('Neu')
        ->and(FormInstanceField::find($unanswered->id))->toBeNull()
        ->and($answered->fresh()->currentAnswer()->first()?->value)->toBe('Bleibt')
        ->and($instance->fields()->count())->toBe(2);
});

it('rejects concurrent API removal once an answer transaction commits first', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageFormTemplates)->create();
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $removed = FormInstanceField::factory()->for($instance, 'formInstance')->create(['type' => FormFieldType::ShortText, 'sort_order' => 0]);
    $kept = FormInstanceField::factory()->for($instance, 'formInstance')->create(['type' => FormFieldType::ShortText, 'sort_order' => 1]);
    $outcome = null;

    Event::listen(TransactionCommitted::class, function () use ($instance, $kept, &$outcome) {
        if ($outcome !== null) {
            return;
        }

        $outcome = 'running';

        try {
            app(SyncFormInstanceFields::class)($instance->fresh(), [formGuardRow($kept)], null, 'Umbenannt');
            $outcome = 'accepted';
        } catch (ValidationException) {
            $outcome = 'refused';
        }
    });

    $this->withToken(bearerToken($token))
        ->withHeader('Idempotency-Key', 'api-guard-concurrent-answer')
        ->postJson("/api/form-fields/{$removed->public_id}/answer", ['value' => 'Oma'])
        ->assertOk();

    expect($outcome)->toBe('refused')
        ->and($instance->fresh()->name)->toBe('Ablauf')
        ->and($removed->fresh()->currentAnswer()->first()?->value)->toBe('Oma');
});

// --- MCP path ---

it('rejects MCP update_form removing a field with a text or file answer and changes nothing', function (string $kind) {
    Storage::fake('documents');
    formGuardMcpBearer(Capability::ManageFormTemplates);
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);

    if ($kind === 'file') {
        $answered = FormInstanceField::factory()->for($instance, 'formInstance')->create([
            'label' => 'Ablaufplan',
            'type' => FormFieldType::File,
            'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false],
            'sort_order' => 0,
        ]);
        $file = $answered->attachFile(UploadedFile::fake()->create('plan.pdf', 10, 'application/pdf'));
    } else {
        $answered = FormInstanceField::factory()->for($instance, 'formInstance')->create([
            'label' => 'Wünsche',
            'type' => FormFieldType::ShortText,
            'sort_order' => 0,
        ]);
        $answered->answer('Familienfoto zuerst');
    }

    $kept = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Notiz',
        'type' => FormFieldType::ShortText,
        'sort_order' => 1,
    ]);

    CrmServer::tool(formGuardMcpTool('update_form'), [
        'form' => $instance->public_id,
        'name' => 'Geändert',
        'fields' => [formGuardRow($kept)],
    ])
        ->assertHasErrors()
        ->assertSee('422');

    expect($instance->fresh()->name)->toBe('Ablauf')
        ->and($instance->fields()->pluck('id')->all())->toBe([$answered->id, $kept->id]);

    if ($kind === 'file') {
        expect($answered->files()->count())->toBe(1)
            ->and(Storage::disk('documents')->exists($file->path))->toBeTrue();
    } else {
        expect($answered->fresh()->currentAnswer()->first()?->value)->toBe('Familienfoto zuerst');
    }
})->with(['text', 'file']);

it('rejects MCP update_form sending fields without ids when an answered field exists', function () {
    formGuardMcpBearer(Capability::ManageFormTemplates);
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $answered = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Wünsche',
        'type' => FormFieldType::ShortText,
        'sort_order' => 0,
    ]);
    $answered->answer('Sonnenuntergang');

    CrmServer::tool(formGuardMcpTool('update_form'), [
        'form' => $instance->public_id,
        'name' => 'Umbenannt',
        'fields' => [formGuardRow($answered, includeId: false)],
    ])
        ->assertHasErrors()
        ->assertSee('422');

    expect($instance->fresh()->name)->toBe('Ablauf')
        ->and($instance->fields()->count())->toBe(1)
        ->and($answered->fresh()->currentAnswer()->first()?->value)->toBe('Sonnenuntergang');
});

it('allows MCP update_form to remove unanswered fields while keeping answered fields', function () {
    formGuardMcpBearer(Capability::ManageFormTemplates);
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Alt']);
    $answered = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Wünsche',
        'type' => FormFieldType::ShortText,
        'sort_order' => 0,
    ]);
    $answered->answer('Bleibt');
    $unanswered = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Leer',
        'type' => FormFieldType::ShortText,
        'sort_order' => 1,
    ]);

    CrmServer::tool(formGuardMcpTool('update_form'), [
        'form' => $instance->public_id,
        'name' => 'Neu',
        'fields' => [
            formGuardRow($answered),
            ['label' => 'Zusatzfrage', 'type' => FormFieldType::ShortText->value, 'required' => false],
        ],
    ])
        ->assertOk()
        ->assertSee('"name":"Neu"');

    expect($instance->fresh()->name)->toBe('Neu')
        ->and(FormInstanceField::find($unanswered->id))->toBeNull()
        ->and($answered->fresh()->currentAnswer()->first()?->value)->toBe('Bleibt')
        ->and($instance->fields()->count())->toBe(2);
});

it('rejects concurrent MCP removal once an answer transaction commits first', function () {
    formGuardMcpBearer(Capability::ManageFormTemplates);
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $removed = FormInstanceField::factory()->for($instance, 'formInstance')->create(['type' => FormFieldType::ShortText, 'sort_order' => 0]);
    $kept = FormInstanceField::factory()->for($instance, 'formInstance')->create(['type' => FormFieldType::ShortText, 'sort_order' => 1]);
    $outcome = null;

    Event::listen(TransactionCommitted::class, function () use ($instance, $kept, &$outcome) {
        if ($outcome !== null) {
            return;
        }

        $outcome = 'running';
        CrmServer::tool(formGuardMcpTool('update_form'), [
            'form' => $instance->public_id,
            'name' => 'Umbenannt',
            'fields' => [formGuardRow($kept)],
        ])->assertHasErrors()->assertSee('422');
        $outcome = 'refused';
    });

    CrmServer::tool(formGuardMcpTool('answer_form_field'), [
        'field' => $removed->public_id,
        'value' => 'Oma',
    ])->assertOk();

    expect($outcome)->toBe('refused')
        ->and($instance->fresh()->name)->toBe('Ablauf')
        ->and($removed->fresh()->currentAnswer()->first()?->value)->toBe('Oma');
});

it('rejects API update_form without a fields key so unanswered fields are never silently deleted', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageFormTemplates)->create();
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Alt']);
    $unanswered = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Frage',
        'type' => FormFieldType::ShortText,
        'sort_order' => 0,
    ]);

    $this->withToken(bearerToken($token))
        ->withHeader('Idempotency-Key', 'api-guard-missing-fields')
        ->patchJson("/api/forms/{$instance->public_id}", ['name' => 'Neu'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['fields']);

    expect($instance->fresh()->name)->toBe('Alt')
        ->and($instance->fields()->pluck('id')->all())->toBe([$unanswered->id]);
});

it('rejects duplicate field ids on API, MCP, and SyncFormInstanceFields directly', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageFormTemplates)->create();
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $answered = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Wünsche',
        'type' => FormFieldType::ShortText,
        'sort_order' => 0,
    ]);
    $answered->answer('Original');

    $duplicateRows = [
        [...formGuardRow($answered), 'label' => 'Erste'],
        [...formGuardRow($answered), 'label' => 'Zweite'],
    ];

    $this->withToken(bearerToken($token))
        ->withHeader('Idempotency-Key', 'api-guard-dup-ids')
        ->patchJson("/api/forms/{$instance->public_id}", [
            'name' => 'Geändert',
            'fields' => $duplicateRows,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['fields.0.id', 'fields.1.id']);

    expect($instance->fresh()->name)->toBe('Ablauf')
        ->and($answered->fresh()->label)->toBe('Wünsche')
        ->and($answered->fresh()->currentAnswer()->first()?->value)->toBe('Original');

    formGuardMcpBearer(Capability::ManageFormTemplates);
    CrmServer::tool(formGuardMcpTool('update_form'), [
        'form' => $instance->public_id,
        'name' => 'Geändert',
        'fields' => $duplicateRows,
    ])->assertHasErrors()->assertSee('422');

    expect($answered->fresh()->label)->toBe('Wünsche');

    expect(fn () => app(SyncFormInstanceFields::class)($instance->fresh(), $duplicateRows, null, 'Geändert'))
        ->toThrow(ValidationException::class);

    expect($instance->fresh()->name)->toBe('Ablauf')
        ->and($answered->fresh()->label)->toBe('Wünsche')
        ->and($answered->fresh()->currentAnswer()->first()?->value)->toBe('Original');
});

it('allows multiple new fields with null id alongside an answered field and preserves file/group_photos options on MCP update_form', function () {
    formGuardMcpBearer(Capability::ManageFormTemplates);
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $answered = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Wünsche',
        'type' => FormFieldType::ShortText,
        'sort_order' => 0,
    ]);
    $answered->answer('Bleibt');
    $fileField = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Plan',
        'type' => FormFieldType::File,
        'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false],
        'sort_order' => 1,
    ]);
    $groupField = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Gruppen',
        'type' => FormFieldType::GroupPhotos,
        'options' => ['suggestions' => ['Eltern'], 'minutesPerGroup' => 3],
        'sort_order' => 2,
    ]);

    CrmServer::tool(formGuardMcpTool('update_form'), [
        'form' => $instance->public_id,
        'name' => 'Erweitert',
        'fields' => [
            formGuardRow($answered),
            formGuardRow($fileField),
            formGuardRow($groupField),
            ['id' => null, 'label' => 'Neu 1', 'type' => FormFieldType::ShortText->value, 'required' => false],
            ['id' => null, 'label' => 'Neu 2', 'type' => FormFieldType::ShortText->value, 'required' => false],
        ],
    ])->assertOk();

    expect($instance->fresh()->name)->toBe('Erweitert')
        ->and($instance->fields()->count())->toBe(5)
        ->and($answered->fresh()->currentAnswer()->first()?->value)->toBe('Bleibt')
        ->and($fileField->fresh()->options)->toBe(['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false])
        ->and($groupField->fresh()->options)->toBe(['suggestions' => ['Eltern'], 'minutesPerGroup' => 3]);
});

it('rejects API and MCP answer_form_field when questions changed since revision was read', function () {
    $token = formGuardMcpBearer(Capability::ManageFormTemplates);
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $field = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Musik', 'type' => FormFieldType::ShortText, 'sort_order' => 0,
    ]);
    $staleRevision = $instance->fresh()->revision();

    app(SyncFormInstanceFields::class)($instance->fresh(), [
        ['id' => $field->public_id, 'label' => 'Musikwünsche', 'type' => FormFieldType::ShortText->value, 'required' => false, 'options' => null],
    ], $staleRevision, $instance->name);

    $this->withToken(bearerToken($token))
        ->withHeader('Idempotency-Key', 'api-answer-stale-questions')
        ->postJson("/api/form-fields/{$field->public_id}/answer", [
            'value' => 'Jazz',
            'revision' => $staleRevision,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['revision']);

    CrmServer::tool(formGuardMcpTool('answer_form_field'), [
        'field' => $field->public_id,
        'value' => 'Jazz',
        'revision' => $staleRevision,
    ])
        ->assertHasErrors()
        ->assertSee('422');

    expect($field->fresh()->currentAnswer)->toBeNull();
});

it('rejects API answer cleanly if field was removed or retyped to file before lock', function (string $mutation) {
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $field = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Musik', 'type' => FormFieldType::ShortText, 'sort_order' => 0,
    ]);
    $staleField = FormInstanceField::findOrFail($field->id);

    $rows = $mutation === 'removed'
        ? []
        : [['id' => $field->public_id, 'label' => 'Plan', 'type' => FormFieldType::File->value, 'required' => false, 'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false]]];

    app(SyncFormInstanceFields::class)($instance->fresh(), $rows, $instance->fresh()->revision(), $instance->name);

    $controller = app(FormInstanceController::class);
    $request = Request::create("/api/form-fields/{$staleField->public_id}/answer", 'POST', ['value' => 'Jazz']);

    expect(fn () => $controller->answer($request, $staleField))
        ->toThrow(ValidationException::class);

    expect($field->answers()->count())->toBe(0);
})->with(['removed', 'retyped']);

it('rejects API and MCP answer_form_field when the same field was answered since revision was read', function () {
    $token = formGuardMcpBearer(Capability::ManageFormTemplates);
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $first = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Musik', 'type' => FormFieldType::ShortText, 'sort_order' => 0,
    ]);
    $second = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Ort', 'type' => FormFieldType::ShortText, 'sort_order' => 1,
    ]);
    $initialRevision = $instance->fresh()->revision();

    // First writer answers $first.
    $first->answer('Erste Antwort');

    $this->withToken(bearerToken($token))
        ->withHeader('Idempotency-Key', 'api-answer-same-field-conflict')
        ->postJson("/api/form-fields/{$first->public_id}/answer", [
            'value' => 'Zweite Antwort',
            'revision' => $initialRevision,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['revision']);

    CrmServer::tool(formGuardMcpTool('answer_form_field'), [
        'field' => $first->public_id,
        'value' => 'Dritte Antwort',
        'revision' => $initialRevision,
    ])
        ->assertHasErrors()
        ->assertSee('422');

    expect($first->fresh()->currentAnswer?->value)->toBe('Erste Antwort')
        ->and($first->answers()->count())->toBe(1);

    // Answering a DIFFERENT field with initialRevision succeeds.
    $this->withToken(bearerToken($token))
        ->withHeader('Idempotency-Key', 'api-answer-other-field-ok')
        ->postJson("/api/form-fields/{$second->public_id}/answer", [
            'value' => 'Schloss',
            'revision' => $initialRevision,
        ])
        ->assertOk();

    expect($second->fresh()->currentAnswer?->value)->toBe('Schloss');
});

it('allows API and MCP to clear a group_photos field with empty JSON and rejects invalid JSON with a format message', function () {
    $token = formGuardMcpBearer(Capability::ManageFormTemplates);
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $groupField = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Gruppenfotos',
        'type' => FormFieldType::GroupPhotos,
        'options' => ['suggestions' => ['Familie'], 'minutesPerGroup' => 2],
        'sort_order' => 0,
    ]);
    $groupField->answer(json_encode(['people' => [], 'groups' => [['name' => 'Familie', 'members' => []]]]));

    $this->withToken(bearerToken($token))
        ->withHeader('Idempotency-Key', 'api-clear-group-photos')
        ->postJson("/api/form-fields/{$groupField->public_id}/answer", [
            'value' => '{"people":[],"groups":[]}',
            'revision' => $instance->fresh()->revision(),
        ])
        ->assertOk();

    expect($groupField->fresh()->currentAnswer?->value)->toBeNull();

    $groupField->answer(json_encode(['people' => ['Oma'], 'groups' => []]));

    CrmServer::tool(formGuardMcpTool('answer_form_field'), [
        'field' => $groupField->public_id,
        'value' => '{"people":[],"groups":[]}',
        'revision' => $instance->fresh()->revision(),
    ])->assertOk();

    expect($groupField->fresh()->currentAnswer?->value)->toBeNull();

    // Malformed non-JSON on an unchanged group_photos field returns a format error, not form_questions_changed.
    $response = $this->withToken(bearerToken($token))
        ->withHeader('Idempotency-Key', 'api-invalid-group-photos')
        ->postJson("/api/form-fields/{$groupField->public_id}/answer", [
            'value' => 'kein-json',
            'revision' => $instance->fresh()->revision(),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['value']);

    expect($response->json('errors.value.0'))->not->toBe(__('validation.form_questions_changed'));
});

it('declares revision in MCP form output schemas and update_form input schema', function () {
    $formTools = ['list_forms', 'create_form', 'update_form', 'share_form', 'close_form', 'answer_form_field'];

    foreach ($formTools as $name) {
        $tool = formGuardMcpTool($name);
        $array = $tool->toArray();
        $output = $array['outputSchema'] ?? [];
        $formProps = $name === 'list_forms'
            ? ($output['properties']['forms']['items']['properties'] ?? [])
            : ($output['properties']['form']['properties'] ?? []);

        expect($formProps)->toHaveKey('revision')
            ->and($formProps['revision']['type'] ?? null)->toBe('string');
    }

    $updateInput = formGuardMcpTool('update_form')->toArray()['inputSchema']['properties'] ?? [];
    expect($updateInput)->toHaveKey('revision');
});

it('rejects stale revision on API and MCP update_form while still protecting already-answered fields', function () {
    $token = formGuardMcpBearer(Capability::ManageFormTemplates);
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $answered = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Musik', 'type' => FormFieldType::ShortText, 'sort_order' => 0,
    ]);
    $answered->answer('Jazz');
    $unanswered = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Notiz', 'type' => FormFieldType::ShortText, 'sort_order' => 1,
    ]);

    $staleRevision = $instance->fresh()->revision();

    // Studio renames the form and adds an unanswered question.
    app(SyncFormInstanceFields::class)($instance->fresh(), [
        formGuardRow($answered),
        formGuardRow($unanswered),
        ['id' => null, 'label' => 'Studio-Frage', 'type' => FormFieldType::ShortText->value, 'required' => false, 'options' => null],
    ], $staleRevision, 'Studio-Titel');

    // API update_form with stale revision must be rejected (422) and keep Studio's edits.
    $this->withToken(bearerToken($token))
        ->withHeader('Idempotency-Key', 'api-update-stale-revision')
        ->patchJson("/api/forms/{$instance->public_id}", [
            'name' => 'API-Titel',
            'revision' => $staleRevision,
            'fields' => [formGuardRow($answered), formGuardRow($unanswered)],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['revision']);

    // MCP update_form with stale revision must also be rejected.
    CrmServer::tool(formGuardMcpTool('update_form'), [
        'form' => $instance->public_id,
        'name' => 'MCP-Titel',
        'revision' => $staleRevision,
        'fields' => [formGuardRow($answered), formGuardRow($unanswered)],
    ])
        ->assertHasErrors()
        ->assertSee('422');

    expect($instance->fresh()->name)->toBe('Studio-Titel')
        ->and($instance->fields()->count())->toBe(3);

    // Even with a FRESH revision, API/MCP update_form must STILL refuse removing an already-answered field.
    $freshRevision = $instance->fresh()->revision();

    $this->withToken(bearerToken($token))
        ->withHeader('Idempotency-Key', 'api-update-fresh-remove-answered')
        ->patchJson("/api/forms/{$instance->public_id}", [
            'name' => 'Versuch',
            'revision' => $freshRevision,
            'fields' => [formGuardRow($unanswered)],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['fields']);

    // With a fresh revision and keeping answered fields, update succeeds.
    CrmServer::tool(formGuardMcpTool('update_form'), [
        'form' => $instance->public_id,
        'name' => 'MCP-Neu',
        'revision' => $freshRevision,
        'fields' => [formGuardRow($answered), formGuardRow($unanswered)],
    ])->assertOk();

    expect($instance->fresh()->name)->toBe('MCP-Neu')
        ->and($instance->fields()->count())->toBe(2);
});

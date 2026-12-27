<?php

use App\Crm\Actions\SyncFormInstanceFields;
use App\Crm\Enums\FormFieldType;
use App\Crm\Models\ClientCase;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Enums\Capability;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Support\Surface;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

<?php

use App\Crm\Enums\FormFieldType;
use App\Crm\Models\ClientCase;
use App\Crm\Models\FormAnswer;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Crm\Models\FormInstanceFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/*
 * Deliberately does NOT use RefreshDatabase so real OS child processes on
 * independent Postgres connections can race on committed rows. Cleans up
 * every created row and file in afterEach.
 */

$createdCaseIds = [];
$uploadedPaths = [];

afterEach(function () use (&$createdCaseIds, &$uploadedPaths) {
    if ($uploadedPaths !== []) {
        Storage::disk('documents')->delete($uploadedPaths);
        $uploadedPaths = [];
    }

    if ($createdCaseIds !== []) {
        $instanceIds = FormInstance::query()->whereIn('case_id', $createdCaseIds)->pluck('id');
        $fieldIds = FormInstanceField::query()->whereIn('form_instance_id', $instanceIds)->pluck('id');
        $paths = FormInstanceFile::query()->whereIn('form_instance_field_id', $fieldIds)->pluck('path')->all();
        if ($paths !== []) {
            Storage::disk('documents')->delete($paths);
        }
        FormInstanceFile::query()->whereIn('form_instance_field_id', $fieldIds)->delete();
        FormAnswer::query()->whereIn('form_instance_field_id', $fieldIds)->delete();
        FormInstanceField::query()->whereIn('form_instance_id', $instanceIds)->delete();
        FormInstance::query()->whereIn('id', $instanceIds)->delete();
        ClientCase::query()->whereIn('id', $createdCaseIds)->delete();
        $createdCaseIds = [];
    }
});

it('never silently drops a file or crashes when question removal races a real concurrent upload', function () use (&$createdCaseIds, &$uploadedPaths) {
    $case = ClientCase::factory()->create();
    $createdCaseIds[] = $case->id;

    $instance = FormInstance::factory()->for($case, 'case')->create(['name' => 'Ablauf']);
    $kept = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Notiz', 'type' => FormFieldType::ShortText, 'sort_order' => 0,
    ]);
    $fileField = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Ablaufplan',
        'type' => FormFieldType::File,
        'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false],
        'sort_order' => 1,
    ]);

    $revision = $instance->fresh()->revision();
    $database = config('database.connections.pgsql.database');

    $syncPayload = json_encode([
        'instance_id' => $instance->id,
        'name' => 'Ablauf',
        'revision' => $revision,
        'fields' => [[
            'id' => $kept->public_id,
            'label' => $kept->label,
            'type' => $kept->type->value,
            'required' => false,
            'options' => null,
        ]],
    ], JSON_THROW_ON_ERROR);

    $uploadPayload = json_encode([
        'field_id' => $fileField->id,
        'filename' => 'plan.pdf',
        'revision' => $revision,
    ], JSON_THROW_ON_ERROR);

    $pool = Process::pool(function ($pool) use ($database, $syncPayload, $uploadPayload) {
        $pool->as('sync')->path(base_path())->timeout(30)->command([
            'php', 'tests/Support/form_concurrency_cli.php', 'sync', $database, $syncPayload,
        ]);
        $pool->as('upload')->path(base_path())->timeout(30)->command([
            'php', 'tests/Support/form_concurrency_cli.php', 'upload', $database, $uploadPayload,
        ]);
    })->start();

    $results = $pool->wait();
    $syncRes = $results['sync'];
    $uploadRes = $results['upload'];

    expect($syncRes->successful())->toBeTrue($syncRes->errorOutput())
        ->and($uploadRes->successful())->toBeTrue($uploadRes->errorOutput());

    $syncOut = json_decode($syncRes->output(), true, 512, JSON_THROW_ON_ERROR);
    $uploadOut = json_decode($uploadRes->output(), true, 512, JSON_THROW_ON_ERROR);

    if (isset($uploadOut['path'])) {
        $uploadedPaths[] = $uploadOut['path'];
    }

    // Exactly one wins, the other gets a clean validation conflict — never both ok, never a crash.
    expect([$syncOut['status'], $uploadOut['status']])->toContain('ok')
        ->and([$syncOut['status'], $uploadOut['status']])->toContain('conflict');

    if ($uploadOut['status'] === 'ok') {
        expect(FormInstanceField::find($fileField->id))->not->toBeNull()
            ->and(FormInstanceFile::where('form_instance_field_id', $fileField->id)->count())->toBe(1);
    } else {
        expect(FormInstanceField::find($fileField->id))->toBeNull()
            ->and(FormInstanceFile::where('form_instance_field_id', $fileField->id)->count())->toBe(0);
    }
});

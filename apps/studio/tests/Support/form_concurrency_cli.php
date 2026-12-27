<?php

use App\Crm\Actions\SyncFormInstanceFields;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Integration\Http\Controllers\FormInstanceController;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Test-only harness for FormInstanceConcurrencyTest's real multi-process races.
 * Never registered as an artisan command; invoked only via Process::pool().
 */
require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$mode = $argv[1];
$database = $argv[2];
$payload = json_decode($argv[3], true, 512, JSON_THROW_ON_ERROR);

config(['database.connections.pgsql.database' => $database]);

try {
    if ($mode === 'sync') {
        $instance = FormInstance::findOrFail($payload['instance_id']);
        app(SyncFormInstanceFields::class)($instance, $payload['fields'], $payload['revision'], $payload['name']);
        fwrite(STDOUT, json_encode(['status' => 'ok']));
        exit(0);
    }

    if ($mode === 'upload') {
        $instance = FormInstance::with('fields')->findOrFail($payload['instance_id']);
        if (isset($payload['revision'])) {
            $instance->assertQuestionsRevision($payload['revision']);
        }
        $field = $instance->fields->firstWhere('id', $payload['field_id']);
        if (! $field instanceof FormInstanceField) {
            throw ValidationException::withMessages(['file' => __('validation.form_questions_changed')]);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'auri-pdf-');
        file_put_contents($tmp, "%PDF-1.4\n%test\n");
        $uploaded = new UploadedFile($tmp, $payload['filename'], 'application/pdf', null, true);
        try {
            $file = $field->attachFile($uploaded, null, $payload['revision'] ?? null);
            fwrite(STDOUT, json_encode(['status' => 'ok', 'file_id' => $file->id, 'path' => $file->path]));
            exit(0);
        } finally {
            @unlink($tmp);
        }
    }

    if ($mode === 'answer') {
        $instance = FormInstance::findOrFail($payload['instance_id']);
        $controller = app(FormInstanceController::class);
        $field = FormInstanceField::findOrFail($payload['field_id']);
        $request = Request::create('/api/form-fields/answer', 'POST', [
            'value' => $payload['value'],
            'revision' => $payload['revision'] ?? null,
        ]);
        $controller->answer($request, $field);
        fwrite(STDOUT, json_encode(['status' => 'ok']));
        exit(0);
    }

    fwrite(STDERR, "Unknown mode: {$mode}");
    exit(2);
} catch (ValidationException $e) {
    fwrite(STDOUT, json_encode(['status' => 'conflict', 'errors' => $e->errors()]));
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, $e::class.': '.$e->getMessage());
    exit(1);
}

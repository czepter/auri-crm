<?php

use App\Crm\Actions\SeedFormInstanceFromTemplate;
use App\Crm\Actions\SyncFormInstanceFields;
use App\Crm\Enums\FormFieldType;
use App\Crm\Models\ClientCase;
use App\Crm\Models\FormField;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Crm\Models\FormInstanceFile;
use App\Crm\Models\FormTemplate;
use App\Enums\StaffRole;
use App\Models\User;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function fileField(array $options = ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false]): FormInstanceField
{
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();

    return FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Ablaufplan eurer Planerin',
        'type' => FormFieldType::File,
        'options' => $options,
    ]);
}

it('seeds an instance as a disconnected copy unaffected by later template edits or deletion', function () {
    $template = FormTemplate::factory()->create(['name' => 'Familienkonstellation']);
    $originalField = FormField::factory()->for($template, 'formTemplate')->create([
        'label' => 'Wer gehört zur engsten Familie?',
        'required' => false,
    ]);
    $instance = FormInstance::factory()->create();

    app(SeedFormInstanceFromTemplate::class)($instance, $template);

    $template->update(['name' => 'Umbenannt']);
    $originalField->update(['label' => 'Retitled', 'required' => true]);
    FormField::factory()->for($template, 'formTemplate')->create(['label' => 'Neue Frage']);
    $template->delete();

    $instance->refresh();

    expect($instance->fields)->toHaveCount(1)
        ->and($instance->fields->sole()->label)->toBe('Wer gehört zur engsten Familie?')
        ->and($instance->fields->sole()->required)->toBeFalse();
});

it('rejects an inactive template as a seed source', function () {
    $project = ClientCase::factory()->create();
    $template = FormTemplate::factory()->inactive()->create();

    $this->actingAs(staffMember(), 'staff')
        ->post("/auftraege/{$project->public_id}/frageboegen", ['template' => $template->public_id])
        ->assertInvalid(['template']);

    expect($project->formInstances()->count())->toBe(0);
});

it('keeps surviving field answers and files while purging removed field files on save', function () {
    Storage::fake('documents');
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();
    $text = FormInstanceField::factory()->for($instance, 'formInstance')->create(['label' => 'Wer kommt?', 'type' => FormFieldType::ShortText, 'sort_order' => 0]);
    $text->answer('Oma');
    $keptUpload = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Plan', 'type' => FormFieldType::File, 'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false], 'sort_order' => 1,
    ]);
    $keptFile = $keptUpload->attachFile(UploadedFile::fake()->create('ablauf.pdf', 10, 'application/pdf'));
    $removedUpload = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'type' => FormFieldType::File, 'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false], 'sort_order' => 2,
    ]);
    $removedFile = $removedUpload->attachFile(UploadedFile::fake()->create('alt.pdf', 10, 'application/pdf'));

    $this->actingAs(staffMember(), 'staff')->patch("/frageboegen/{$instance->public_id}", [
        'name' => $instance->name,
        'revision' => $instance->revision(),
        'fields' => [
            ['id' => $text->public_id, 'label' => 'Wer kommt alles?', 'type' => 'short_text', 'required' => false, 'options' => null],
            ['id' => $keptUpload->public_id, 'label' => 'Plan', 'type' => 'file', 'required' => false, 'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false]],
        ],
    ])->assertRedirect();

    expect($text->fresh()->currentAnswer->value)->toBe('Oma')
        ->and(Storage::disk('documents')->exists($keptFile->path))->toBeTrue()
        ->and(FormInstanceField::find($removedUpload->id))->toBeNull()
        ->and(FormInstanceFile::find($removedFile->id))->toBeNull()
        ->and(Storage::disk('documents')->exists($removedFile->path))->toBeFalse();
});

function questionRow(FormInstanceField $field, ?string $label = null): array
{
    return ['id' => $field->public_id, 'label' => $label ?? $field->label, 'type' => $field->type->value, 'required' => false, 'options' => $field->options];
}

it('keeps answers and files across repeated saves of the questions', function () {
    Storage::fake('documents');
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();
    $staff = staffMember();
    $save = fn (array $rows) => $this->actingAs($staff, 'staff')->patch("/frageboegen/{$instance->public_id}", [
        'name' => $instance->name, 'revision' => $instance->fresh()->revision(), 'fields' => $rows,
    ])->assertSessionHasNoErrors();

    $save([['id' => null, 'label' => 'Plan', 'type' => 'file', 'required' => false, 'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false]]]);
    $field = $instance->fields()->sole();
    $file = $field->attachFile(UploadedFile::fake()->create('ablauf.pdf', 10, 'application/pdf'));
    $field->answer('Oma');

    $save([questionRow($field, 'Ablaufplan')]);
    $save([questionRow($field, 'Ablaufplan')]);

    expect($instance->fields()->sole()->id)->toBe($field->id)
        ->and($field->answers()->sole()->value)->toBe('Oma')
        ->and(Storage::disk('documents')->exists($file->path))->toBeTrue();
});

it('refuses a save of the questions that would overwrite a newer one', function (string $change) {
    Storage::fake('documents');
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $field = FormInstanceField::factory()->for($instance, 'formInstance')->create(['label' => 'Wer kommt?', 'type' => FormFieldType::ShortText]);
    $stale = $instance->revision();
    $rows = [questionRow($field)];

    match ($change) {
        'renamed' => $instance->update(['name' => 'Anders']),
        'reworded' => $field->update(['label' => 'Wer kommt alles?']),
        'added' => FormInstanceField::factory()->for($instance, 'formInstance')->create(['sort_order' => 1]),
    };
    $before = [$instance->fresh()->name, $instance->fields()->pluck('label')->all()];

    $this->actingAs(staffMember(), 'staff')
        ->patch("/frageboegen/{$instance->public_id}", ['name' => 'Ablauf', 'revision' => $stale, 'fields' => $rows])
        ->assertSessionHasErrors('revision');

    expect([$instance->fresh()->name, $instance->fields()->pluck('label')->all()])->toBe($before);
})->with(['renamed', 'reworded', 'added']);

it('saves the questions although an answer arrived in the meantime', function () {
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();
    $field = FormInstanceField::factory()->for($instance, 'formInstance')->create(['type' => FormFieldType::ShortText]);
    $revision = $instance->revision();
    $field->answer('Oma');

    $this->actingAs(staffMember(), 'staff')
        ->patch("/frageboegen/{$instance->public_id}", ['name' => $instance->name, 'revision' => $revision, 'fields' => [questionRow($field, 'Neu')]])
        ->assertSessionHasNoErrors();

    expect($field->fresh()->label)->toBe('Neu')
        ->and($field->answers()->sole()->value)->toBe('Oma');
});

it('refuses removing a field that received a text or file answer since the editor opened', function (string $kind) {
    Storage::fake('documents');
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $removed = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => $kind === 'file' ? 'Ablaufplan' : 'Wer kommt?',
        'type' => $kind === 'file' ? FormFieldType::File : FormFieldType::ShortText,
        'options' => $kind === 'file' ? ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false] : null,
        'sort_order' => 0,
    ]);
    $kept = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Musik',
        'type' => FormFieldType::ShortText,
        'sort_order' => 1,
    ]);
    $staff = staffMember();

    // Tab 2 opens "Fragen und Freigabe" before any answer exists.
    $tabTwoRevision = $instance->fresh()->revision();

    // Tab 1 answers the question while Tab 2 is still open.
    if ($kind === 'file') {
        $this->actingAs($staff, 'staff')
            ->post("/frageboegen-felder/{$removed->public_id}/datei", [
                'file' => UploadedFile::fake()->create('plan.pdf', 10, 'application/pdf'),
            ])
            ->assertRedirect();
    } else {
        $this->actingAs($staff, 'staff')
            ->patch("/frageboegen/{$instance->public_id}/antworten", [
                'answers' => [$removed->public_id => 'Oma'],
            ])
            ->assertRedirect();
    }

    // Tab 2 removes the question and saves with its stale revision.
    $this->actingAs($staff, 'staff')
        ->patch("/frageboegen/{$instance->public_id}", [
            'name' => $instance->name,
            'revision' => $tabTwoRevision,
            'fields' => [questionRow($kept)],
        ])
        ->assertSessionHasErrors(['revision' => __('validation.form_field_answered_since_open')]);

    expect(FormInstanceField::find($removed->id))->not->toBeNull();

    if ($kind === 'file') {
        $file = $removed->files()->sole();
        expect(Storage::disk('documents')->exists($file->path))->toBeTrue();
    } else {
        expect($removed->currentAnswer()->first()?->value)->toBe('Oma');
    }
})->with(['text', 'file']);

it('refuses removing a field whose answer changed since the editor opened', function () {
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $removed = FormInstanceField::factory()->for($instance, 'formInstance')->create(['type' => FormFieldType::ShortText, 'sort_order' => 0]);
    $kept = FormInstanceField::factory()->for($instance, 'formInstance')->create(['type' => FormFieldType::ShortText, 'sort_order' => 1]);
    $removed->answer('Strand');
    $staff = staffMember();

    $tabTwoRevision = $instance->fresh()->revision();

    $this->actingAs($staff, 'staff')
        ->patch("/frageboegen/{$instance->public_id}/antworten", ['answers' => [$removed->public_id => 'Wald']])
        ->assertRedirect();

    $this->actingAs($staff, 'staff')
        ->patch("/frageboegen/{$instance->public_id}", [
            'name' => $instance->name,
            'revision' => $tabTwoRevision,
            'fields' => [questionRow($kept)],
        ])
        ->assertSessionHasErrors(['revision' => __('validation.form_field_answered_since_open')]);

    expect($removed->fresh()->currentAnswer()->first()?->value)->toBe('Wald');
});

it('allows removing unanswered fields and fields already answered when the editor opened', function () {
    Storage::fake('documents');
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $unanswered = FormInstanceField::factory()->for($instance, 'formInstance')->create(['type' => FormFieldType::ShortText, 'sort_order' => 0]);
    $answered = FormInstanceField::factory()->for($instance, 'formInstance')->create(['type' => FormFieldType::ShortText, 'sort_order' => 1]);
    $answeredFile = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'type' => FormFieldType::File,
        'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false],
        'sort_order' => 2,
    ]);
    $kept = FormInstanceField::factory()->for($instance, 'formInstance')->create(['type' => FormFieldType::ShortText, 'sort_order' => 3]);

    $answered->answer('Schon da');
    $file = $answeredFile->attachFile(UploadedFile::fake()->create('alt.pdf', 10, 'application/pdf'));

    $this->actingAs(staffMember(), 'staff')
        ->patch("/frageboegen/{$instance->public_id}", [
            'name' => $instance->name,
            'revision' => $instance->fresh()->revision(),
            'fields' => [questionRow($kept)],
        ])
        ->assertSessionHasNoErrors();

    expect($instance->fields()->pluck('id')->all())->toBe([$kept->id])
        ->and(FormInstanceField::find($unanswered->id))->toBeNull()
        ->and(FormInstanceField::find($answered->id))->toBeNull()
        ->and(Storage::disk('documents')->exists($file->path))->toBeFalse();
});

it('refuses a concurrent removal once an answer transaction commits first', function () {
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $removed = FormInstanceField::factory()->for($instance, 'formInstance')->create(['type' => FormFieldType::ShortText, 'sort_order' => 0]);
    $kept = FormInstanceField::factory()->for($instance, 'formInstance')->create(['type' => FormFieldType::ShortText, 'sort_order' => 1]);
    $stale = $instance->fresh()->revision();
    $removal = null;

    Event::listen(TransactionCommitted::class, function () use ($instance, $kept, $stale, &$removal) {
        if ($removal !== null) {
            return;
        }

        $removal = 'running';

        try {
            app(SyncFormInstanceFields::class)($instance->fresh(), [questionRow($kept)], $stale, $instance->name);
            $removal = 'accepted';
        } catch (ValidationException) {
            $removal = 'refused';
        }
    });

    $this->actingAs(staffMember(), 'staff')
        ->patch("/frageboegen/{$instance->public_id}/antworten", ['answers' => [$removed->public_id => 'Oma']])
        ->assertRedirect();

    expect($removal)->toBe('refused')
        ->and($removed->fresh()->currentAnswer()->first()?->value)->toBe('Oma');
});

it('lets only one of two saves with the same revision rename the questionnaire', function () {
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $revision = $instance->revision();
    $second = null;

    // The second save arrives the moment the first one lets go of its lock.
    Event::listen(TransactionCommitted::class, function () use ($instance, $revision, &$second) {
        if ($second !== null) {
            return;
        }

        $second = 'running';

        try {
            app(SyncFormInstanceFields::class)($instance->fresh(), [], $revision);
            $second = 'accepted';
        } catch (ValidationException) {
            $second = 'refused';
        }
    });

    $this->actingAs(staffMember(), 'staff')
        ->patch("/frageboegen/{$instance->public_id}", ['name' => 'Erster', 'revision' => $revision, 'fields' => []])
        ->assertSessionHasNoErrors();

    expect($second)->toBe('refused')
        ->and($instance->fresh()->name)->toBe('Erster');
});

it('rejects a type change on an answered field and rejects duplicate field ids', function () {
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();
    $field = FormInstanceField::factory()->for($instance, 'formInstance')->create(['type' => FormFieldType::ShortText]);
    $field->answer('Oma');

    $this->actingAs(staffMember(), 'staff')->patch("/frageboegen/{$instance->public_id}", [
        'name' => $instance->name,
        'revision' => $instance->revision(),
        'fields' => [['id' => $field->public_id, 'label' => 'Frage', 'type' => 'text', 'required' => false, 'options' => null]],
    ])->assertInvalid(['fields.0.type']);

    $row = ['id' => $field->public_id, 'label' => 'Frage', 'type' => 'short_text', 'required' => false, 'options' => null];
    $this->actingAs(staffMember(), 'staff')
        ->patch("/frageboegen/{$instance->public_id}", ['name' => $instance->name, 'revision' => $instance->revision(), 'fields' => [$row, $row]])
        ->assertInvalid(['fields.0.id']);

    expect($field->fresh()->type)->toBe(FormFieldType::ShortText);
});

it('never lets a field id of another instance modify this one', function () {
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();
    $foreign = FormInstanceField::factory()->for(FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(), 'formInstance')->create(['label' => 'Fremd', 'type' => FormFieldType::ShortText]);

    $this->actingAs(staffMember(), 'staff')->patch("/frageboegen/{$instance->public_id}", [
        'name' => $instance->name,
        'revision' => $instance->revision(),
        'fields' => [['id' => $foreign->public_id, 'label' => 'Eigen', 'type' => 'short_text', 'required' => false, 'options' => null]],
    ])->assertRedirect();

    expect($foreign->fresh()->label)->toBe('Fremd')
        ->and($instance->fresh()->fields->sole()->label)->toBe('Eigen');
});

it('gates project forms view by project visibility', function (StaffRole $role, int $status) {
    $project = ClientCase::factory()->create();

    $this->actingAs(staffMember($role), 'staff')
        ->get("/auftraege/{$project->public_id}/frageboegen")
        ->assertStatus($status);
})->with([
    [StaffRole::Admin, 200],
    [StaffRole::Manager, 200],
    [StaffRole::Contributor, 403],
    [StaffRole::Reader, 200],
]);

it('appends immutable answer versions only for changed answers and ignores foreign fields', function () {
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();
    [$same, $changed, $empty] = FormInstanceField::factory()->count(3)->for($instance, 'formInstance')->create()->all();
    $foreign = FormInstanceField::factory()
        ->for(FormInstance::factory()->for(ClientCase::factory()->create(), 'case'), 'formInstance')
        ->create();
    $same->answer('Strand');
    $changed->answer('Strand');
    $v1 = $changed->currentAnswer;

    $this->actingAs(staffMember(), 'staff')
        ->patch("/frageboegen/{$instance->public_id}/antworten", ['answers' => [
            $same->public_id => 'Strand',
            $changed->public_id => 'Stadt',
            $empty->public_id => '',
            $foreign->public_id => 'Wald',
        ]])
        ->assertRedirect();

    expect($same->answers()->count())->toBe(1)
        ->and($changed->answers()->count())->toBe(2)
        ->and($changed->currentAnswer()->first()->value)->toBe('Stadt')
        ->and($v1->fresh()->value)->toBe('Strand')
        ->and($empty->answers()->count())->toBe(0)
        ->and($foreign->answers()->count())->toBe(0);
});

it('rejects answering or uploading for staff without ManageFormTemplates', function () {
    Storage::fake('documents');
    $field = fileField();

    $this->actingAs(staffMember(StaffRole::Contributor), 'staff')
        ->patch("/frageboegen/{$field->formInstance->public_id}/antworten", ['answers' => [$field->public_id => 'Strand']])
        ->assertForbidden();

    $this->actingAs(staffMember(StaffRole::Contributor), 'staff')
        ->post("/frageboegen-felder/{$field->public_id}/datei", [
            'file' => UploadedFile::fake()->create('ablauf.pdf', 10, 'application/pdf'),
        ])
        ->assertForbidden();

    expect($field->answers()->count())->toBe(0)
        ->and($field->files()->count())->toBe(0);
});

it('enforces allowed file format and max size on uploads and blocks disallowed formats in config', function () {
    Storage::fake('documents');
    $field = fileField(['formats' => ['pdf'], 'maxSize' => 1, 'multiple' => false]);

    $this->actingAs(staffMember(), 'staff')
        ->post("/frageboegen-felder/{$field->public_id}/datei", [
            'file' => UploadedFile::fake()->create('makro.docx', 40, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
        ])
        ->assertSessionHasErrors('file');

    $this->actingAs(staffMember(), 'staff')
        ->post("/frageboegen-felder/{$field->public_id}/datei", [
            'file' => UploadedFile::fake()->create('gross.pdf', 2048, 'application/pdf'),
        ])
        ->assertSessionHasErrors('file');

    $this->actingAs(staffMember(), 'staff')
        ->patch("/frageboegen/{$field->formInstance->public_id}", [
            'name' => 'Ablauf',
            'revision' => $field->formInstance->revision(),
            'fields' => [
                ['label' => 'Ablaufplan', 'type' => 'file', 'required' => true, 'options' => ['formats' => ['exe'], 'maxSize' => 10, 'multiple' => false]],
            ],
        ])
        ->assertSessionHasErrors('fields.0.options.formats.0');

    expect($field->files()->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBeEmpty();
});

it('replaces single-file uploads, keeps multiple uploads, downloads from documents disk and deletes bytes', function () {
    Storage::fake('media');
    Storage::fake('documents');
    $single = fileField();
    $many = fileField(['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => true]);

    foreach ([$single, $many] as $field) {
        foreach (['eins.pdf', 'zwei.pdf'] as $name) {
            $this->actingAs(staffMember(), 'staff')
                ->post("/frageboegen-felder/{$field->public_id}/datei", [
                    'file' => UploadedFile::fake()->create($name, 10, 'application/pdf'),
                ]);
        }
    }

    $surviving = $single->files()->sole();
    expect($surviving->name)->toBe('zwei.pdf')
        ->and($many->files()->pluck('name')->all())->toBe(['eins.pdf', 'zwei.pdf'])
        ->and(Storage::disk('documents')->allFiles())->toHaveCount(3)
        ->and(Storage::disk('media')->allFiles())->toBeEmpty();

    $this->actingAs(User::factory()->create(), 'staff')
        ->get("/fragebogen-dateien/{$surviving->public_id}")
        ->assertOk()
        ->assertDownload('zwei.pdf');

    $this->actingAs(staffMember(), 'staff')
        ->delete("/fragebogen-dateien/{$surviving->public_id}")
        ->assertRedirect();

    expect($single->files()->count())->toBe(0)
        ->and(Storage::disk('documents')->exists($surviving->path))->toBeFalse();
});

it('refuses studio answer save and file upload when questions changed since editor opened', function () {
    Storage::fake('documents');
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $text = FormInstanceField::factory()->for($instance, 'formInstance')->create(['label' => 'Musik', 'type' => FormFieldType::ShortText, 'sort_order' => 0]);
    $fileField = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Plan', 'type' => FormFieldType::File, 'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false], 'sort_order' => 1,
    ]);
    $staleRevision = $instance->fresh()->revision();

    // Another studio tab changes the questions.
    app(SyncFormInstanceFields::class)($instance->fresh(), [
        questionRow($text, 'Musikwünsche'),
        questionRow($fileField, 'Ablaufplan'),
    ], $staleRevision, $instance->name);

    $this->actingAs(staffMember(), 'staff')
        ->patch("/frageboegen/{$instance->public_id}/antworten", [
            'revision' => $staleRevision,
            'answers' => [$text->public_id => 'Jazz'],
        ])
        ->assertSessionHasErrors('revision');

    $this->actingAs(staffMember(), 'staff')
        ->post("/frageboegen-felder/{$fileField->public_id}/datei", [
            'revision' => $staleRevision,
            'file' => UploadedFile::fake()->create('plan.pdf', 10, 'application/pdf'),
        ])
        ->assertSessionHasErrors('revision');

    expect($text->fresh()->currentAnswer)->toBeNull()
        ->and($fileField->files()->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBeEmpty();
});

it('warns the second studio tab instead of overwriting the same text or single-file answer', function () {
    Storage::fake('documents');
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $first = FormInstanceField::factory()->for($instance, 'formInstance')->create(['label' => 'Musik', 'type' => FormFieldType::ShortText, 'sort_order' => 0]);
    $second = FormInstanceField::factory()->for($instance, 'formInstance')->create(['label' => 'Ort', 'type' => FormFieldType::ShortText, 'sort_order' => 1]);
    $fileField = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Plan', 'type' => FormFieldType::File, 'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false], 'sort_order' => 2,
    ]);
    $staff = staffMember();
    $initialRevision = $instance->fresh()->revision();

    // Tab 1 answers first field and uploads to file field.
    $this->actingAs($staff, 'staff')
        ->patch("/frageboegen/{$instance->public_id}/antworten", [
            'revision' => $initialRevision,
            'answers' => [$first->public_id => 'Jazz'],
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($staff, 'staff')
        ->post("/frageboegen-felder/{$fileField->public_id}/datei", [
            'revision' => $initialRevision,
            'file' => UploadedFile::fake()->create('eins.pdf', 10, 'application/pdf'),
        ])
        ->assertSessionHasNoErrors();

    // Tab 2 with stale revision tries to overwrite first field and file field.
    $this->actingAs($staff, 'staff')
        ->patch("/frageboegen/{$instance->public_id}/antworten", [
            'revision' => $initialRevision,
            'answers' => [$first->public_id => 'Rock'],
        ])
        ->assertSessionHasErrors(["answers.{$first->public_id}", 'revision']);

    $this->actingAs($staff, 'staff')
        ->post("/frageboegen-felder/{$fileField->public_id}/datei", [
            'revision' => $initialRevision,
            'file' => UploadedFile::fake()->create('zwei.pdf', 10, 'application/pdf'),
        ])
        ->assertSessionHasErrors(["answers.{$fileField->public_id}", 'revision']);

    expect($first->fresh()->currentAnswer?->value)->toBe('Jazz')
        ->and($fileField->files()->pluck('name')->all())->toBe(['eins.pdf'])
        ->and(Storage::disk('documents')->allFiles())->toHaveCount(1);

    // Tab 2 answering a DIFFERENT field with initialRevision still succeeds.
    $this->actingAs($staff, 'staff')
        ->patch("/frageboegen/{$instance->public_id}/antworten", [
            'revision' => $initialRevision,
            'answers' => [$second->public_id => 'Schloss'],
        ])
        ->assertSessionHasNoErrors();

    expect($first->fresh()->currentAnswer?->value)->toBe('Jazz')
        ->and($second->fresh()->currentAnswer?->value)->toBe('Schloss');
});

it('allows studio to clear a group_photos answer with empty JSON payload', function () {
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(['name' => 'Ablauf']);
    $groupField = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Gruppenfotos',
        'type' => FormFieldType::GroupPhotos,
        'options' => ['suggestions' => ['Familie'], 'minutesPerGroup' => 2],
        'sort_order' => 0,
    ]);
    $groupField->answer(json_encode(['people' => [], 'groups' => [['name' => 'Familie', 'members' => []]]]));

    $this->actingAs(staffMember(), 'staff')
        ->patch("/frageboegen/{$instance->public_id}/antworten", [
            'revision' => $instance->fresh()->revision(),
            'answers' => [$groupField->public_id => '{"people":[],"groups":[]}'],
        ])
        ->assertSessionHasNoErrors();

    expect($groupField->fresh()->currentAnswer?->value)->toBeNull()
        ->and($groupField->answers()->count())->toBe(2);
});

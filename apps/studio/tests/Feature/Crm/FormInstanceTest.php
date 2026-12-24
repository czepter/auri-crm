<?php

use App\Crm\Actions\SeedFormInstanceFromTemplate;
use App\Crm\Enums\FormFieldType;
use App\Crm\Models\ClientCase;
use App\Crm\Models\FormField;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Crm\Models\FormInstanceFile;
use App\Crm\Models\FormTemplate;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// --- SeedFormInstanceFromTemplate: the deep, disconnected copy ---------

it('seeds an instance\'s fields from a template\'s current fields, matching them exactly', function () {
    $template = FormTemplate::factory()->create(['name' => 'Ablaufplan']);
    FormField::factory()->for($template, 'formTemplate')->required()->create([
        'label' => 'Wann beginnt das Getting Ready?',
        'sort_order' => 0,
    ]);
    FormField::factory()->for($template, 'formTemplate')->select(['Ja', 'Nein'])->create([
        'label' => 'Darf während der Zeremonie fotografiert werden?',
        'sort_order' => 1,
    ]);
    $instance = FormInstance::factory()->create();

    app(SeedFormInstanceFromTemplate::class)($instance, $template);

    expect($instance->fields)->toHaveCount(2)
        ->and($instance->fields->first()->label)->toBe('Wann beginnt das Getting Ready?')
        ->and($instance->fields->first()->required)->toBeTrue()
        ->and($instance->fields->last()->type)->toBe(FormFieldType::Select)
        ->and($instance->fields->last()->options)->toBe(['Ja', 'Nein']);
});

it('leaves an instance already seeded from a template untouched when the template is edited afterwards', function () {
    // The acceptance criterion, proven directly: FormTemplate::copyFields()
    // hands back a disconnected copy with no id and no form_template_id, so
    // nothing written into the instance can be reached by a later write to
    // the template — the whole reason FormInstance exists rather than a
    // project holding a live reference to the template it started from.
    $template = FormTemplate::factory()->create(['name' => 'Familienkonstellation']);
    $originalField = FormField::factory()->for($template, 'formTemplate')->create([
        'label' => 'Wer gehört zur engsten Familie?',
        'required' => false,
    ]);
    $instance = FormInstance::factory()->create();

    app(SeedFormInstanceFromTemplate::class)($instance, $template);

    $seededLabel = $instance->fields->sole()->label;
    $seededRequired = $instance->fields->sole()->required;

    // Edit the template: rename it, relabel and re-require its field, then
    // add a second question and delete the template outright.
    $template->update(['name' => 'Umbenannt']);
    $originalField->update(['label' => 'Retitled', 'required' => true]);
    FormField::factory()->for($template, 'formTemplate')->create(['label' => 'Neue Frage']);

    $instance->refresh();

    expect($instance->fields)->toHaveCount(1)
        ->and($instance->fields->sole()->label)->toBe($seededLabel)
        ->and($instance->fields->sole()->required)->toBe($seededRequired)
        ->and($instance->fields->sole()->label)->not->toBe('Retitled');

    $template->delete();
    $instance->refresh();

    expect($instance->fields)->toHaveCount(1)
        ->and($instance->fields->sole()->label)->toBe($seededLabel);
});

it('seeds nothing from a template with no fields', function () {
    $template = FormTemplate::factory()->create();
    $instance = FormInstance::factory()->create();

    app(SeedFormInstanceFromTemplate::class)($instance, $template);

    expect($instance->fields)->toHaveCount(0);
});

// --- FormInstanceController: creating and personalising -----------------

it('creates a blank form instance for a project', function () {
    $user = staffMember();
    $project = ClientCase::factory()->create();

    $this->actingAs($user, 'staff')
        ->post("/auftraege/{$project->public_id}/frageboegen", [])
        ->assertRedirect();

    $instance = $project->formInstances()->sole();

    expect($instance->name)->toBe('Neuer Fragebogen')
        ->and($instance->source_template_name)->toBeNull()
        ->and($instance->fields)->toHaveCount(0);

    $row = AuditLog::where('event', 'form_instance.created')->sole();
    expect($row->actor_id)->toBe($user->id)
        ->and($row->subject)->toBe($instance->public_id);
});

it('creates a form instance seeded from a template via the store action', function () {
    $project = ClientCase::factory()->create();
    $template = FormTemplate::factory()->create(['name' => 'Ablaufplan']);
    FormField::factory()->for($template, 'formTemplate')->create(['label' => 'Frage 1']);
    FormField::factory()->for($template, 'formTemplate')->create(['label' => 'Frage 2']);

    $this->actingAs(staffMember(), 'staff')
        ->post("/auftraege/{$project->public_id}/frageboegen", ['template' => $template->public_id])
        ->assertRedirect();

    $instance = $project->formInstances()->sole();

    expect($instance->name)->toBe('Ablaufplan')
        ->and($instance->source_template_name)->toBe('Ablaufplan')
        ->and($instance->fields)->toHaveCount(2);
});

it('rejects an inactive template as a seed source', function () {
    $project = ClientCase::factory()->create();
    $template = FormTemplate::factory()->inactive()->create();

    $this->actingAs(staffMember(), 'staff')
        ->post("/auftraege/{$project->public_id}/frageboegen", ['template' => $template->public_id])
        ->assertInvalid(['template']);

    expect($project->formInstances()->count())->toBe(0);
});

it('copies a field\'s help text and keeps it independent of the template afterwards', function () {
    $template = FormTemplate::factory()->create();
    $templateField = FormField::factory()->for($template, 'formTemplate')->create(['help' => 'Gemeint ist die Zeit vor der Trauung.']);
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();

    app(SeedFormInstanceFromTemplate::class)($instance, $template);
    $field = $instance->fields()->sole();

    expect($field->help)->toBe('Gemeint ist die Zeit vor der Trauung.');

    $this->actingAs(staffMember(), 'staff')->patch("/frageboegen/{$instance->public_id}", [
        'name' => $instance->name,
        'fields' => [['id' => $field->public_id, 'label' => $field->label, 'type' => 'text', 'required' => false, 'help' => 'Nur für dieses Paar.', 'options' => null]],
    ])->assertRedirect();

    expect($field->fresh()->help)->toBe('Nur für dieses Paar.')
        ->and($templateField->fresh()->help)->toBe('Gemeint ist die Zeit vor der Trauung.');

    $templateField->update(['help' => 'Geändert in der Vorlage.']);

    expect($field->fresh()->help)->toBe('Nur für dieses Paar.');
});

it('keeps the answer when only the help text of an answered field changes', function () {
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();
    $field = FormInstanceField::factory()->for($instance, 'formInstance')->create(['label' => 'Wer kommt?']);
    $field->answer('Oma');

    $this->actingAs(staffMember(), 'staff')->patch("/frageboegen/{$instance->public_id}", [
        'name' => $instance->name,
        'fields' => [['id' => $field->public_id, 'label' => 'Wer kommt?', 'type' => 'text', 'required' => false, 'help' => 'Auch Kinder.', 'options' => null]],
    ])->assertRedirect();

    expect($field->fresh()->help)->toBe('Auch Kinder.')
        ->and($field->fresh()->currentAnswer->value)->toBe('Oma');
});

it('personalises an instance\'s fields and name, wholesale replacing what was there, without touching its source template', function () {
    $user = staffMember();
    $project = ClientCase::factory()->create();
    $template = FormTemplate::factory()->create(['name' => 'Ablaufplan']);
    $templateField = FormField::factory()->for($template, 'formTemplate')->create(['label' => 'Unveränderte Vorlagenfrage']);

    $instance = FormInstance::factory()->for($project, 'case')->create(['name' => 'Ablaufplan', 'source_template_name' => 'Ablaufplan']);
    app(SeedFormInstanceFromTemplate::class)($instance, $template);
    $seededFieldId = $instance->fields->sole()->id;

    $this->actingAs($user, 'staff')->patch("/frageboegen/{$instance->public_id}", [
        'name' => 'After-Wedding · Ablauf & Wünsche',
        'fields' => [
            ['label' => 'Wohin soll es gehen?', 'type' => 'select', 'required' => true, 'options' => ['Strand', 'Stadt']],
            ['label' => 'Freitextfrage nur für dieses Projekt', 'type' => 'text', 'required' => false, 'options' => null],
        ],
    ])->assertRedirect();

    $instance->refresh();

    expect($instance->name)->toBe('After-Wedding · Ablauf & Wünsche')
        ->and($instance->fields)->toHaveCount(2)
        ->and($instance->fields->pluck('sort_order')->all())->toBe([0, 1])
        ->and($instance->fields->first()->options)->toBe(['Strand', 'Stadt'])
        ->and(FormInstanceField::find($seededFieldId))->toBeNull();

    // The source template — name and its own field — is untouched.
    expect($template->fresh()->name)->toBe('Ablaufplan')
        ->and($templateField->fresh()->label)->toBe('Unveränderte Vorlagenfrage');

    $row = AuditLog::where('event', 'form_instance.updated')->sole();
    expect($row->subject)->toBe($instance->public_id);
});

it('keeps answers and files of fields that survive a save', function () {
    Storage::fake('documents');
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();
    $text = FormInstanceField::factory()->for($instance, 'formInstance')->create(['label' => 'Wer kommt?', 'type' => FormFieldType::ShortText, 'sort_order' => 0]);
    $text->answer('Oma');
    $upload = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Plan', 'type' => FormFieldType::File, 'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false], 'sort_order' => 1,
    ]);
    $file = $upload->attachFile(UploadedFile::fake()->create('ablauf.pdf', 10, 'application/pdf'));

    $this->actingAs(staffMember(), 'staff')->patch("/frageboegen/{$instance->public_id}", [
        'name' => $instance->name,
        'fields' => [
            ['id' => $text->public_id, 'label' => 'Wer kommt alles?', 'type' => 'short_text', 'required' => false, 'options' => null],
            ['id' => $upload->public_id, 'label' => 'Plan', 'type' => 'file', 'required' => false, 'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false]],
        ],
    ])->assertRedirect();

    expect($text->fresh()->label)->toBe('Wer kommt alles?')
        ->and($text->fresh()->currentAnswer->value)->toBe('Oma')
        ->and($upload->fresh()->public_id)->toBe($upload->public_id)
        ->and($file->fresh())->not->toBeNull()
        ->and(Storage::disk('documents')->exists($file->path))->toBeTrue();
});

it('purges the files of a field removed by a save', function () {
    Storage::fake('documents');
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();
    $text = FormInstanceField::factory()->for($instance, 'formInstance')->create(['type' => FormFieldType::ShortText, 'sort_order' => 0]);
    $upload = FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'type' => FormFieldType::File, 'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false], 'sort_order' => 1,
    ]);
    $upload->attachFile(UploadedFile::fake()->create('ablauf.pdf', 10, 'application/pdf'));

    $this->actingAs(staffMember(), 'staff')->patch("/frageboegen/{$instance->public_id}", [
        'name' => $instance->name,
        'fields' => [['id' => $text->public_id, 'label' => $text->label, 'type' => 'short_text', 'required' => false, 'options' => null]],
    ])->assertRedirect();

    expect(FormInstanceField::find($upload->id))->toBeNull()
        ->and(FormInstanceFile::count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBeEmpty();
});

it('rejects a type change on an answered field', function () {
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();
    $field = FormInstanceField::factory()->for($instance, 'formInstance')->create(['type' => FormFieldType::ShortText]);
    $field->answer('Oma');

    $this->actingAs(staffMember(), 'staff')->patch("/frageboegen/{$instance->public_id}", [
        'name' => $instance->name,
        'fields' => [['id' => $field->public_id, 'label' => 'Frage', 'type' => 'text', 'required' => false, 'options' => null]],
    ])->assertInvalid(['fields.0.type']);

    expect($field->fresh()->type)->toBe(FormFieldType::ShortText)
        ->and($field->fresh()->currentAnswer->value)->toBe('Oma');
});

it('changes the type of an unanswered field in place', function () {
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();
    $field = FormInstanceField::factory()->for($instance, 'formInstance')->create(['type' => FormFieldType::ShortText]);

    $this->actingAs(staffMember(), 'staff')->patch("/frageboegen/{$instance->public_id}", [
        'name' => $instance->name,
        'fields' => [['id' => $field->public_id, 'label' => 'Frage', 'type' => 'text', 'required' => false, 'options' => null]],
    ])->assertRedirect();

    expect($instance->fresh()->fields->sole())
        ->public_id->toBe($field->public_id)
        ->type->toBe(FormFieldType::Text);
});

it('rejects two rows with the same field id', function () {
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();
    $field = FormInstanceField::factory()->for($instance, 'formInstance')->create(['type' => FormFieldType::ShortText]);
    $row = ['id' => $field->public_id, 'label' => 'Frage', 'type' => 'short_text', 'required' => false, 'options' => null];

    $this->actingAs(staffMember(), 'staff')
        ->patch("/frageboegen/{$instance->public_id}", ['name' => $instance->name, 'fields' => [$row, $row]])
        ->assertInvalid(['fields.0.id']);
});

it('never lets a field id of another instance modify this one', function () {
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();
    $foreign = FormInstanceField::factory()->for(FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create(), 'formInstance')->create(['label' => 'Fremd', 'type' => FormFieldType::ShortText]);

    $this->actingAs(staffMember(), 'staff')->patch("/frageboegen/{$instance->public_id}", [
        'name' => $instance->name,
        'fields' => [['id' => $foreign->public_id, 'label' => 'Eigen', 'type' => 'short_text', 'required' => false, 'options' => null]],
    ])->assertRedirect();

    expect($foreign->fresh()->label)->toBe('Fremd')
        ->and($instance->fresh()->fields->sole()->label)->toBe('Eigen');
});

it('opens the project forms screen to whoever can view the project, regardless of ManageFormTemplates', function (StaffRole $role, int $status) {
    // The screen itself only gates on ClientCase::view — the same rule every
    // other project tab uses (CaseController::quotes(), ::shoots()) — so
    // Contributor, who holds no ViewAllCases capability and is not
    // crewed on this uncrewed project, gets 403 here just as it would on
    // /shootings or /angebote. canManageForms is what the screen itself
    // uses to decide whether to render the editing controls.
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

it('lists a project\'s form instances with their fields on the project screen', function () {
    $project = ClientCase::factory()->create();
    $template = FormTemplate::factory()->create(['name' => 'Wunschliste Gruppenfotos']);
    $instance = FormInstance::factory()->for($project, 'case')->create(['name' => 'Wunschliste Gruppenfotos', 'source_template_name' => 'Wunschliste Gruppenfotos']);
    app(SeedFormInstanceFromTemplate::class)($instance, $template);
    FormField::factory()->for($template, 'formTemplate')->create();

    $props = $this->actingAs(staffMember(), 'staff')
        ->get("/auftraege/{$project->public_id}/frageboegen")
        ->assertOk()
        ->viewData('page')['props'];

    expect(collect($props['formInstances'])->pluck('name'))->toContain('Wunschliste Gruppenfotos')
        ->and(collect($props['formTemplates'])->pluck('label'))->toContain('Wunschliste Gruppenfotos');
});

it('carries no integer identifier in the props', function () {
    $project = ClientCase::factory()->create();
    $instance = FormInstance::factory()->for($project, 'case')->create();
    $field = FormInstanceField::factory()->for($instance, 'formInstance')->create();

    $props = $this->actingAs(staffMember(), 'staff')
        ->get("/auftraege/{$project->public_id}/frageboegen")
        ->assertOk()
        ->viewData('page')['props'];

    expect(integerIdPaths($props))->toBe([]);

    // Not a dead assertion — proves the fixture actually reached the props.
    expect(collect($props['formInstances'])->pluck('id'))->toContain($instance->public_id);
    expect(collect($props['formInstances'])->flatMap(fn ($i) => collect($i['fields'])->pluck('id')))->toContain($field->public_id);
});

// --- FormInstanceController::answer — E-03's FormAnswer, over HTTP --------

it('records an answer via the controller and audit-logs it', function () {
    $user = staffMember();
    $project = ClientCase::factory()->create();
    $instance = FormInstance::factory()->for($project, 'case')->create();
    $field = FormInstanceField::factory()->for($instance, 'formInstance')->create();

    $this->actingAs($user, 'staff')
        ->patch("/frageboegen/{$instance->public_id}/antworten", ['answers' => [$field->public_id => 'Strand']])
        ->assertRedirect();

    expect($field->currentAnswer->value)->toBe('Strand');

    $row = AuditLog::where('event', 'form_instance_field.answered')->sole();
    expect($row->actor_id)->toBe($user->id)
        ->and($row->subject)->toBe($field->public_id);
});

it('editing an already-answered field over HTTP keeps the previous answer retrievable, not overwritten', function () {
    $project = ClientCase::factory()->create();
    $instance = FormInstance::factory()->for($project, 'case')->create();
    $field = FormInstanceField::factory()->for($instance, 'formInstance')->create();
    $this->actingAs(staffMember(), 'staff')
        ->patch("/frageboegen/{$instance->public_id}/antworten", ['answers' => [$field->public_id => 'Strand']]);
    $v1 = $field->currentAnswer;

    $this->actingAs(staffMember(), 'staff')
        ->patch("/frageboegen/{$instance->public_id}/antworten", ['answers' => [$field->public_id => 'Stadt']])
        ->assertRedirect();

    expect($field->currentAnswer()->first()->value)->toBe('Stadt')
        ->and($field->answers()->count())->toBe(2)
        ->and($v1->fresh()->value)->toBe('Strand');
});

it('exposes the current answer to the props once the field has been answered', function () {
    $project = ClientCase::factory()->create();
    $instance = FormInstance::factory()->for($project, 'case')->create();
    $field = FormInstanceField::factory()->for($instance, 'formInstance')->create();
    $field->answer('Strand');

    $props = $this->actingAs(staffMember(), 'staff')
        ->get("/auftraege/{$project->public_id}/frageboegen")
        ->assertOk()
        ->viewData('page')['props'];

    $fieldProp = collect($props['formInstances'])->sole()['fields'][0];
    expect($fieldProp['currentAnswer'])->toBe('Strand')
        ->and($fieldProp['answeredAt'])->not->toBeNull();
});

it('rejects answering a field to a staff member without ManageFormTemplates', function () {
    $project = ClientCase::factory()->create();
    $instance = FormInstance::factory()->for($project, 'case')->create();
    $field = FormInstanceField::factory()->for($instance, 'formInstance')->create();

    $this->actingAs(staffMember(StaffRole::Contributor), 'staff')
        ->patch("/frageboegen/{$instance->public_id}/antworten", ['answers' => [$field->public_id => 'Strand']])
        ->assertForbidden();

    expect($field->answers()->count())->toBe(0);
});

it('appends a version only for changed answers and writes nothing to another questionnaire\'s field', function () {
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();
    [$same, $changed, $empty] = FormInstanceField::factory()->count(3)->for($instance, 'formInstance')->create()->all();
    $foreign = FormInstanceField::factory()
        ->for(FormInstance::factory()->for(ClientCase::factory()->create(), 'case'), 'formInstance')
        ->create();
    $same->answer('Strand');
    $changed->answer('Strand');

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
        ->and($empty->answers()->count())->toBe(0)
        ->and($foreign->answers()->count())->toBe(0)
        ->and(AuditLog::where('event', 'form_instance_field.answered')->sole()->subject)->toBe($changed->public_id);
});

// --- E-03: "Datei" fields --------------------------------------------

function fileField(array $options = ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false]): FormInstanceField
{
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();

    return FormInstanceField::factory()->for($instance, 'formInstance')->create([
        'label' => 'Ablaufplan eurer Planerin',
        'type' => FormFieldType::File,
        'options' => $options,
    ]);
}

it('stores an allowed file against a file field', function () {
    Storage::fake('documents');
    $field = fileField();

    $this->actingAs(staffMember(), 'staff')
        ->post("/frageboegen-felder/{$field->public_id}/datei", [
            'file' => UploadedFile::fake()->create('ablauf.pdf', 40, 'application/pdf'),
        ])
        ->assertRedirect();

    $stored = $field->files()->sole();
    expect($stored->name)->toBe('ablauf.pdf')
        ->and(Storage::disk('documents')->exists($stored->path))->toBeTrue();
});

it('rejects a file whose format the field never allowed', function () {
    Storage::fake('documents');
    $field = fileField();

    $this->actingAs(staffMember(), 'staff')
        ->post("/frageboegen-felder/{$field->public_id}/datei", [
            'file' => UploadedFile::fake()->create('makro.docx', 40, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
        ])
        ->assertSessionHasErrors('file');

    expect($field->files()->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBeEmpty();
});

it('rejects a file over the size the field allows', function () {
    Storage::fake('documents');
    $field = fileField(['formats' => ['pdf'], 'maxSize' => 1, 'multiple' => false]);

    $this->actingAs(staffMember(), 'staff')
        ->post("/frageboegen-felder/{$field->public_id}/datei", [
            'file' => UploadedFile::fake()->create('gross.pdf', 2048, 'application/pdf'),
        ])
        ->assertSessionHasErrors('file');

    expect($field->files()->count())->toBe(0);
});

it('replaces the file on a single-file field and keeps both on a multiple one', function () {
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

    expect($single->files()->pluck('name')->all())->toBe(['zwei.pdf'])
        ->and($many->files()->pluck('name')->all())->toBe(['eins.pdf', 'zwei.pdf'])
        // The replaced upload took its bytes with it: one file per surviving row.
        ->and(Storage::disk('documents')->allFiles())->toHaveCount(3);
});

it('deletes a file and its bytes', function () {
    Storage::fake('documents');
    $field = fileField();
    $file = $field->attachFile(UploadedFile::fake()->create('ablauf.pdf', 10, 'application/pdf'));

    $this->actingAs(staffMember(), 'staff')
        ->delete("/fragebogen-dateien/{$file->public_id}")
        ->assertRedirect();

    expect($field->files()->count())->toBe(0)
        ->and(Storage::disk('documents')->exists($file->path))->toBeFalse();
});

it('rejects uploading to a file field for a staff member without ManageFormTemplates', function () {
    Storage::fake('documents');
    $field = fileField();

    $this->actingAs(staffMember(StaffRole::Contributor), 'staff')
        ->post("/frageboegen-felder/{$field->public_id}/datei", [
            'file' => UploadedFile::fake()->create('ablauf.pdf', 10, 'application/pdf'),
        ])
        ->assertForbidden();

    expect($field->files()->count())->toBe(0);
});

it('keeps a file field\'s upload config in the same options column select uses', function () {
    $project = ClientCase::factory()->create();
    $instance = FormInstance::factory()->for($project, 'case')->create();

    $this->actingAs(staffMember(), 'staff')
        ->patch("/frageboegen/{$instance->public_id}", [
            'name' => 'Ablauf',
            'fields' => [
                ['label' => 'Ablaufplan', 'type' => 'file', 'required' => true, 'options' => ['formats' => ['pdf', 'jpg'], 'maxSize' => 10, 'multiple' => true]],
                ['label' => 'Trauzeugen', 'type' => 'select', 'required' => false, 'options' => ['Beide', 'Keine']],
            ],
        ])
        ->assertRedirect();

    expect($instance->fields()->get()->pluck('options')->all())
        ->toBe([['maxSize' => 10, 'multiple' => true, 'formats' => ['pdf', 'jpg']], ['Beide', 'Keine']]);
});

it('rejects a file field configured with a format the app does not accept at all', function () {
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();

    $this->actingAs(staffMember(), 'staff')
        ->patch("/frageboegen/{$instance->public_id}", [
            'name' => 'Ablauf',
            'fields' => [
                ['label' => 'Ablaufplan', 'type' => 'file', 'required' => true, 'options' => ['formats' => ['exe'], 'maxSize' => 10, 'multiple' => false]],
            ],
        ])
        ->assertSessionHasErrors('fields.0.options.formats.0');
});

it('hands the studio back a file it stored', function () {
    $project = ClientCase::factory()->create();
    $instance = FormInstance::factory()->for($project, 'case')->create();
    $field = FormInstanceField::factory()->for($instance)->create(['type' => FormFieldType::File]);

    Storage::fake('documents');
    $file = $field->attachFile(UploadedFile::fake()->create('ablauf.pdf', 12, 'application/pdf'), null);

    $this->actingAs(User::factory()->create(), 'staff')
        ->get("/fragebogen-dateien/{$file->public_id}")
        ->assertOk()
        ->assertDownload('ablauf.pdf');
});

// Der Schirm zeigt den Fehler jetzt an; vorher sah das Speichern aus, als
// täte es nichts, wenn eine frisch angelegte Frage noch keinen Titel trug.
it('refuses a question without a title and names the field', function () {
    $project = ClientCase::factory()->create();
    $instance = FormInstance::factory()->for($project, 'case')->create();

    $this->actingAs(User::factory()->create(), 'staff')
        ->from("/auftraege/{$project->public_id}/frageboegen")
        ->patch("/frageboegen/{$instance->public_id}", [
            'name' => 'Ablauf',
            'fields' => [['label' => '', 'type' => 'text', 'required' => false, 'options' => null]],
        ])
        ->assertSessionHasErrors('fields.0.label');
});

it('closes and reopens a questionnaire and audit-logs both', function () {
    $instance = FormInstance::factory()->for(ClientCase::factory()->create(), 'case')->create();

    $this->actingAs(staffMember(), 'staff')
        ->post("/frageboegen/{$instance->public_id}/abschliessen", ['closed' => true])
        ->assertRedirect();

    expect($instance->fresh()->isClosed())->toBeTrue()
        ->and(AuditLog::where('event', 'form_instance.closed')->count())->toBe(1);

    $this->post("/frageboegen/{$instance->public_id}/abschliessen", ['closed' => false]);

    expect($instance->fresh()->closed_at)->toBeNull()
        ->and(AuditLog::where('event', 'form_instance.reopened')->count())->toBe(1);
});

it('files a form answer file in the documents area', function () {
    Storage::fake('media');
    Storage::fake('documents');

    $file = fileField()->attachFile(UploadedFile::fake()->create('ablauf.pdf', 10, 'application/pdf'));

    Storage::disk('documents')->assertExists($file->path);
    Storage::disk('media')->assertMissing($file->path);
});

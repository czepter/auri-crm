<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\FormFieldType;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(fn () => useSurface(Surface::PORTAL));

/** @return array{0: FormInstance, 1: Contact, 2: ClientCase} */
function sharedQuestionnaire(bool $shared = true): array
{
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);

    $instance = FormInstance::factory()->for($project, 'case')->create(['name' => 'Vor der Hochzeit']);
    FormInstanceField::factory()->for($instance)->create([
        'label' => 'Erster Tanz', 'type' => FormFieldType::ShortText, 'required' => true, 'sort_order' => 0,
    ]);
    FormInstanceField::factory()->for($instance)->create([
        'label' => 'Wünsche', 'type' => FormFieldType::Text, 'required' => false, 'sort_order' => 1,
    ]);

    if ($shared) {
        $instance->forceFill(['shared_at' => now()])->save();
    }

    return [$instance->fresh(), $contact, $project];
}

// A studio's internal checklist lives on the same table.
it('404s a questionnaire the studio has not shared', function () {
    [$instance, $contact, $project] = sharedQuestionnaire(shared: false);

    test()->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/fragebogen/{$instance->public_id}")
        ->assertNotFound();
});

it('404s a questionnaire on somebody else\'s booking', function () {
    [$instance, , $project] = sharedQuestionnaire();

    test()->actingAs(Contact::factory()->create(), 'portal')
        ->get("/projekte/{$project->public_id}/fragebogen/{$instance->public_id}")
        ->assertNotFound();
});

it('shows a closed questionnaire but takes no more answers', function () {
    [$instance, $contact, $project] = sharedQuestionnaire();
    $field = $instance->fields->first();
    $field->answer('Perfect von Ed Sheeran');
    $instance->forceFill(['closed_at' => now()])->save();
    $url = "/projekte/{$project->public_id}/fragebogen/{$instance->public_id}";

    $props = test()->actingAs($contact, 'portal')->get($url)->assertOk()->viewData('page')['props'];
    expect($props['questionnaire']['closed'])->toBeTrue();

    test()->patch($url, ['answers' => [$field->public_id => 'Doch etwas anderes']])->assertForbidden();

    expect($field->fresh()->currentAnswer->value)->toBe('Perfect von Ed Sheeran');
});

// --- "Datei" fields: the client attaches, and may take back ------------

/** @return array{0: FormInstance, 1: Contact, 2: FormInstanceField} */
function questionnaireWithFileField(array $options = ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false], bool $required = false): array
{
    [$instance, $contact] = sharedQuestionnaire();
    $field = FormInstanceField::factory()->for($instance)->create([
        'label' => 'Ablaufplan eurer Planerin',
        'type' => FormFieldType::File,
        'required' => $required,
        'options' => $options,
        'sort_order' => 2,
    ]);

    return [$instance->fresh(), $contact, $field];
}

it('rejects a file whose format the field never allowed', function () {
    Storage::fake('documents');
    [$instance, $contact, $field] = questionnaireWithFileField();

    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$instance->case->public_id}/fragebogen/{$instance->public_id}/datei", [
            'field' => $field->public_id,
            'file' => UploadedFile::fake()->create('urlaub.png', 20, 'image/png'),
        ])
        ->assertSessionHasErrors('file');

    expect($field->files()->count())->toBe(0)
        ->and(Storage::disk('documents')->allFiles())->toBeEmpty();
});

it('takes a Pages document but no other zip', function () {
    Storage::fake('documents');
    [$instance, $contact, $field] = questionnaireWithFileField(['formats' => ['pdf', 'pages'], 'maxSize' => 5, 'multiple' => true]);
    $url = "/projekte/{$instance->case->public_id}/fragebogen/{$instance->public_id}/datei";

    $this->actingAs($contact, 'portal')
        ->post($url, ['field' => $field->public_id, 'file' => UploadedFile::fake()->create('ablauf.pages', 20, 'application/zip')])
        ->assertSessionHasNoErrors();

    $this->actingAs($contact, 'portal')
        ->post($url, ['field' => $field->public_id, 'file' => UploadedFile::fake()->create('ablauf.zip', 20, 'application/zip')])
        ->assertSessionHasErrors('file');

    expect($field->files()->pluck('name')->all())->toBe(['ablauf.pages']);
});

it('404s on a file field belonging to somebody else\'s questionnaire', function () {
    Storage::fake('documents');
    [$instance, $contact] = questionnaireWithFileField();
    [, , $foreignField] = questionnaireWithFileField();

    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$instance->case->public_id}/fragebogen/{$instance->public_id}/datei", [
            'field' => $foreignField->public_id,
            'file' => UploadedFile::fake()->create('ablauf.pdf', 20, 'application/pdf'),
        ])
        ->assertNotFound();

    expect($foreignField->files()->count())->toBe(0);
});

it('404s on deleting a file that hangs off another questionnaire', function () {
    Storage::fake('documents');
    [$instance, $contact] = questionnaireWithFileField();
    [, , $foreignField] = questionnaireWithFileField();
    $foreign = $foreignField->attachFile(UploadedFile::fake()->create('fremd.pdf', 20, 'application/pdf'));

    $this->actingAs($contact, 'portal')
        ->delete("/projekte/{$instance->case->public_id}/fragebogen/{$instance->public_id}/datei/{$foreign->public_id}")
        ->assertNotFound();

    expect($foreignField->files()->count())->toBe(1);
});

it('404s the link of a questionnaire the studio has not shared', function () {
    [$instance] = sharedQuestionnaire(shared: false);

    test()->get("/fragebogen/{$instance->share_token}")->assertNotFound();
});

it('takes no answers through the link of a closed questionnaire', function () {
    [$instance] = sharedQuestionnaire();
    $instance->forceFill(['closed_at' => now()])->save();

    test()->patch("/fragebogen/{$instance->share_token}", ['answers' => []])->assertForbidden();
});

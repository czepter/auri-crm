<?php

use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Actions\SyncFormInstanceFields;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Enums\FormFieldType;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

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

/** @return array{0: string, 1: ?Contact} */
function questionnaireChannel(string $channel, FormInstance $instance, Contact $contact): array
{
    if ($channel === 'shared') {
        return ["/fragebogen/{$instance->share_token}", null];
    }

    if ($channel === 'linked') {
        $issued = app(IssueClientDeepLink::class)($contact, $instance->case, DeepLinkTarget::Questionnaire, $instance->public_id);
        test()->withHeader('X-Inertia', 'true')->post('/link', ['token' => substr(strstr($issued->url, '#'), 1)])->assertStatus(409);
        test()->flushHeaders();
        $link = ClientDeepLink::query()->where('target', DeepLinkTarget::Questionnaire)->latest('id')->firstOrFail();

        return ["/link/{$link->public_id}/fragebogen", null];
    }

    return ["/projekte/{$instance->case->public_id}/fragebogen/{$instance->public_id}", $contact];
}

it('refuses submitting answers when studio changed or removed questions', function (string $channel) {
    [$instance, $contact] = sharedQuestionnaire();
    [$first, $second] = $instance->fields->all();
    [$url, $portalUser] = questionnaireChannel($channel, $instance, $contact);

    $client = $portalUser ? $this->actingAs($portalUser, 'portal') : $this;
    $page = $client->get($url)->assertOk()->viewData('page')['props'];
    $staleRevision = $page['questionnaire']['revision'] ?? null;

    expect($staleRevision)->toBeString();

    // Studio removes the optional question while the client is filling out the form.
    app(SyncFormInstanceFields::class)($instance->fresh(), [[
        'id' => $first->public_id,
        'label' => $first->label,
        'type' => $first->type->value,
        'required' => $first->required,
        'help' => $first->help,
        'options' => $first->options,
    ]], $instance->fresh()->revision(), $instance->name);

    $client->patch($url, [
        'revision' => $staleRevision,
        'answers' => [
            $first->public_id => 'Walzer',
            $second->public_id => 'Sonnenuntergang',
        ],
    ])->assertSessionHasErrors('revision');

    expect($instance->fresh()->submitted_at)->toBeNull()
        ->and($first->fresh()->currentAnswer)->toBeNull();
})->with(['portal', 'shared', 'linked']);

it('does not silently drop answers for removed or retyped fields even without revision', function (string $channel) {
    [$instance, $contact] = sharedQuestionnaire();
    [$first, $second] = $instance->fields->all();
    [$url, $portalUser] = questionnaireChannel($channel, $instance, $contact);

    // Studio removes $second and changes a third field to file, and adds a pre-answered field.
    $retyped = FormInstanceField::factory()->for($instance)->create([
        'label' => 'Notiz', 'type' => FormFieldType::ShortText, 'required' => false, 'sort_order' => 2,
    ]);
    $studioAdded = FormInstanceField::factory()->for($instance)->create([
        'label' => 'Studio-Notiz', 'type' => FormFieldType::ShortText, 'required' => false, 'sort_order' => 3,
    ]);
    $studioAdded->answer('Bereits vom Studio eingetragen');

    app(SyncFormInstanceFields::class)($instance->fresh(), [
        ['id' => $first->public_id, 'label' => $first->label, 'type' => $first->type->value, 'required' => true, 'options' => null],
        ['id' => $retyped->public_id, 'label' => $retyped->label, 'type' => FormFieldType::File->value, 'required' => false, 'options' => ['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false]],
        ['id' => $studioAdded->public_id, 'label' => $studioAdded->label, 'type' => $studioAdded->type->value, 'required' => false, 'options' => null],
    ], $instance->fresh()->revision(), $instance->name);

    $client = $portalUser ? $this->actingAs($portalUser, 'portal') : $this;

    // Submitting a value for the removed field must fail loudly instead of silently dropping it.
    $client->patch($url, [
        'answers' => [$first->public_id => 'Walzer', $second->public_id => 'Nicht verlieren'],
    ])->assertSessionHasErrors('revision');

    // Submitting text for a field studio changed to file must also fail loudly.
    $client->patch($url, [
        'answers' => [$first->public_id => 'Walzer', $retyped->public_id => 'Auch nicht verlieren'],
    ])->assertSessionHasErrors('revision');

    // Submitting only the known fields must never wipe a studio-added field's existing answer.
    $client->patch($url, [
        'answers' => [$first->public_id => 'Walzer'],
    ])->assertSessionHasNoErrors();

    expect($studioAdded->fresh()->currentAnswer?->value)->toBe('Bereits vom Studio eingetragen')
        ->and($first->fresh()->currentAnswer?->value)->toBe('Walzer');
})->with(['portal', 'shared', 'linked']);

it('refuses file upload when studio changed or removed the question and keeps storage clean', function (string $channel) {
    Storage::fake('documents');
    [$instance, $contact, $fileField] = questionnaireWithFileField();
    $first = $instance->fields->first();
    [$url, $portalUser] = questionnaireChannel($channel, $instance, $contact);

    $client = $portalUser ? $this->actingAs($portalUser, 'portal') : $this;
    $page = $client->get($url)->assertOk()->viewData('page')['props'];
    $staleRevision = $page['questionnaire']['revision'] ?? null;

    expect($staleRevision)->toBeString();

    // Studio removes the unanswered file field while client is uploading.
    app(SyncFormInstanceFields::class)($instance->fresh(), [[
        'id' => $first->public_id,
        'label' => $first->label,
        'type' => $first->type->value,
        'required' => $first->required,
        'options' => $first->options,
    ]], $instance->fresh()->revision(), $instance->name);

    $client->post("{$url}/datei", [
        'field' => $fileField->public_id,
        'revision' => $staleRevision,
        'file' => UploadedFile::fake()->create('ablauf.pdf', 10, 'application/pdf'),
    ])->assertSessionHasErrors('revision');

    expect(Storage::disk('documents')->allFiles())->toBeEmpty();
})->with(['portal', 'shared', 'linked']);

it('rejects in-flight attachFile cleanly when studio removed or retyped the file field', function (string $mutation) {
    Storage::fake('documents');
    [$instance, $contact, $fileField] = questionnaireWithFileField();
    $first = $instance->fields->first();

    // Stale model reference captured before Studio edits the field.
    $staleField = FormInstanceField::findOrFail($fileField->id);

    $rows = match ($mutation) {
        'removed' => [[
            'id' => $first->public_id,
            'label' => $first->label,
            'type' => $first->type->value,
            'required' => $first->required,
            'options' => $first->options,
        ]],
        'retyped' => [
            ['id' => $first->public_id, 'label' => $first->label, 'type' => $first->type->value, 'required' => $first->required, 'options' => $first->options],
            ['id' => $fileField->public_id, 'label' => $fileField->label, 'type' => FormFieldType::ShortText->value, 'required' => false, 'options' => null],
        ],
    };

    app(SyncFormInstanceFields::class)($instance->fresh(), $rows, $instance->fresh()->revision(), $instance->name);

    expect(fn () => $staleField->attachFile(
        UploadedFile::fake()->create('plan.pdf', 10, 'application/pdf'),
        $contact,
    ))->toThrow(ValidationException::class);

    expect(Storage::disk('documents')->allFiles())->toBeEmpty()
        ->and($fileField->files()->count())->toBe(0);
})->with(['removed', 'retyped']);

it('warns the second tab instead of silently overwriting the same text question', function (string $channel) {
    [$instance, $contact] = sharedQuestionnaire();
    [$first, $second] = $instance->fields->all();
    [$url, $portalUser] = questionnaireChannel($channel, $instance, $contact);

    $client = $portalUser ? $this->actingAs($portalUser, 'portal') : $this;
    $initialRevision = $client->get($url)->assertOk()->viewData('page')['props']['questionnaire']['revision'];

    // Tab 1 answers Q1 and saves.
    $client->patch($url, [
        'revision' => $initialRevision,
        'answers' => [$first->public_id => 'Walzer'],
    ])->assertSessionHasNoErrors();

    // Tab 2 still holds initialRevision and answers the same Q1.
    $client->patch($url, [
        'revision' => $initialRevision,
        'answers' => [$first->public_id => 'Tango'],
    ])->assertSessionHasErrors(["answers.{$first->public_id}", 'revision']);

    expect($first->fresh()->currentAnswer?->value)->toBe('Walzer')
        ->and($first->answers()->count())->toBe(1);

    // Tab 2 answering a DIFFERENT question (Q2) with initialRevision succeeds without overwriting Q1.
    $client->patch($url, [
        'revision' => $initialRevision,
        'answers' => [$second->public_id => 'Jazz'],
    ])->assertSessionHasNoErrors();

    expect($first->fresh()->currentAnswer?->value)->toBe('Walzer')
        ->and($second->fresh()->currentAnswer?->value)->toBe('Jazz');
})->with(['portal', 'shared', 'linked']);

it('warns the second tab instead of silently overwriting a single-file upload', function (string $channel) {
    Storage::fake('documents');
    [$instance, $contact, $fileField] = questionnaireWithFileField(['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => false]);
    [$url, $portalUser] = questionnaireChannel($channel, $instance, $contact);

    $client = $portalUser ? $this->actingAs($portalUser, 'portal') : $this;
    $initialRevision = $client->get($url)->assertOk()->viewData('page')['props']['questionnaire']['revision'];

    $client->post("{$url}/datei", [
        'field' => $fileField->public_id,
        'revision' => $initialRevision,
        'file' => UploadedFile::fake()->create('eins.pdf', 10, 'application/pdf'),
    ])->assertSessionHasNoErrors();

    $client->post("{$url}/datei", [
        'field' => $fileField->public_id,
        'revision' => $initialRevision,
        'file' => UploadedFile::fake()->create('zwei.pdf', 10, 'application/pdf'),
    ])->assertSessionHasErrors(["answers.{$fileField->public_id}", 'revision']);

    expect($fileField->files()->pluck('name')->all())->toBe(['eins.pdf'])
        ->and(Storage::disk('documents')->allFiles())->toHaveCount(1);
})->with(['portal', 'shared', 'linked']);

it('allows two tabs to upload files to a multi-file question without conflict', function () {
    Storage::fake('documents');
    [$instance, $contact, $fileField] = questionnaireWithFileField(['formats' => ['pdf'], 'maxSize' => 5, 'multiple' => true]);
    $url = "/projekte/{$instance->case->public_id}/fragebogen/{$instance->public_id}";
    $initialRevision = $this->actingAs($contact, 'portal')->get($url)->assertOk()->viewData('page')['props']['questionnaire']['revision'];

    $this->actingAs($contact, 'portal')->post("{$url}/datei", [
        'field' => $fileField->public_id,
        'revision' => $initialRevision,
        'file' => UploadedFile::fake()->create('eins.pdf', 10, 'application/pdf'),
    ])->assertSessionHasNoErrors();

    $this->actingAs($contact, 'portal')->post("{$url}/datei", [
        'field' => $fileField->public_id,
        'revision' => $initialRevision,
        'file' => UploadedFile::fake()->create('zwei.pdf', 10, 'application/pdf'),
    ])->assertSessionHasNoErrors();

    expect($fileField->files()->pluck('name')->all())->toBe(['eins.pdf', 'zwei.pdf']);
});

it('allows clearing a group_photos field with empty JSON while rejecting plain text after type change', function (string $channel) {
    [$instance, $contact] = sharedQuestionnaire();
    $instance->fields->first()->answer('Walzer');
    $groupField = FormInstanceField::factory()->for($instance)->create([
        'label' => 'Gruppenfotos',
        'type' => FormFieldType::GroupPhotos,
        'required' => false,
        'options' => ['suggestions' => ['Familie'], 'minutesPerGroup' => 2],
        'sort_order' => 2,
    ]);
    $groupField->answer(json_encode(['people' => ['Oma'], 'groups' => [['name' => 'Familie', 'members' => ['Oma']]]]));

    [$url, $portalUser] = questionnaireChannel($channel, $instance->fresh(), $contact);
    $client = $portalUser ? $this->actingAs($portalUser, 'portal') : $this;
    $revision = $client->get($url)->assertOk()->viewData('page')['props']['questionnaire']['revision'];

    // Clearing the group_photos field with empty JSON payload must succeed and store null.
    $client->patch($url, [
        'revision' => $revision,
        'answers' => [$groupField->public_id => '{"people":[],"groups":[]}'],
    ])->assertSessionHasNoErrors();

    expect($groupField->fresh()->currentAnswer?->value)->toBeNull();

    // Non-JSON plain text (e.g. after retyping a text field to group_photos) must still be rejected.
    $freshRevision = $instance->fresh()->revision();
    $client->patch($url, [
        'revision' => $freshRevision,
        'answers' => [$groupField->public_id => 'Nur normaler Text'],
    ])->assertSessionHasErrors('revision');
})->with(['portal', 'shared', 'linked']);

it('refuses removing a file when studio changed questions since revision was read', function (string $channel) {
    Storage::fake('documents');
    [$instance, $contact, $fileField] = questionnaireWithFileField();
    $file = $fileField->attachFile(UploadedFile::fake()->create('plan.pdf', 10, 'application/pdf'), $contact);
    [$url, $portalUser] = questionnaireChannel($channel, $instance->fresh(), $contact);

    $client = $portalUser ? $this->actingAs($portalUser, 'portal') : $this;
    $staleRevision = $client->get($url)->assertOk()->viewData('page')['props']['questionnaire']['revision'];

    // Studio renames the questionnaire while client still has the old page open.
    $rows = $instance->fresh()->fields->map(fn (FormInstanceField $f) => [
        'id' => $f->public_id,
        'label' => $f->label,
        'type' => $f->type->value,
        'required' => $f->required,
        'help' => $f->help,
        'options' => $f->options,
    ])->all();
    app(SyncFormInstanceFields::class)($instance->fresh(), $rows, $staleRevision, 'Umbenannt');

    $client->delete("{$url}/datei/{$file->public_id}", [
        'revision' => $staleRevision,
    ])->assertSessionHasErrors('revision');

    expect($fileField->files()->count())->toBe(1)
        ->and(Storage::disk('documents')->exists($file->path))->toBeTrue();
})->with(['portal', 'shared', 'linked']);

it('never leaks internal integer file ids in the questionnaire revision token', function () {
    Storage::fake('documents');
    [$instance, $contact, $fileField] = questionnaireWithFileField();
    $file = $fileField->attachFile(UploadedFile::fake()->create('plan.pdf', 10, 'application/pdf'), $contact);

    $revision = $this->get("/fragebogen/{$instance->share_token}")
        ->assertOk()
        ->viewData('page')['props']['questionnaire']['revision'];

    [, $stamps] = FormInstance::parseRevision($revision);
    $fileMarker = $stamps[$fileField->public_id][1] ?? null;

    expect($fileMarker)->toBe($file->public_id)
        ->and($fileMarker)->not->toBe($file->id)
        ->and(is_int($fileMarker))->toBeFalse();
});

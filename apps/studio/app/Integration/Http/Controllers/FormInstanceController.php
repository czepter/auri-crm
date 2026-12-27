<?php

namespace App\Integration\Http\Controllers;

use App\Crm\Actions\SeedFormInstanceFromTemplate;
use App\Crm\Actions\SyncFormInstanceFields;
use App\Crm\Data\FormInstanceData;
use App\Crm\Enums\FormFieldType;
use App\Crm\Models\ClientCase;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Crm\Models\FormTemplate;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Mirrors App\Crm\Http\Controllers\FormInstanceController's store, update,
 * share and answer — the same SeedFormInstanceFromTemplate, the same
 * SyncFormInstanceFields on update. No upload() here: a "Datei" field's answer
 * stays out of scope. Only legacy documents take bytes on this surface, see
 * LegacyDocumentController.
 */
class FormInstanceController extends Controller
{
    public function index(ClientCase $case): JsonResponse
    {
        $instances = $case->formInstances()->with('fields.currentAnswer')->get();

        return response()->json(['data' => $instances->map(FormInstanceData::fromModel(...))->all()]);
    }

    public function store(Request $request, ClientCase $case, SeedFormInstanceFromTemplate $seed): JsonResponse
    {
        $validated = $request->validate([
            'template' => ['nullable', 'string', Rule::exists('form_templates', 'public_id')->where('is_active', true)],
        ]);

        $template = ! empty($validated['template'])
            ? FormTemplate::active()->where('public_id', $validated['template'])->firstOrFail()
            : null;

        $instance = $case->formInstances()->create([
            'name' => $template?->name ?? 'Neuer Fragebogen',
            'source_template_name' => $template?->name,
        ]);

        if ($template) {
            $seed($instance, $template);
        }

        return response()->json(['data' => FormInstanceData::fromModel($instance->load('fields.currentAnswer'))], 201);
    }

    public function update(Request $request, FormInstance $formInstance, SyncFormInstanceFields $sync): JsonResponse
    {
        $validated = $request->validate([
            'revision' => ['nullable', 'string'],
            'name' => ['required', 'string', 'max:255'],
            'fields' => ['present', 'array'],
            'fields.*.id' => ['nullable', 'string', 'distinct:strict'],
            'fields.*.label' => ['required', 'string', 'max:255'],
            'fields.*.type' => ['required', Rule::enum(FormFieldType::class)],
            'fields.*.required' => ['required', 'boolean'],
            'fields.*.help' => ['nullable', 'string', 'max:500'],
            ...$this->optionRules($request),
        ]);

        $sync($formInstance, $validated['fields'] ?? [], $validated['revision'] ?? null, $validated['name'], protectAllAnswered: true);

        return response()->json(['data' => FormInstanceData::fromModel($formInstance->fresh(['fields.currentAnswer', 'fields.files']))]);
    }

    public function share(Request $request, FormInstance $formInstance): JsonResponse
    {
        $shared = $request->validate(['shared' => ['required', 'boolean']])['shared'];

        $formInstance->forceFill(['shared_at' => $shared ? now() : null])->save();

        return response()->json(['data' => FormInstanceData::fromModel($formInstance->load('fields.currentAnswer'))]);
    }

    public function close(Request $request, FormInstance $formInstance): JsonResponse
    {
        $closed = $request->validate(['closed' => ['required', 'boolean']])['closed'];

        $formInstance->forceFill(['closed_at' => $closed ? now() : null])->save();

        return response()->json(['data' => FormInstanceData::fromModel($formInstance->load('fields.currentAnswer'))]);
    }

    public function answer(Request $request, FormInstanceField $formInstanceField): JsonResponse
    {
        $validated = $request->validate([
            'value' => ['nullable', 'string', 'max:20000'],
            'revision' => ['nullable', 'string'],
        ]);

        $instance = DB::transaction(function () use ($formInstanceField, $validated): FormInstance {
            $locked = FormInstance::query()
                ->whereKey($formInstanceField->form_instance_id)
                ->with(['fields.currentAnswer', 'fields.files'])
                ->lockForUpdate()
                ->firstOrFail();

            $revision = $validated['revision'] ?? null;

            $seen = $revision !== null ? $locked->assertQuestionsRevision($revision) : null;

            $field = $locked->fields->firstWhere('id', $formInstanceField->id);

            if (! $field instanceof FormInstanceField) {
                throw ValidationException::withMessages(['field' => __('validation.form_questions_changed')]);
            }

            if ($field->type !== $formInstanceField->type && in_array($field->type, [FormFieldType::File, FormFieldType::Section], true)) {
                throw ValidationException::withMessages(['field' => __('validation.form_questions_changed')]);
            }

            abort_if($field->type === FormFieldType::File, 422, 'A file field cannot be answered over the api.');
            abort_if($field->type === FormFieldType::Section, 422, 'A section has no answer.');

            if ($seen !== null) {
                $locked->assertAnswersUnchanged(collect([$field]), $seen);
            }

            $raw = $validated['value'] ?? null;

            if ($field->type === FormFieldType::GroupPhotos && ! FormInstanceField::isValidGroupPhotosPayload($raw)) {
                $message = $field->type !== $formInstanceField->type
                    ? __('validation.form_questions_changed')
                    : __('validation.form_group_photos_invalid');

                throw ValidationException::withMessages(['value' => $message]);
            }

            $value = $field->type === FormFieldType::GroupPhotos
                ? FormInstanceField::normaliseGroupPhotos($raw)
                : $raw;

            $field->answer($value);

            return $locked->fresh(['fields.currentAnswer', 'fields.files']);
        });

        return response()->json(['data' => FormInstanceData::fromModel($instance)]);
    }

    /** Same shape App\Crm\Http\Controllers\FormInstanceController::optionRules() validates with. */
    private function optionRules(Request $request): array
    {
        $fields = (array) $request->input('fields', []);

        return collect(array_keys($fields))
            ->mapWithKeys(function (int|string $index) use ($request) {
                $type = $request->input("fields.{$index}.type");

                return (FormFieldType::tryFrom(is_string($type) ? $type : '') ?? FormFieldType::Text)
                    ->optionRules("fields.{$index}");
            })
            ->all();
    }
}

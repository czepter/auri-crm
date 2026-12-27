<?php

namespace App\Crm\Actions;

use App\Crm\Enums\FormFieldType;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * A row matched by public id is updated in place, so the answers and files
 * hanging off it survive a save; its type may change only while it is
 * unanswered. A row without a match is a new question, and an existing field
 * no row matched is removed with its answers and file bytes.
 */
class SyncFormInstanceFields
{
    /** @param  list<array<string, mixed>>  $fields */
    public function __invoke(
        FormInstance $instance,
        array $fields,
        ?string $revision = null,
        ?string $name = null,
        bool $protectAllAnswered = false,
    ): void {
        $paths = [];

        DB::transaction(function () use ($instance, $fields, $revision, $name, $protectAllAnswered, &$paths) {
            $locked = FormInstance::query()->lockForUpdate()->findOrFail($instance->id);
            $existing = $locked->fields()->get()->keyBy('public_id');
            // sortKeys because validated() hands the rows back in rule order, not
            // in list order, once a row carries its own type-dependent options rules.
            $ordered = collect($fields)->sortKeys()->values();
            $this->assertUniqueIds($ordered);
            $keptIds = $ordered
                ->map(fn (array $row) => $existing->get($row['id'] ?? '')?->id)
                ->filter()
                ->all();
            $removed = $existing->reject(fn (FormInstanceField $field) => in_array($field->id, $keptIds, true));

            if ($revision !== null) {
                $this->assertRevision($locked, $existing->values(), $removed->values(), $revision, $protectAllAnswered);
            } else {
                $this->assertRemovedUnanswered($removed->values());
            }

            // Part of the revision, so written before the lock lets go.
            if ($name !== null) {
                $locked->update(['name' => $name]);
            }

            foreach ($ordered as $index => $row) {
                $attributes = [
                    'label' => $row['label'],
                    'type' => $row['type'],
                    'required' => $row['required'],
                    'help' => filled($row['help'] ?? null) ? trim($row['help']) : null,
                    'options' => $row['options'] ?? null,
                    'sort_order' => $index,
                ];

                $field = $existing->get($row['id'] ?? '');

                if ($field instanceof FormInstanceField) {
                    if ($field->type->value !== $row['type'] && ($field->answers()->exists() || $field->files()->exists())) {
                        throw ValidationException::withMessages(["fields.{$index}.type" => __('validation.form_field_type_locked')]);
                    }

                    // API/MCP callers omit options on file/group_photos fields; keep the Studio config.
                    if ($field->type->value === $row['type']
                        && in_array($field->type, [FormFieldType::File, FormFieldType::GroupPhotos], true)
                        && ($row['options'] ?? null) === null) {
                        unset($attributes['options']);
                    }

                    $field->update($attributes);
                } else {
                    $locked->fields()->create($attributes);
                }
            }

            $paths = $removed->flatMap(fn (FormInstanceField $field) => $field->files()->pluck('path'))->all();
            $locked->fields()->whereIn('id', $removed->pluck('id'))->delete();
        });

        Storage::disk('documents')->delete($paths);
    }

    /** @param  Collection<int, array<string, mixed>>  $ordered */
    private function assertUniqueIds(Collection $ordered): void
    {
        $seen = [];
        $errors = [];

        foreach ($ordered as $index => $row) {
            $id = $row['id'] ?? null;

            if (! is_string($id) || $id === '') {
                continue;
            }

            if (isset($seen[$id])) {
                $first = $seen[$id];
                $errors["fields.{$first}.id"] = __('validation.distinct', ['attribute' => "fields.{$first}.id"]);
                $errors["fields.{$index}.id"] = __('validation.distinct', ['attribute' => "fields.{$index}.id"]);
            } else {
                $seen[$id] = $index;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  Collection<int, FormInstanceField>  $existing
     * @param  Collection<int, FormInstanceField>  $removed
     */
    private function assertRevision(
        FormInstance $locked,
        Collection $existing,
        Collection $removed,
        string $revision,
        bool $protectAllAnswered = false,
    ): void {
        $parsed = FormInstance::parseRevision($revision);

        if ($parsed === null || $parsed[0] !== FormInstance::questionsRevision($locked->name, $existing)) {
            throw ValidationException::withMessages(['revision' => __('validation.form_instance_changed')]);
        }

        if ($protectAllAnswered) {
            $this->assertRemovedUnanswered($removed);

            return;
        }

        $this->assertRemovedUnanswered($removed, $parsed[1], 'revision', 'validation.form_field_answered_since_open');
    }

    /**
     * @param  Collection<int, FormInstanceField>  $removed
     * @param  array<string, mixed>  $seen
     */
    private function assertRemovedUnanswered(
        Collection $removed,
        array $seen = [],
        string $key = 'fields',
        string $message = 'validation.form_field_answered_protected',
    ): void {
        if ($removed->isEmpty()) {
            return;
        }

        $current = FormInstance::answerStamps($removed);

        foreach ($removed as $field) {
            [$currentVersion, $currentFileId] = $current[$field->public_id] ?? [0, null];
            $seenStamp = $seen[$field->public_id] ?? [0, null];
            $seenVersion = is_array($seenStamp) && is_int($seenStamp[0] ?? null) ? $seenStamp[0] : 0;
            $seenFileId = is_array($seenStamp) && is_string($seenStamp[1] ?? null) ? $seenStamp[1] : null;

            if ($currentVersion > $seenVersion || ($currentFileId !== null && $currentFileId !== $seenFileId)) {
                throw ValidationException::withMessages([$key => __($message)]);
            }
        }
    }
}

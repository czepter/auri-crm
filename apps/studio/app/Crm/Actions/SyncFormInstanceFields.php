<?php

namespace App\Crm\Actions;

use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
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
    public function __invoke(FormInstance $instance, array $fields, ?string $revision = null, ?string $name = null): void
    {
        $paths = [];

        DB::transaction(function () use ($instance, $fields, $revision, $name, &$paths) {
            $locked = FormInstance::query()->lockForUpdate()->findOrFail($instance->id);

            if ($revision !== null && $locked->revision() !== $revision) {
                throw ValidationException::withMessages(['revision' => __('validation.form_instance_changed')]);
            }

            // Part of the revision, so written before the lock lets go.
            if ($name !== null) {
                $instance->update(['name' => $name]);
            }

            $existing = $instance->fields()->get()->keyBy('public_id');
            $kept = [];

            // sortKeys because validated() hands the rows back in rule order, not
            // in list order, once a row carries its own type-dependent options rules.
            foreach (collect($fields)->sortKeys()->values() as $index => $row) {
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

                    $field->update($attributes);
                    $kept[] = $field->id;
                } else {
                    $instance->fields()->create($attributes);
                }
            }

            $removed = $existing->reject(fn (FormInstanceField $field) => in_array($field->id, $kept, true));
            $paths = $removed->flatMap(fn (FormInstanceField $field) => $field->files()->pluck('path'))->all();
            $instance->fields()->whereIn('id', $removed->pluck('id'))->delete();
        });

        Storage::disk('documents')->delete($paths);
    }
}

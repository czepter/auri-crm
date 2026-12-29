<?php

namespace App\Crm\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Crm\Enums\FormFieldType;
use App\Documents\Models\DocumentView;
use Database\Factories\Crm\FormInstanceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * E-02: a project's own questionnaire. Seeded from a FormTemplate
 * (App\Crm\Actions\SeedFormInstanceFromTemplate, reading
 * FormTemplate::copyFields()) or started blank, then personalised freely.
 *
 * Holds no form_template_id and its fields carry no form_field_id — the same
 * "deep, disconnected copy" shape Package::copyItems() gives a QuoteItem.
 * source_template_name is provenance only, a plain string snapshotted at
 * seed time, never a reference this instance looks back through. That is
 * what the acceptance criterion turns on: editing, renaming or deleting the
 * template afterwards touches nothing already copied out of it.
 */
class FormInstance extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use HasPublicId;

    protected $fillable = ['case_id', 'name', 'source_template_name'];

    protected $hidden = ['share_token'];

    protected static function booted(): void
    {
        static::creating(function (self $instance) {
            $instance->share_token ??= Str::random(40);
        });
    }

    protected function casts(): array
    {
        return ['shared_at' => 'immutable_datetime', 'closed_at' => 'immutable_datetime', 'submitted_at' => 'immutable_datetime'];
    }

    /**
     * P-03 (#222): has the studio put this questionnaire in front of the
     * client? Per questionnaire and not per project — a studio keeps its own
     * checklists on this same table, and those are nobody else's business.
     */
    public function isShared(): bool
    {
        return $this->shared_at !== null;
    }

    /** Shared and finished: the client reads the answers, the studio may still correct them. */
    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    public function scopeShared(Builder $query): void
    {
        $query->whereNotNull('shared_at');
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(ClientCase::class);
    }

    public function fields(): HasMany
    {
        return $this->hasMany(FormInstanceField::class)->orderBy('sort_order');
    }

    public function views(): HasMany
    {
        return $this->hasMany(DocumentView::class);
    }

    /**
     * What the question editor writes plus each field's answer/file watermark.
     * Keeping both halves distinct lets rewording survive a concurrent answer
     * while blocking removal of any field answered since the editor opened.
     */
    public function revision(): string
    {
        $fields = $this->fields;
        $stamps = self::answerStamps($fields);

        return self::questionsRevision($this->name, $fields).'.'.rtrim(strtr(base64_encode((string) json_encode($stamps)), '+/', '-_'), '=');
    }

    /** @param  Collection<int, FormInstanceField>  $fields */
    public static function questionsRevision(string $name, Collection $fields): string
    {
        return sha1((string) json_encode([$name, $fields->map(fn (FormInstanceField $field) => [
            $field->public_id, $field->label, $field->type->value, $field->required, $field->help, $field->options,
        ])->values()->all()]));
    }

    /**
     * @param  Collection<int, FormInstanceField>  $fields
     * @return array<string, array{0: int, 1: ?string}>
     */
    public static function answerStamps(Collection $fields): array
    {
        if ($fields->isEmpty()) {
            return [];
        }

        $ids = $fields->pluck('id');
        $versions = FormAnswer::query()
            ->whereIn('form_instance_field_id', $ids)
            ->selectRaw('form_instance_field_id, max(version) as max_version')
            ->groupBy('form_instance_field_id')
            ->pluck('max_version', 'form_instance_field_id');
        $files = FormInstanceFile::query()
            ->whereIn('form_instance_field_id', $ids)
            ->orderByDesc('id')
            ->get(['form_instance_field_id', 'public_id'])
            ->unique('form_instance_field_id')
            ->pluck('public_id', 'form_instance_field_id');

        $stamps = [];
        foreach ($fields as $field) {
            $version = (int) ($versions[$field->id] ?? 0);
            $filePublicId = $files[$field->id] ?? null;

            if ($version > 0 || $filePublicId !== null) {
                $stamps[$field->public_id] = [$version, $filePublicId];
            }
        }

        return $stamps;
    }

    /** @return ?array{0: string, 1: array<string, mixed>} */
    public static function parseRevision(string $revision): ?array
    {
        $parts = explode('.', $revision, 2);

        if (count($parts) !== 2) {
            return null;
        }

        $decoded = base64_decode(strtr($parts[1], '-_', '+/'), true);

        if ($decoded === false) {
            return null;
        }

        $stamps = json_decode($decoded, true);

        return is_array($stamps) ? [$parts[0], $stamps] : null;
    }

    /**
     * Verifies the question structure has not moved since the caller loaded it,
     * returning the answer watermarks carried in the same revision token.
     *
     * @return array<string, mixed>
     */
    public function assertQuestionsRevision(string $revision): array
    {
        $parsed = self::parseRevision($revision);

        if ($parsed === null || $parsed[0] !== self::questionsRevision($this->name, $this->fields)) {
            throw ValidationException::withMessages(['revision' => __('validation.form_questions_changed')]);
        }

        return $parsed[1];
    }

    /**
     * Rejects writing to any field whose answer version or file stamp moved
     * since the caller loaded the form, so a second tab warns instead of
     * silently overwriting the first.
     *
     * @param  Collection<int, FormInstanceField>  $fields
     * @param  array<string, mixed>  $seen
     */
    public function assertAnswersUnchanged(Collection $fields, array $seen): void
    {
        if ($fields->isEmpty()) {
            return;
        }

        $current = self::answerStamps($fields);
        $conflicts = [];

        foreach ($fields as $field) {
            [$currentVersion, $currentFileId] = $current[$field->public_id] ?? [0, null];
            $seenStamp = $seen[$field->public_id] ?? [0, null];
            $seenVersion = is_array($seenStamp) && is_int($seenStamp[0] ?? null) ? $seenStamp[0] : 0;
            $seenFileId = is_array($seenStamp) && is_string($seenStamp[1] ?? null) ? $seenStamp[1] : null;

            $changed = $field->type === FormFieldType::File
                ? $currentFileId !== $seenFileId
                : $currentVersion !== $seenVersion;

            if ($changed) {
                $conflicts["answers.{$field->public_id}"] = __('validation.form_answer_changed');
            }
        }

        if ($conflicts !== []) {
            $conflicts['revision'] = __('validation.form_answer_changed');

            throw ValidationException::withMessages($conflicts);
        }
    }

    protected static function newFactory(): Factory
    {
        return FormInstanceFactory::new();
    }
}

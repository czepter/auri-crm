<?php

namespace App\Documents\Actions;

use App\Documents\Models\LegacyDocument;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class StoreLegacyDocument
{
    public function __construct(private readonly AttachLegacyDocumentFile $attach) {}

    /** @param  array{type: string, number?: ?string, issued_on: string, amount?: ?int, contact_id?: ?int, case_id?: ?int, note?: ?string}  $attributes */
    public function __invoke(array $attributes, ?UploadedFile $file, ?User $actor = null): LegacyDocument
    {
        return DB::transaction(function () use ($attributes, $file, $actor) {
            $document = LegacyDocument::create([
                ...Arr::only($attributes, ['type', 'number', 'issued_on', 'amount', 'contact_id', 'case_id', 'note']),
                'created_by' => $actor?->id,
            ]);

            if ($file !== null) {
                ($this->attach)($document, $file, $actor, audit: false);
            }

            AuditLogger::record(
                event: 'legacy_document.created',
                actor: $actor,
                context: ['type' => $document->type->value, 'contact' => $document->contact?->public_id],
                subject: $document->public_id,
                projectId: $document->case_id,
            );

            return $document->load(['contact', 'case']);
        });
    }
}

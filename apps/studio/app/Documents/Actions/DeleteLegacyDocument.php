<?php

namespace App\Documents\Actions;

use App\Documents\Models\LegacyDocument;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class DeleteLegacyDocument
{
    public function __invoke(LegacyDocument $document, ?User $actor = null): void
    {
        DB::transaction(function () use ($document, $actor) {
            $document = LegacyDocument::query()->lockForUpdate()->findOrFail($document->id);
            $path = $document->file_path;
            $document->delete();

            if ($path !== null) {
                DB::afterCommit(fn () => Storage::disk('documents')->delete($path));
            }

            AuditLogger::record(
                event: 'legacy_document.deleted',
                actor: $actor,
                context: ['type' => $document->type->value, 'contact' => $document->contact?->public_id],
                subject: $document->public_id,
                projectId: $document->case_id,
            );
        });
    }
}

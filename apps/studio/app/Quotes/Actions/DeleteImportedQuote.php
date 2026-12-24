<?php

namespace App\Quotes\Actions;

use App\Models\User;
use App\Quotes\Models\Quote;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Deletes an imported quote with its items and its file. */
class DeleteImportedQuote
{
    public function __invoke(Quote $quote, ?User $actor = null): void
    {
        DB::transaction(function () use ($quote, $actor) {
            $locked = Quote::query()->lockForUpdate()->findOrFail($quote->id);

            abort_unless($locked->isImported(), 404);

            $context = ['number' => $locked->number, 'sent_on' => $locked->sent_at->utc()->format('Y-m-d'), 'amount' => $locked->gross()];
            $path = $locked->file_path;

            $locked->items()->delete();
            $locked->delete();

            if ($path !== null) {
                DB::afterCommit(fn () => Storage::disk('documents')->delete($path));
            }

            AuditLogger::record(
                event: 'quote.import_deleted',
                actor: $actor,
                context: $context,
                subject: $locked->public_id,
                projectId: $locked->case_id,
            );
        });
    }
}

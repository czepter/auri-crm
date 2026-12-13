<?php

namespace App\Quotes\Actions;

use App\Crm\Models\ClientCase;
use App\Documents\Actions\AttachOriginalFile;
use App\Models\User;
use App\Quotes\Models\Quote;
use App\Quotes\Support\ImportedQuoteNumberTaken;
use App\Quotes\Support\ImportedQuoteWriter;
use App\Quotes\Support\ImportedTotals;
use App\Support\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Replaces everything of an imported quote with what the form or the API
 * sends. Only an import passes; an own quote is a 404.
 */
class UpdateImportedQuote
{
    public function __construct(private readonly AttachOriginalFile $attach) {}

    /** @param  array<string, mixed>  $data  validated request, see QuoteImportController::rules() */
    public function __invoke(Quote $quote, array $data, ClientCase $project, ?UploadedFile $file, ?User $actor = null): Quote
    {
        $resolved = ImportedTotals::resolve($data, $data['number'], __('quotes.importQuickTitle', ['number' => $data['number']]));

        return DB::transaction(function () use ($quote, $data, $project, $file, $actor, $resolved) {
            $locked = Quote::query()->lockForUpdate()->findOrFail($quote->id);

            abort_unless($locked->isImported(), 404);

            $locked->load('items');
            $resolved = ImportedTotals::keepFrozen($data, $resolved, $locked->items, $locked->tax_lines, $locked->gross(), $locked->discount_type, $locked->discount_value);
            $before = ['number' => $locked->number, 'sent_on' => $locked->sent_at->utc()->format('Y-m-d'), 'amount' => $locked->gross(), 'status' => $locked->status->value];

            ImportedQuoteWriter::fill($locked, $data, $resolved, $project);

            try {
                // Own savepoint, see ImportQuote.
                DB::transaction(fn () => $locked->save());
            } catch (UniqueConstraintViolationException) {
                throw new ImportedQuoteNumberTaken(Quote::query()->imported()->where('number', $data['number'])->firstOrFail());
            }

            $locked->items()->delete();
            ImportedQuoteWriter::writeItems($locked, $resolved);

            if ($file !== null) {
                ($this->attach)($locked, $file, replace: true);
            }

            AuditLogger::record(
                event: 'quote.import_updated',
                actor: $actor,
                context: ['from' => $before, 'to' => ['number' => $locked->number, 'sent_on' => $data['sent_on'], 'amount' => $locked->gross(), 'status' => $data['status']]],
                subject: $locked->public_id,
                projectId: $locked->case_id,
            );

            return $locked->refresh();
        });
    }
}

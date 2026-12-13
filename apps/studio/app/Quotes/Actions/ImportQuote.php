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
 * Records a quote a previous system issued. It draws no number, sends nothing
 * and dispatches no event: the row, its items and the original file are
 * written together and that is all.
 *
 * Safe to repeat. The unique index on imported numbers settles a race: the
 * same number, date and total returns the existing quote, anything else is
 * ImportedQuoteNumberTaken.
 */
class ImportQuote
{
    public function __construct(private readonly AttachOriginalFile $attach) {}

    /**
     * The quote is new when `wasRecentlyCreated` says so.
     *
     * @param  array<string, mixed>  $data  validated request, see QuoteImportController::rules()
     */
    public function __invoke(array $data, ClientCase $project, ?UploadedFile $file, ?User $actor = null): Quote
    {
        $resolved = ImportedTotals::resolve($data, $data['number'], __('quotes.importQuickTitle', ['number' => $data['number']]));

        return DB::transaction(function () use ($data, $project, $file, $actor, $resolved) {
            $quote = new Quote;
            ImportedQuoteWriter::fill($quote, $data, $resolved, $project);
            $quote->forceFill(['imported_at' => now()]);

            try {
                // Own savepoint: Postgres refuses every later statement of the outer transaction after a unique violation.
                DB::transaction(fn () => $quote->save());
            } catch (UniqueConstraintViolationException) {
                return $this->repeat($data, $file);
            }

            ImportedQuoteWriter::writeItems($quote, $resolved);

            if ($file !== null) {
                ($this->attach)($quote, $file);
            }

            AuditLogger::record(
                event: 'quote.imported',
                actor: $actor,
                context: ['number' => $quote->number, 'sent_on' => $data['sent_on'], 'amount' => (int) $data['total'], 'status' => $data['status']],
                subject: $quote->public_id,
                projectId: $quote->case_id,
            );

            return $quote->refresh();
        });
    }

    /** @param  array<string, mixed>  $data */
    private function repeat(array $data, ?UploadedFile $file): Quote
    {
        $existing = Quote::query()->imported()->where('number', $data['number'])->firstOrFail();

        if ($existing->sent_at->utc()->format('Y-m-d') !== $data['sent_on'] || $existing->gross() !== (int) $data['total']) {
            throw new ImportedQuoteNumberTaken($existing);
        }

        if ($file !== null && ! $existing->hasFile()) {
            ($this->attach)($existing, $file);
        }

        return $existing;
    }
}

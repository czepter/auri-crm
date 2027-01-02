<?php

namespace App\Quotes\Actions;

use App\Models\StudioSettings;
use App\Models\User;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExtendQuoteValidity
{
    public function __invoke(
        Quote $quote,
        string $validUntil,
        User $actor,
        bool $checkExpected = false,
        ?string $expectedValidUntil = null,
    ): Quote {
        abort_if($quote->isImported(), 404);

        return DB::transaction(function () use ($quote, $validUntil, $actor, $checkExpected, $expectedValidUntil) {
            $locked = Quote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();
            $today = CarbonImmutable::now(StudioSettings::current()->localTimezone())->toDateString();
            $current = $locked->valid_until?->toDateString();

            if ($locked->status !== QuoteStatus::Sent || ($current !== null && $current < $today)) {
                throw ValidationException::withMessages(['valid_until' => __('quotes.notOpen')]);
            }

            if ($checkExpected && $current !== $expectedValidUntil) {
                throw ValidationException::withMessages(['valid_until' => __('quotes.validityChanged')]);
            }

            if ($validUntil < $today || ($current !== null && $validUntil <= $current)) {
                throw ValidationException::withMessages(['valid_until' => __('quotes.validUntilMustBeLater')]);
            }

            $locked->extendingValidity = true;

            try {
                $locked->update(['valid_until' => $validUntil]);
            } finally {
                $locked->extendingValidity = false;
            }

            AuditLogger::record(
                event: 'quote.validity_extended',
                actor: $actor,
                context: [
                    'project' => $locked->case->public_id,
                    'number' => $locked->number,
                    'from' => $current,
                    'to' => $validUntil,
                ],
                subject: $locked->public_id,
                projectId: $locked->case_id,
            );

            return $locked->fresh();
        });
    }
}

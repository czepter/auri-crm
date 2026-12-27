<?php

namespace App\Quotes\Support;

use App\Models\AuditLog;
use App\Quotes\Models\Quote;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What was still in play on a past day, read back from the audit trail.
 *
 * A quote's status only says what it is now. The trail records when it was
 * created, when it was accepted and when a revision replaced it, so the
 * pipeline on any day is the quotes created by then and neither accepted nor
 * superseded by then — the same rule the live pipeline applies to status.
 *
 * Totals are today's: a sent quote cannot change (Quote::booted), and a draft
 * edited since counts at its current sum.
 */
class QuotePipeline
{
    public static function asOf(CarbonInterface $at, Builder $projects): int
    {
        $by = fn (string $event) => AuditLog::query()
            ->where('event', $event)
            ->where('created_at', '<=', $at);

        return (int) Quote::query()
            ->own()
            ->with('items')
            ->whereIn('case_id', $projects)
            ->whereIn('public_id', $by('quote.created')->whereNotNull('subject')->select('subject'))
            // An acceptance taken back since counts as never given.
            ->whereNotIn('public_id', $by('quote.accepted')->whereNotNull('subject')->select('subject')
                ->whereNotExists(fn ($revoked) => $revoked->from('audit_logs as revoked')
                    ->where('revoked.event', 'quote.acceptance_revoked')
                    ->where('revoked.created_at', '<=', $at)
                    ->whereColumn('revoked.subject', 'audit_logs.subject')
                    ->whereColumn('revoked.id', '>', 'audit_logs.id')))
            // NOT IN over a subquery yielding a NULL matches nothing, hence the guard.
            ->whereNotIn('public_id', $by('quote.revised')
                ->whereRaw("(context::jsonb)->>'predecessor' is not null")
                ->select(DB::raw("(context::jsonb)->>'predecessor'")))
            ->get()
            ->sum(fn (Quote $quote) => $quote->gross());
    }
}

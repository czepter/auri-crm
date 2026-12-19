<?php

namespace App\Crm\Actions;

use App\Crm\Enums\LeadOutcome;
use App\Crm\Enums\StageAnchor;
use App\Crm\Enums\StagePipeline;
use App\Crm\Events\LeadLost;
use App\Crm\Events\LeadStageChanged;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Crm\Models\Stage;
use App\Crm\Support\CrmVocabulary;
use App\Crm\Support\StageHistory;
use App\Enums\WorkflowEventType;
use App\Models\User;
use App\Models\WorkflowEvent;
use App\Support\AuditLogger;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of Lead::$stage and of the case's close columns.
 *
 * No transitions table: the ledger is audit_logs, which P1a already made
 * append-only, and stage_entered_at holds the one derived fact the board needs.
 * Guarding here rather than in a controller means the board, the capture form
 * and any future automation all get the same rules.
 */
class AdvanceLeadStage
{
    public function __construct(
        private readonly BookCase $book,
        private readonly UnbookCase $unbook,
        private readonly AdvanceShootStatus $shoots,
        private readonly CrmVocabulary $stages,
    ) {}

    /**
     * The funnel following a quote on its own. Forward only and only for an
     * open lead: a card staff already dragged further, or closed, stays where
     * they put it. A project without a lead has no funnel to move.
     */
    public function reach(?Lead $lead, StageAnchor $anchor, ?User $actor = null, ?CarbonInterface $at = null): void
    {
        $next = $this->stages->anchored(StagePipeline::Lead, $anchor);

        if ($lead === null || $next === null || $lead->isLost() || $next->sort_order <= $lead->stage->sort_order) {
            return;
        }

        $this($lead, $next, $actor, $at);
    }

    /**
     * $enteredAt backdates the move — an inquiry worked by phone last week and
     * entered today. Absent it, a correction restores the moment the lead
     * originally entered the stage it returns to, and a forward move is now.
     */
    public function __invoke(Lead $lead, Stage $next, ?User $actor = null, ?CarbonInterface $enteredAt = null): Lead
    {
        if ($lead->isLost()) {
            throw new DomainException("Lead {$lead->case->public_id} is lost and cannot advance.");
        }

        $from = $lead->stage;
        $backwards = $next->sort_order < $from->sort_order;

        if (! $from->canTransitionTo($next)) {
            throw new DomainException(
                "Illegal lead transition {$from->key} -> {$next->key}."
            );
        }

        // The move onto or off the won stage books or unbooks, so it needs the
        // booking capability — LeadPolicy's manage right alone is the funnel's.
        // A null actor is the api surface's token, checked in its controller.
        $by = $actor ?? auth('staff')->user();

        if ($by !== null && ($from->anchor === StageAnchor::Won || $next->anchor === StageAnchor::Won) && $by->cannot('book', $lead->case)) {
            throw new DomainException("Auftrag {$lead->case->public_id} darf nicht gebucht werden.");
        }

        DB::transaction(function () use ($lead, $from, $next, $backwards, $actor, $enteredAt) {
            // Taking back the won stage takes back the booking with it, or the
            // board and the project list each show what the other one denies.
            // Throws when the booking has a payment plan — see UnbookCase.
            if ($backwards && $from->anchor === StageAnchor::Won) {
                ($this->unbook)($lead->case, $actor ?? auth('staff')->user(), $enteredAt);
            }

            // A correction restores the moment the lead first entered the stage it
            // returns to, read from the append-only trail: the board colours "how
            // long has it sat where it sits", and after a mis-drop is undone it has
            // sat there since it originally arrived, not since the undo.
            // T-20: a lead that moved forward starts the reminder ladder over. The
            // rungs count time in the stage it sits in, and it sits in a new one. A
            // correction that hands back an old timestamp keeps the rungs already
            // climbed, or undoing the mis-drop would re-send every reminder.
            $entered = $enteredAt
                ?? ($backwards ? StageHistory::enteredAt('lead.stage_changed', $lead->case->public_id, $next->key) : null)
                ?? now();

            $lead->forceFill([
                'stage' => $next,
                'stage_entered_at' => $entered,
                ...$backwards ? [] : ['stalled_reminders_sent' => 0, 'stalled_reminded_at' => null],
            ])->save();

            AuditLogger::record(
                event: 'lead.stage_changed',
                actor: $actor ?? auth('staff')->user(),
                context: [
                    'from' => $from->key,
                    'to' => $next->key,
                    'entered_at' => $entered->toIso8601String(),
                    ...$backwards ? ['reverted' => true] : [],
                ],
                subject: $lead->case->public_id,
                projectId: $lead->case_id,
                occurredAt: $enteredAt,
            );

            // "Gebucht" is the booking, not a label for one. Without this the
            // stage and the booking disagree, and the two lists that read them —
            // /anfragen by stage, /projekte by booking — each show the record
            // the other one is missing. Idempotent: BookCase writes nothing
            // on a booked project. Inside the transaction: a booking that
            // throws leaves the stage where it was instead of "Gebucht"
            // without a booking.
            if ($next->anchor === StageAnchor::Won) {
                ($this->book)($lead->case, $actor ?? auth('staff')->user(), at: $entered);
            }
        });

        LeadStageChanged::dispatch($lead, $from, $next);

        return $lead;
    }

    public function markLost(
        Lead $lead,
        string $reason,
        ?User $actor = null,
        LeadOutcome $outcome = LeadOutcome::Lost,
        ?CarbonInterface $lostAt = null,
    ): Lead {
        if ($lead->isLost()) {
            throw new DomainException("Lead {$lead->case->public_id} is already lost.");
        }

        // The stage is deliberately left alone. Which stage a lead died in is
        // the number the funnel is measured on, and overwriting it here would
        // make every lost lead look identical in hindsight.
        $lostAt ??= now();

        DB::transaction(function () use ($lead, $reason, $actor, $outcome, $lostAt) {
            $lead->case->forceFill([
                'closed_at' => $lostAt,
                'close_outcome' => $outcome,
                'close_reason' => $reason,
            ])->save();

            // A lost project shoots nothing, and a date left standing on it still
            // reads as taken in the calendar and the range query.
            $lead->case->shoots()->uncancelled()->get()
                ->each(fn (Shoot $shoot) => $this->shoots->cancel($shoot, $reason, $actor, $lostAt));

            AuditLogger::record(
                event: 'lead.lost',
                actor: $actor ?? auth('staff')->user(),
                context: ['stage' => $lead->stage->key, 'reason' => $reason, 'outcome' => $outcome->value],
                subject: $lead->case->public_id,
                projectId: $lead->case_id,
                occurredAt: $lostAt,
            );

            WorkflowEvent::record(WorkflowEventType::CaseClosed, $lead->case_id);
        });

        LeadLost::dispatch($lead, $reason);

        return $lead;
    }

    /**
     * Closing a lead that was still alive is the one mistake markLost() cannot
     * be talked out of afterwards: isLost() bars every further move, so the
     * card is stuck for good. The stage was never overwritten, so there is
     * nothing to restore — clearing the case's three close columns puts the
     * lead back where it stood.
     */
    public function reopen(Lead $lead, ?User $actor = null): Lead
    {
        if (! $lead->isLost()) {
            throw new DomainException("Lead {$lead->case->public_id} is not closed.");
        }

        $reason = $lead->case->close_reason;

        DB::transaction(function () use ($lead, $reason, $actor) {
            // ponytail: the close's own absagen are told apart by moment and
            // reason, so a shoot cancelled separately stays cancelled. Store the
            // cause on the shoot if the two ever coincide.
            $lead->case->shoots()
                ->where('cancelled_at', $lead->case->closed_at)
                ->where('cancelled_reason', $reason)
                ->get()
                ->each(fn (Shoot $shoot) => $this->shoots->uncancel($shoot, $actor));

            $lead->case->forceFill([
                'closed_at' => null,
                'close_outcome' => null,
                'close_reason' => null,
            ])->save();

            AuditLogger::record(
                event: 'lead.reopened',
                actor: $actor ?? auth('staff')->user(),
                context: ['stage' => $lead->stage->key, 'reason' => $reason],
                subject: $lead->case->public_id,
                projectId: $lead->case_id,
            );
        });

        return $lead;
    }
}

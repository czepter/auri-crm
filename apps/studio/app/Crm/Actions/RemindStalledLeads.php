<?php

namespace App\Crm\Actions;

use App\Crm\Enums\StagePipeline;
use App\Crm\Models\Lead;
use App\Crm\Models\Stage;
use App\Crm\Notifications\Studio\LeadStalled;
use App\Crm\Support\StudioAudience;
use App\Models\User;
use App\Notifications\NotificationService;
use App\Support\FibonacciReminderSchedule;
use Illuminate\Support\Collection;
use Throwable;

/**
 * T-20: the daily pass over inquiries nobody has touched.
 *
 * A lead is due when the Fibonacci ladder has reached a rung its counter has
 * not — see App\Support\FibonacciReminderSchedule for why the counter holds
 * rungs rather than a timestamp. A stage switched off keeps its leads out:
 * an abolished stage must not go on nagging.
 */
class RemindStalledLeads
{
    /** Last reminder on day 55; an inquiry parked for 2028 stops nagging after that. */
    public const CEILING_DAYS = 80;

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly StudioAudience $audience,
    ) {}

    /** @return int recipients notified */
    public function __invoke(): int
    {
        $due = Lead::query()
            ->open()
            ->unbooked()
            ->whereIn('stage', Stage::query()->pipeline(StagePipeline::Lead)->active()->pluck('key'))
            ->with('case')
            ->get()
            ->filter(fn (Lead $lead) => FibonacciReminderSchedule::isDue(
                $lead->stage_entered_at,
                $lead->stalled_reminders_sent,
                ceilingDays: self::CEILING_DAYS,
            ));

        if ($due->isEmpty()) {
            return 0;
        }

        // Atomically claim each rung before mailing so overlapping runs or a mid-run failure never resend.
        $claimed = $due->filter(function (Lead $lead) {
            $nextRung = FibonacciReminderSchedule::reachedRungs($lead->stage_entered_at, ceilingDays: self::CEILING_DAYS);

            return Lead::query()
                ->whereKey($lead->id)
                ->where('stalled_reminders_sent', '<', $nextRung)
                ->update([
                    'stalled_reminders_sent' => $nextRung,
                    'stalled_reminded_at' => now(),
                ]) > 0;
        })->values();

        if ($claimed->isEmpty()) {
            return 0;
        }

        $byRecipient = $this->group($claimed);
        $sent = 0;

        foreach ($byRecipient as [$user, $leads]) {
            try {
                $this->notifications->send($user, new LeadStalled($leads));
                $sent++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }

    /**
     * One message per person, not per lead.
     *
     * @param  Collection<int, Lead>  $due
     * @return array<int, array{0: User, 1: Collection<int, Lead>}>
     */
    private function group(Collection $due): array
    {
        $recipients = [];

        foreach ($due as $lead) {
            foreach ($this->audience->forCase($lead->case) as $user) {
                $recipients[$user->id] ??= [$user, collect()];
                $recipients[$user->id][1]->push($lead);
            }
        }

        return array_values($recipients);
    }
}

<?php

use App\Support\FibonacciReminderSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AURIC-456: advance reminder counters on already-overdue tasks and stalled
 * leads so registering the scheduled commands does not burst historic
 * reminders on the first run. Safe to run again.
 */
return new class extends Migration
{
    private const CEILING_DAYS = 80;

    public function up(): void
    {
        $timezones = DB::table('studio_settings')
            ->pluck('timezone', 'tenant_id')
            ->all();

        $defaultTimezone = config('app.timezone');

        $this->advanceTasks($timezones, $defaultTimezone);
        $this->advanceLeads($timezones, $defaultTimezone);
    }

    /** @param array<int|string, ?string> $timezones */
    private function advanceTasks(array $timezones, string $defaultTimezone): void
    {
        $tasks = DB::table('tasks')
            ->whereNull('completed_at')
            ->whereIn('audience', ['client', 'internal'])
            ->whereNotNull('due_on')
            ->get(['id', 'tenant_id', 'audience', 'due_on', 'reminders_sent', 'client_reminders_sent']);

        foreach ($tasks as $task) {
            $tz = $timezones[$task->tenant_id] ?? $defaultTimezone;
            $today = CarbonImmutable::now($tz);
            $todayDate = $today->toDateString();
            $dueDate = substr((string) $task->due_on, 0, 10);
            $dueOn = CarbonImmutable::parse($dueDate, $tz);

            if ($task->audience === 'client') {
                if ($dueDate > $todayDate) {
                    continue;
                }

                $reached = FibonacciReminderSchedule::reachedRungs($dueOn, $today);
                $next = max((int) $task->client_reminders_sent, $reached);

                if ($next > (int) $task->client_reminders_sent) {
                    DB::table('tasks')
                        ->where('id', $task->id)
                        ->update(['client_reminders_sent' => $next]);
                }

                continue;
            }

            if ($dueDate >= $todayDate) {
                continue;
            }

            $reached = 1 + FibonacciReminderSchedule::reachedRungs($dueOn, $today);
            $next = max((int) $task->reminders_sent, $reached);

            if ($next > (int) $task->reminders_sent) {
                DB::table('tasks')
                    ->where('id', $task->id)
                    ->update(['reminders_sent' => $next]);
            }
        }
    }

    /** @param array<int|string, ?string> $timezones */
    private function advanceLeads(array $timezones, string $defaultTimezone): void
    {
        $leads = DB::table('leads')
            ->join('cases', 'cases.id', '=', 'leads.case_id')
            ->join('stages', function ($join) {
                $join->on('stages.tenant_id', '=', 'leads.tenant_id')
                    ->on('stages.key', '=', 'leads.stage')
                    ->where('stages.pipeline', '=', 'lead')
                    ->where('stages.is_active', '=', true);
            })
            ->whereNull('cases.closed_at')
            ->whereNull('cases.booked_at')
            ->whereNotNull('leads.stage_entered_at')
            ->get(['leads.id', 'leads.tenant_id', 'leads.stage_entered_at', 'leads.stalled_reminders_sent']);

        foreach ($leads as $lead) {
            $tz = $timezones[$lead->tenant_id] ?? $defaultTimezone;
            $today = CarbonImmutable::now($tz);
            $enteredAt = CarbonImmutable::parse($lead->stage_entered_at)->setTimezone($tz);
            $reached = FibonacciReminderSchedule::reachedRungs($enteredAt, $today, ceilingDays: self::CEILING_DAYS);
            $next = max((int) $lead->stalled_reminders_sent, $reached);

            if ($next > (int) $lead->stalled_reminders_sent) {
                DB::table('leads')
                    ->where('id', $lead->id)
                    ->update(['stalled_reminders_sent' => $next]);
            }
        }
    }

    public function down(): void
    {
        // Deliberately empty: nothing marks which counters this advanced.
    }
};

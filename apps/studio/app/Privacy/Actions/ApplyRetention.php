<?php

namespace App\Privacy\Actions;

use App\Crm\Models\Contact;
use App\Enums\Capability;
use App\Models\User;
use App\Notifications\Models\InAppNotification;
use App\Notifications\NotificationService;
use App\Privacy\Data\RetentionPolicyData;
use App\Privacy\Notifications\Studio\RetentionFailed;
use App\Privacy\Support\RetentionCandidates;
use App\Privacy\Support\RetentionQueryFailed;
use App\Support\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Wendet die Wahl des Studios auf jede Anfrage an, die seit `$months` Monaten ruht; gibt die Zahl der Kontakte zurück. */
class ApplyRetention
{
    public function __construct(private EraseContactDsgvo $erase, private NotificationService $notifications) {}

    public function __invoke(?int $months, ?User $actor = null): int
    {
        $policy = RetentionPolicyData::current();
        $count = 0;

        // No deadline, nobody due: the loop finds no one and every earlier failure is settled.
        $due = $months === null
            ? Contact::query()->whereRaw('false')
            : RetentionCandidates::query(now()->subMonths($months))->whereNotIn('id', RetentionCandidates::invoicedContactIds());

        Contact::query()
            ->whereNotNull('retention_failed_at')
            ->whereNotIn('id', $due->clone()->select('id'))
            ->eachById($this->clearFailure(...));

        // By id: the loop changes columns the query filters on, so offset paging would skip rows.
        $due->eachById(function (Contact $contact) use ($policy, $actor, &$count) {
            try {
                ($this->erase)($contact, $actor, $policy);
            } catch (Throwable $e) {
                $this->report($e, $contact);

                // A job queued after the commit can fail once the contact is already erased.
                try {
                    $contact->refresh();
                } catch (Throwable $refresh) {
                    $this->report($refresh, $contact);

                    return;
                }

                if (! $contact->isDsgvoErased()) {
                    $this->recordFailure($contact);

                    return;
                }
            }

            $count++;

            try {
                $contact->retention_failed_at === null || $this->clearFailure($contact);
                $contact->forceFill(['retention_applied_at' => now()])->save();
            } catch (Throwable $e) {
                // Erased all the same; without the stamp the next run takes the contact up again.
                $this->report($e, $contact);
            }
        });

        if ($count > 0) {
            try {
                AuditLogger::record('retention.erased', actor: $actor, context: ['count' => $count, 'months' => $months]);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $count;
    }

    private function recordFailure(Contact $contact): void
    {
        if ($contact->retention_failed_at !== null) {
            return;
        }

        // Mark and notices together: a mark whose notice failed would keep the next run from sending one.
        try {
            DB::transaction(function () use ($contact) {
                // Past the model: what failed may be the save of this very row.
                Contact::query()->whereKey($contact->id)->toBase()->update(['retention_failed_at' => now()]);

                User::query()->get()
                    ->filter(fn (User $user) => $user->can(Capability::ManageSettings->value))
                    ->each(fn (User $user) => $this->notifications->send($user, new RetentionFailed($contact)));
            });
        } catch (Throwable $e) {
            $this->report($e, $contact);
        }
    }

    /** Also once the contact is erased by hand. */
    public function clearFailure(Contact $contact): void
    {
        DB::transaction(function () use ($contact) {
            InAppNotification::query()->where('type', RetentionFailed::class)->where('data->contact', $contact->public_id)->delete();
            $contact->forceFill(['retention_failed_at' => null])->save();
        });
    }

    private function report(Throwable $e, Contact $contact): void
    {
        report($e instanceof QueryException ? RetentionQueryFailed::from($e, $contact) : $e);
    }
}

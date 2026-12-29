<?php

namespace App\Crm\Actions;

use App\Crm\Models\Contact;
use App\Crm\Models\Shoot;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ReadDormantContacts
{
    public const INACTIVE_DAYS = 365;

    /**
     * Contacts with a historical booked shoot older than one year, no active
     * inquiry or active booked project, no message within the last year, and
     * not DSGVO-erased.
     *
     * @return Builder<Contact>
     */
    public function query(string $timezone): Builder
    {
        $cutoffDate = now($timezone)->toImmutable()->subDays(self::INACTIVE_DAYS)->toDateString();
        $cutoffAt = now($timezone)->toImmutable()->subDays(self::INACTIVE_DAYS)->utc();

        return Contact::query()
            ->whereNull('contacts.dsgvo_erased_at')
            ->whereHas('cases', function (Builder $case) use ($cutoffDate) {
                $case->booked()
                    ->whereHas('shoots', fn (Builder $shoot) => $shoot
                        ->uncancelled()
                        ->whereNotNull('date')
                        ->whereDate('date', '<', $cutoffDate));
            })
            ->whereDoesntHave('cases', function (Builder $case) {
                $case->whereNull('cases.booked_at')->whereNull('cases.closed_at');
            })
            ->whereDoesntHave('cases', function (Builder $case) use ($cutoffDate) {
                $case->booked()
                    ->whereNull('cases.closed_at')
                    ->whereNull('cases.completed_at')
                    ->where(function (Builder $active) use ($cutoffDate) {
                        $active->whereHas('shoots', fn (Builder $shoot) => $shoot
                            ->uncancelled()
                            ->whereNotNull('date')
                            ->whereDate('date', '>=', $cutoffDate))
                            ->orWhereDoesntHave('shoots', fn (Builder $shoot) => $shoot
                                ->uncancelled()
                                ->whereNotNull('date')
                                ->whereDate('date', '<', $cutoffDate));
                    });
            })
            ->whereNotExists(function ($sub) use ($cutoffAt) {
                $sub->select(DB::raw(1))
                    ->from('thread_participants')
                    ->join('messages', 'messages.thread_id', '=', 'thread_participants.thread_id')
                    ->whereColumn('thread_participants.contact_id', 'contacts.id')
                    ->where('messages.created_at', '>=', $cutoffAt);
            });
    }

    /** @return array{count: int, yearLabel: ?string, href: string} */
    public function summary(string $timezone): array
    {
        $ids = $this->query($timezone)->pluck('contacts.id');
        $count = $ids->count();

        if ($count === 0) {
            return [
                'count' => 0,
                'yearLabel' => null,
                'href' => '/kontakte?filter=inaktiv',
            ];
        }

        $years = Shoot::query()
            ->uncancelled()
            ->whereNotNull('shoots.date')
            ->join('cases', 'cases.id', '=', 'shoots.case_id')
            ->join('case_contacts', 'case_contacts.case_id', '=', 'cases.id')
            ->whereNotNull('cases.booked_at')
            ->whereIn('case_contacts.contact_id', $ids)
            ->groupBy('case_contacts.contact_id')
            ->selectRaw('max(shoots.date) as last_date')
            ->pluck('last_date')
            ->map(fn ($date) => CarbonImmutable::parse((string) $date)->format('Y'))
            ->unique()
            ->values();

        return [
            'count' => $count,
            'yearLabel' => $years->count() === 1 ? $years->first() : null,
            'href' => '/kontakte?filter=inaktiv',
        ];
    }
}

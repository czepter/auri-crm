<?php

namespace App\Crm\Actions;

use App\Crm\Data\CaseHistoryData;
use App\Crm\Data\CaseHistoryItemData;
use App\Crm\Data\CaseHistoryRowData;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Support\CaseActivity;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** The Verlauf in pages of rows, newest first. */
class ReadCaseHistory
{
    public const PAGE = 10;

    public function __invoke(ClientCase $project, User $viewer, ?string $cursor = null): CaseHistoryData
    {
        $after = $cursor === null ? null : $this->decode($cursor);

        // ponytail: groups all of a project's rows per page; page by day in SQL once a project has thousands.
        $logs = CaseActivity::query($project, $viewer->can('managePaymentPlan', $project))
            ->with('actor:id,name')
            ->get();
        $zone = StudioSettings::current()->localTimezone();
        $contacts = Contact::query()
            ->whereIn('public_id', $logs->map(fn (AuditLog $log) => $log->context['contact'] ?? null)->filter()->unique()->values())
            ->pluck('name', 'public_id');
        $client = $project->primaryContact()?->name;

        $events = $logs->map(function (AuditLog $log) use ($zone, $contacts, $client) {
            $occurred = $log->context['occurred_at'] ?? null;
            // A date typed without a time is stored as midnight.
            $hasTime = $occurred === null || ! str_contains($occurred, 'T00:00:00');
            $at = $occurred === null ? $log->created_at : CarbonImmutable::parse($occurred);
            $day = $hasTime ? $at->setTimezone($zone)->format('Y-m-d') : substr($occurred, 0, 10);
            $byContact = isset($log->context['contact']) && ! in_array($log->context['via'] ?? null, ['staff', 'api'], true);
            $actor = $log->actor?->name ?? match (true) {
                $byContact => $contacts[$log->context['contact']] ?? null,
                $log->event === 'lead.captured' && in_array($log->context['via'] ?? null, ['web_form', 'portal'], true) => $client,
                default => null,
            };

            return [
                'log' => $log,
                'day' => $day,
                'at' => $at,
                'hasTime' => $hasTime,
                'actor' => $actor,
                'group' => implode('|', [$day, $log->event, $log->actor_id ?? ($byContact ? 'contact:'.$log->context['contact'] : $actor)]),
                'sort' => [$day, $at->getTimestamp(), $log->id],
            ];
        })->sort(fn (array $a, array $b) => $b['sort'] <=> $a['sort']);

        $groups = $events->groupBy('group')->values();

        if ($after !== null) {
            $groups = $groups->filter(fn (Collection $group) => $group[0]['sort'] < $after)->values();
        }

        $page = $groups->take(self::PAGE);
        $targets = CaseActivity::targets($project, $page->flatten(1)->pluck('log'));

        return new CaseHistoryData(
            rows: $page->map(fn (Collection $group) => $this->row($group, $targets))->all(),
            next: $groups->count() > self::PAGE ? base64_encode(json_encode($page->last()[0]['sort'])) : null,
        );
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $group  newest first
     * @param  array<int, array{number: string|null, href: string|null}>  $targets
     */
    private function row(Collection $group, array $targets): CaseHistoryRowData
    {
        $items = $group->map(fn (array $event) => new CaseHistoryItemData(
            key: $event['log']->public_id,
            label: CaseActivity::label($event['log'], $targets[$event['log']->id]['number']),
            at: $event['at']->toIso8601String(),
            hasTime: $event['hasTime'],
            href: $targets[$event['log']->id]['href'],
        ));
        $first = $group[0];
        $event = $first['log']->event;
        $folded = $group->count() > 1;

        return new CaseHistoryRowData(
            key: $items[0]->key,
            day: $first['day'],
            kind: match (strtok($event, '.')) {
                'quote' => 'quote',
                'payments' => 'invoice',
                'payment_plan', 'payment_installment' => 'payment',
                'shoot' => 'shoot',
                'form_instance' => 'form',
                'voucher' => 'voucher',
                default => 'other',
            },
            label: $folded ? __("activity.{$event}_grouped", ['count' => $group->count()]) : $items[0]->label,
            actor: $first['actor'],
            at: $items[0]->at,
            hasTime: $first['hasTime'],
            href: $folded ? null : $items[0]->href,
            items: $folded ? $items->all() : [],
        );
    }

    /** @return array{string, int, int} */
    private function decode(string $cursor): array
    {
        $sort = json_decode((string) base64_decode($cursor, true), true);

        abort_unless(
            is_array($sort) && array_is_list($sort) && count($sort) === 3
                && is_string($sort[0]) && is_int($sort[1]) && is_int($sort[2]),
            422,
        );

        return $sort;
    }
}

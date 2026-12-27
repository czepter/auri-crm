<?php

namespace App\Automation\Actions;

use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\Campaign;
use App\Automation\Models\WorkflowVersion;
use App\Automation\Support\WorkflowClock;
use App\Crm\Actions\AssignTask;
use App\Crm\Actions\CreateTask;
use App\Crm\Enums\ConsentPurpose;
use App\Crm\Enums\ConsentStatus;
use App\Crm\Enums\TaskAudience;
use App\Crm\Models\Contact;
use App\Crm\Models\Task;
use App\Models\StudioSettings;
use App\Notifications\Support\NotificationPreferences;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * AURIC-151: the workflows that belong to no case, Vorlage 13 on a campaign
 * date and Vorlage 14 each quarter or year. Their only effect is an internal
 * task for the studio, whatever else the graph holds, so neither ever writes
 * to a customer. A campaign's task lists the contacts who opted in to offers,
 * for the studio to write to one by one. The effect key holds the quarter,
 * year or campaign, so a daily pass creates each task once.
 */
class RunStudioWorkflows
{
    public function __construct(
        private readonly CreateTask $tasks,
        private readonly WorkflowClock $clock,
        private readonly NotificationPreferences $preferences,
    ) {}

    public function __invoke(): int
    {
        $today = CarbonImmutable::now(StudioSettings::current()->localTimezone())->startOfDay();
        $created = 0;

        $versions = WorkflowVersion::query()
            ->where('status', WorkflowVersionStatus::Published)
            ->whereHas('definition', fn ($query) => $query->where('mode', '!=', WorkflowMode::Off)->whereNull('stopped_at'))
            ->with('definition')
            ->orderByDesc('version')
            ->get()
            ->unique('workflow_definition_id');

        foreach ($versions as $version) {
            $nodes = collect($version->graph['nodes'])->keyBy('id');
            $trigger = $nodes->firstWhere('type', 'trigger')['params'];

            $occasions = match (true) {
                $trigger['kind'] === 'schedule' => [$this->period($trigger['every'], $today) => null],
                ($trigger['event'] ?? null) === 'campaign_created' => $this->dueCampaigns($nodes, $today),
                default => [],
            };

            foreach ($occasions as $key => $campaign) {
                foreach ($this->taskNodes($nodes) as $node) {
                    $created += $this->task($version, $node, "{$key}:{$node['id']}", $campaign, $today) ? 1 : 0;
                }
            }
        }

        return $created;
    }

    private function period(string $every, CarbonImmutable $today): string
    {
        return $every === 'quarter' ? "{$today->year}-Q{$today->quarter}" : (string) $today->year;
    }

    /**
     * Campaigns not yet past whose lead time has come; the graph's first
     * wait on campaign_date sets it, none means at once.
     *
     * @param  Collection<string, array<string, mixed>>  $nodes
     * @return array<string, Campaign>
     */
    private function dueCampaigns(Collection $nodes, CarbonImmutable $today): array
    {
        $wait = $nodes->first(fn (array $node) => $node['type'] === 'wait' && ($node['params']['anchor'] ?? null) === 'campaign_date')['params'] ?? null;

        return Campaign::query()
            ->where('date', '>=', $today->toDateString())
            ->get()
            ->filter(fn (Campaign $campaign) => $wait === null || $this->clock->offset(
                CarbonImmutable::parse($campaign->date->toDateString(), $today->getTimezone()),
                $wait['direction'] === 'before' ? -$wait['amount'] : $wait['amount'],
                $wait['unit'],
            )->startOfDay()->lte($today))
            ->keyBy(fn (Campaign $campaign) => "campaign:{$campaign->public_id}")
            ->all();
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $nodes
     * @return Collection<int, array<string, mixed>>
     */
    private function taskNodes(Collection $nodes): Collection
    {
        return $nodes->filter(fn (array $node) => $node['type'] === 'action' && $node['params']['kind'] === 'task')->values();
    }

    /** @param  array<string, mixed>  $node */
    private function task(WorkflowVersion $version, array $node, string $occasion, ?Campaign $campaign, CarbonImmutable $today): bool
    {
        $key = "{$version->definition->public_id}:{$occasion}";

        if (Task::query()->where('workflow_effect_key', $key)->exists()) {
            return false;
        }

        ($this->tasks)([
            'workflow_effect_key' => $key,
            'title' => $campaign === null ? $node['params']['title'] : "{$node['params']['title']}: {$campaign->name}",
            'description' => $campaign === null ? null : $this->customerList($campaign),
            'audience' => TaskAudience::Internal,
            'due_on' => $today->addDays($node['params']['due_in_days'])->toDateString(),
            'assignee_id' => AssignTask::userId($node['params']['assignee'] ?? null),
        ]);

        return true;
    }

    /** Contacts with an address and opt-in to offers, of the campaign's project type and recently active when it says so. */
    private function customerList(Campaign $campaign): string
    {
        $contacts = Contact::query()
            ->whereNotNull('email')
            ->whereHas('cases', function ($query) use ($campaign) {
                $query->whereNull('closed_at')
                    ->when($campaign->project_type_key, fn ($query, string $type) => $query->where('cases.type', $type))
                    ->when($campaign->active_within_months, fn ($query, int $months) => $query->where('cases.updated_at', '>=', now()->subMonths($months)));
            })
            ->orderBy('name')
            ->get()
            ->filter(fn (Contact $contact) => $contact->consent(ConsentPurpose::Sales)?->status === ConsentStatus::Granted
                && ! $this->preferences->unsubscribed($contact));

        return $contacts->map(fn (Contact $contact) => "{$contact->name} <{$contact->email}> ".url("/kontakte/{$contact->public_id}"))->implode("\n");
    }
}

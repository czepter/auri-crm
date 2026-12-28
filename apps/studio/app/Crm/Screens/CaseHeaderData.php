<?php

namespace App\Crm\Screens;

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowRunLog;
use App\Contracts\Enums\ContractState;
use App\Contracts\Enums\ContractStatus;
use App\Crm\Actions\BuildThread;
use App\Crm\Actions\ReadNextAction;
use App\Crm\Actions\ReadStageTrack;
use App\Crm\Data\CasePersonData;
use App\Crm\Data\CasePositionData;
use App\Crm\Data\CaseQueueRowData;
use App\Crm\Data\ThreadEntryData;
use App\Crm\Models\ClientCase;
use App\Crm\Support\CrmVocabulary;
use App\Documents\Support\DocumentMergeData;
use App\Enums\ContractMode;
use App\Models\StudioSettings;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Data\QuoteOfferData;
use App\Payments\Support\QuotePayments;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The chrome every project tab carries: who this is, where it stands, and what
 * the tabs are.
 *
 * `tabs` is built on the server because a tab appears when the feature behind
 * it exists and never as an empty shell — and whether a feature exists is a
 * fact the server holds. Mockup 04 shows seven; sprint 3 has features behind
 * two of them.
 */
#[TypeScript]
class CaseHeaderData extends Data
{
    /** @param  list<array{key: string, label: string, href: string, count: int|null, countTo: int|null}>  $tabs
     * @param  list<array{key: string, label: string, pipeline: string, state: string}>  $track
     * @param  list<array{key: string, rows: list<CaseQueueRowData>}>  $queue
     * @param  list<CasePersonData>  $people
     * @param  list<array{id: string, title: string|null, expiresAt: string|null}>  $galleries
     * @param  list<array{id: string, kind: string, label: string, date: string}>  $recurringDates
     * @param  array{code: string, value: string, valueCents: int, buyer: string|null, recipient: string|null, recipientEmail: string|null, issuedOn: string, expiresOn: string, redeemedAt: string|null}|null  $voucher
     * @param  list<ThreadEntryData>  $history
     * @param  array{label: string, href: string|null, post: string|null}|null  $nextAction
     * @param  list<array{id: string, number: string|null, gross: int}>  $openQuotes
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $names,
        public string $type,
        public CasePositionData $position,
        public ?string $primaryDate,
        public int $shootCount,
        public bool $isBooked,
        // Decided on the server and sent as a fact, so a control this person
        // may not use never reaches the markup at all.
        public bool $canBook,
        public bool $canManageShoots,
        public bool $canManageCrew,
        public bool $canManageTasks,
        public bool $canManageNotes,
        public bool $canManageMessages,
        public bool $portalVisible,
        public bool $canManagePortalVisibility,
        public bool $reviewMarked,
        public bool $canManageQuotes,
        public bool $canManageContracts,
        public bool $canGenerateContract,
        public bool $canManagePaymentPlan,
        public bool $canCreatePaymentPlan,
        // #418: the one condition the "Zahlungsplan abwickeln" link hangs
        // off, beside the plan's own settled_at.
        public bool $primaryShootCancelled,
        public bool $canManageForms,
        public ?string $outcomeLabel,
        public ?string $lostReason,
        public bool $canClose,
        public bool $isCompleted,
        public bool $canComplete,
        public bool $canDelete,
        public array $tabs,
        public array $track,
        public array $queue,
        public array $people,
        public ?PaymentPlanData $paymentPlan,
        public array $galleries,
        public array $recurringDates,
        public ?array $voucher,
        public array $history,
        public ?array $nextAction,
        // What booking asks about: empty once booked or without the right to accept.
        public array $openQuotes,
        public ?QuoteOfferData $paymentPlanQuote = null,
    ) {}

    /** @param  bool  $queue  false where the page brings its own left pane */
    public static function fromCase(ClientCase $project, CasePositionData $position, bool $queue = true): self
    {
        $user = auth('staff')->user();
        $canManagePaymentPlan = $user?->can('managePaymentPlan', $project) ?? false;
        $paymentPlanQuote = $project->isBooked() && $project->paymentPlan === null && $canManagePaymentPlan
            ? QuotePayments::forNewPlan($project)
            : null;

        return new self(
            id: $project->public_id,
            name: $project->name,
            names: $project->contactNames(),
            type: $project->type->name,
            position: $position,
            primaryDate: $project->primaryShoot?->date?->format('Y-m-d'),
            shootCount: $project->shoots->reject->isCancelled()->count(),
            isBooked: $project->isBooked(),
            canBook: $user?->can('book', $project) ?? false,
            canManageShoots: $user?->can('manageShoots', $project) ?? false,
            canManageCrew: $user?->can('manageCrew', $project) ?? false,
            canManageTasks: $user?->can('manageTasks', $project) ?? false,
            canManageNotes: $user?->can('manageNotes', $project) ?? false,
            canManageMessages: $user?->can('manageMessages', $project) ?? false,
            portalVisible: $project->portal_visible,
            canManagePortalVisibility: $user?->can('manageVisibility', $project) ?? false,
            reviewMarked: $project->review_marked_at !== null,
            canManageQuotes: $user?->can('manageQuotes', $project) ?? false,
            canManageContracts: $user?->can('manageContracts', $project) ?? false,
            canGenerateContract: $project->isBooked()
                && StudioSettings::current()->contractMode() === ContractMode::OnDemand
                && ! self::hasContract($project)
                && ($user?->can('manageContracts', $project) ?? false),
            canManagePaymentPlan: $canManagePaymentPlan,
            canCreatePaymentPlan: $project->isBooked()
                && $project->paymentPlan === null
                && $canManagePaymentPlan
                && ! ($paymentPlanQuote !== null && $paymentPlanQuote->gross > 0 && $paymentPlanQuote->open <= 0),
            primaryShootCancelled: $project->primaryShoot?->isCancelled() ?? false,
            canManageForms: $user?->can('manageForms', $project) ?? false,
            outcomeLabel: $project->closeLabel(),
            lostReason: $project->close_reason,
            canClose: $project->lead !== null && ($user?->can('update', $project->lead) ?? false),
            isCompleted: $project->isCompleted(),
            canComplete: $project->isBooked() && ($user?->can('manageShoots', $project) ?? false),
            canDelete: ($user?->can('delete', $project) ?? false) && $project->deletionBlockers()->isEmpty(),
            // Anfrage is no tab of a project: the overview is the inquiry's own
            // page carried on. Aufgaben has its own screen and tab.
            tabs: ! $project->isBooked() && $project->lead !== null ? self::leadTabs($project) : self::projectTabs($project),
            track: app(ReadStageTrack::class)($position, $project->quotes()->where('status', QuoteStatus::Accepted)->exists()),
            queue: $user === null || ! $queue ? [] : app(OpenCases::class)->queue($user, $project),
            people: $project->contacts->map(CasePersonData::fromContact(...))->all(),
            paymentPlan: $project->paymentPlan
                ? PaymentPlanData::fromModel($project->paymentPlan->load('installments.invoice.creditNotes', 'installments.invoice.installments'), hints: true)
                : null,
            galleries: $project->galleries()->get()->map(fn ($gallery) => [
                'id' => $gallery->public_id,
                'title' => $gallery->title,
                'expiresAt' => $gallery->expires_at?->format('Y-m-d'),
            ])->all(),
            recurringDates: $project->recurringDates->map(fn ($date) => [
                'id' => $date->public_id,
                'kind' => $date->kind->value,
                'label' => $date->kind->label(),
                'date' => $date->date->format('Y-m-d'),
            ])->all(),
            voucher: ($voucher = $project->voucher) === null ? null : [
                'code' => $voucher->code,
                'value' => DocumentMergeData::money($voucher->value_cents),
                'valueCents' => $voucher->value_cents,
                'buyer' => $voucher->buyer?->name,
                'recipient' => $voucher->recipient?->name,
                'recipientEmail' => $voucher->recipient?->email,
                'issuedOn' => $voucher->issued_on->format('Y-m-d'),
                'expiresOn' => $voucher->expires_on->format('Y-m-d'),
                'redeemedAt' => $voucher->redeemed_at?->toIso8601String(),
            ],
            history: app(BuildThread::class)($project),
            nextAction: app(ReadNextAction::class)($project),
            openQuotes: ! $project->isBooked() && ($user?->can('manageQuotes', $project) ?? false) ? self::openQuotes($project) : [],
            paymentPlanQuote: $paymentPlanQuote,
        );
    }

    /** @return list<array{id: string, number: string|null, gross: int}> */
    private static function openQuotes(ClientCase $project): array
    {
        return $project->quotes()->own()
            ->where('status', QuoteStatus::Sent)
            ->where(fn ($quote) => $quote->whereNull('valid_until')->orWhereDate('valid_until', '>=', today()->toDateString()))
            ->orderBy('id')
            ->get()
            ->map(fn (Quote $quote) => [
                'id' => $quote->public_id,
                'number' => $quote->number,
                'gross' => app(AcceptQuote::class)->previewGross($quote),
            ])
            ->all();
    }

    /**
     * A tab appears once there is something behind it: a gallery or a
     * delivered shoot, a questionnaire, the contract as the mode allows.
     */
    private static function projectTabs(ClientCase $project): array
    {
        $base = "/auftraege/{$project->public_id}";
        $tab = fn (string $key, string $label, string $path, ?int $count = null) => ['key' => $key, 'label' => $label, 'href' => $base.$path, 'count' => $count, 'countTo' => null];

        $vocabulary = app(CrmVocabulary::class);
        $delivered = $project->shoots->reject->isCancelled()
            ->contains(fn ($shoot) => $vocabulary->phase($shoot->status) === 'delivered');
        $mode = StudioSettings::current()->contractMode();

        return array_values(array_filter([
            $tab('overview', 'project.overview', ''),
            $tab('shoots', 'project.shoots', '/shootings'),
            $tab('tasks', 'project.tasks', '/aufgaben', $project->tasks()->whereNull('completed_at')->count() ?: null),
            $tab('messages', 'project.messages', '/nachrichten', self::waitingThreads($project)),
            $delivered || $project->galleries()->exists() ? $tab('galleries', 'contacts.galleries', '/galerien', $project->galleries()->count()) : null,
            $tab('quotes', 'project.quotes', '/angebote', $project->quotes()->own()->where('status', QuoteStatus::Sent)->count()),
            $mode === ContractMode::Always || ($mode === ContractMode::OnDemand && self::hasContract($project))
                ? $tab('contract', 'project.contract', '/vertrag', self::unsignedContracts($project))
                : null,
            $project->formInstances()->exists() ? $tab('forms', 'project.forms', '/frageboegen', self::unansweredForms($project)) : null,
            auth('staff')->user()?->can('managePaymentPlan', $project)
                ? $tab('invoices', 'project.invoices', '/rechnungen', $project->invoices()->with('installments')->get()->filter(fn ($invoice) => in_array($invoice->status(), ['open', 'partial', 'overdue'], true))->count())
                : null,
            self::workflowTab($project),
            self::infoTab($base),
        ]));
    }

    /**
     * Before the booking the record is an inquiry: shootings, tasks, forms and
     * the contract have nothing to hold yet, and its screens live under
     * /anfragen.
     */
    private static function leadTabs(ClientCase $project): array
    {
        $case = "/anfragen/{$project->public_id}";

        return [
            ['key' => 'overview', 'label' => 'project.overview', 'href' => $case, 'count' => null, 'countTo' => null],
            ['key' => 'quotes', 'label' => 'project.quotes', 'href' => "{$case}/angebot", 'count' => $project->quotes()->own()->where('status', QuoteStatus::Sent)->count(), 'countTo' => null],
            ['key' => 'messages', 'label' => 'project.messages', 'href' => "{$case}/nachrichten", 'count' => self::waitingThreads($project), 'countTo' => null],
            self::workflowTab($project),
            self::infoTab($case),
        ];
    }

    /** AURIC-143: one route for inquiry and project alike, as /verlauf already is. */
    private static function workflowTab(ClientCase $project): array
    {
        $count = WorkflowRunLog::query()
            ->whereIn('workflow_run_id', WorkflowRun::query()->where('case_id', $project->id)->select('id'))
            ->count() + AutomationRun::query()->forCase($project)->where('status', '!=', AutomationRunStatus::Pending)->count();

        return ['key' => 'workflows', 'label' => 'project.workflowLog', 'href' => "/auftraege/{$project->public_id}/automationen", 'count' => $count ?: null, 'countTo' => null];
    }

    private static function infoTab(string $base): array
    {
        return ['key' => 'info', 'label' => 'lead.info', 'href' => "{$base}/info", 'count' => null, 'countTo' => null];
    }

    /**
     * The rule the inbox reads by: whoever wrote the last line owes the next
     * one. A thread the studio answered last is settled, and one with no
     * message at all has nobody owing anything.
     */
    private static function waitingThreads(ClientCase $project): int
    {
        return $project->threads()
            ->whereHas('latestMessage', fn ($message) => $message->whereNotNull('contact_id'))
            ->count();
    }

    /**
     * Shared and untouched. A questionnaire the studio keeps for itself is
     * nobody's homework, and one answer anywhere on it means it has been
     * started.
     */
    private static function unansweredForms(ClientCase $project): int
    {
        return $project->formInstances()
            ->shared()
            ->whereDoesntHave('fields.answers')
            ->count();
    }

    private static function hasContract(ClientCase $project): bool
    {
        return $project->contracts()->where('state', '!=', ContractState::Superseded)->exists();
    }

    /**
     * In front of the client and unsigned. A contract that never rendered is
     * the studio's own problem and says nothing about what the client owes.
     */
    private static function unsignedContracts(ClientCase $project): int
    {
        return $project->contracts()
            ->where('status', ContractStatus::Rendered)
            ->whereDoesntHave('signature')
            ->count();
    }
}

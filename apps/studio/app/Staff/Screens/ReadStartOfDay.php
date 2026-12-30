<?php

namespace App\Staff\Screens;

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Models\AutomationRule;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowRunLog;
use App\Crm\Actions\CheckDateAvailability;
use App\Crm\Actions\OpenLeads;
use App\Crm\Actions\ReadDormantContacts;
use App\Crm\Data\DateConflictData;
use App\Crm\Data\TaskRowData;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Documents\Models\DocumentView;
use App\Enums\Capability;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GalleryView;
use App\Media\Enums\AssetStatus;
use App\Models\Absence;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Data\InvoiceRowData;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Screens\ReadInvoiceReminders;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

class ReadStartOfDay
{
    private const EXPIRING_QUOTE_DAYS = 14;

    private const SINCE_YESTERDAY_LIMIT = 6;

    private const FREE_SATURDAYS_LIMIT = 3;

    public function __construct(
        private readonly OpenLeads $leads,
        private readonly CheckDateAvailability $availability,
        private readonly ReadDormantContacts $dormantContacts,
    ) {}

    /** @return array<string, mixed> */
    public function __invoke(User $viewer): array
    {
        $timezone = StudioSettings::current()->localTimezone();
        $now = now($timezone)->toImmutable();
        $today = $now->toDateString();

        $canSeeStudioFinances = $viewer->can(Capability::ViewAllCases->value)
            && $viewer->can(Capability::ManageContracts->value);

        $kpis = $canSeeStudioFinances ? $this->kpis($viewer, $now) : null;
        $day = $this->day($viewer, $today);
        $todoItems = $this->todoItems($viewer, $now, $today);
        $sinceYesterday = $this->sinceYesterday($viewer, $now);
        $thisWeek = $this->thisWeek($viewer, $now);

        $openLeadCount = $viewer->can(Capability::ViewAllCases->value)
            ? Lead::query()->open()->unbooked()->count()
            : null;
        $openQuoteCount = $viewer->can(Capability::ViewAllCases->value)
            ? $this->openQuoteCount($viewer)
            : null;

        $isPipelineEmpty = $viewer->can(Capability::ViewAllCases->value)
            && $openLeadCount === 0
            && $openQuoteCount === 0;

        $emptyPipeline = $isPipelineEmpty ? $this->emptyPipeline($viewer, $now, $timezone) : null;

        $state = match (true) {
            $day['todayShoots'] !== [] => 'full',
            $isPipelineEmpty && $todoItems === [] => 'pipeline_empty',
            default => 'no_shoot',
        };

        return [
            'today' => $today,
            'hour' => (int) $now->format('G'),
            'firstName' => Str::before(trim($viewer->name), ' ') ?: $viewer->name,
            'state' => $state,
            'kpis' => $kpis,
            'day' => $day,
            'todoItems' => $todoItems,
            'sinceYesterday' => $sinceYesterday,
            'thisWeek' => $thisWeek,
            'emptyPipeline' => $emptyPipeline,
        ];
    }

    private function visibleCases(User $viewer): Builder
    {
        return ClientCase::query()->visibleTo($viewer)->select('cases.id');
    }

    private function inPlayCases(User $viewer): Builder
    {
        return $this->visibleCases($viewer)->whereNull('cases.closed_at')->whereNull('cases.booked_at');
    }

    private function openQuoteCount(User $viewer): int
    {
        return ClientCase::query()
            ->whereIn('cases.id', $this->inPlayCases($viewer))
            ->whereHas('currentQuote', fn (Builder $quote) => $quote->whereIn('status', [QuoteStatus::Draft, QuoteStatus::Sent]))
            ->count();
    }

    /** @return array{open: int, overdue: int, pendingQuotes: int, receivedThisMonth: int, creditedThisMonth: int, receivedCount: int, receivedMonth: string} */
    private function kpis(User $viewer, CarbonImmutable $now): array
    {
        $openScope = PaymentInstallment::query()
            ->whereIn('status', PaymentInstallmentStatus::open())
            ->whereNull('cancelled_at')
            ->notAwaitingInvoice()
            ->where(fn (Builder $q) => $q
                ->whereNull('payment_plan_id')
                ->orWhereHas('plan', fn (Builder $plan) => $plan->whereNull('settled_at')))
            ->where(fn (Builder $q) => $q
                ->whereNull('invoice_id')
                ->orWhereHas('invoice', fn (Builder $invoice) => $invoice->whereNull('cancelled_at')))
            ->where(fn (Builder $rate) => $rate
                ->whereNotNull('invoice_id')
                ->orWhere(fn (Builder $open) => $open->notInvoiced()->notCoveredByFreeInvoices()));

        $open = (int) (clone $openScope)
            ->with(['plan', 'invoice.items', 'invoice.creditNotes', 'invoice.installments'])
            ->get(['id', 'public_id', 'payment_plan_id', 'invoice_id', 'amount', 'paid_amount', 'status', 'cancelled_at'])
            ->sum(fn (PaymentInstallment $rate) => $rate->remaining());

        $overdue = (int) PaymentInstallment::query()
            ->late()
            ->whereNull('cancelled_at')
            ->where(fn (Builder $q) => $q
                ->whereNull('payment_plan_id')
                ->orWhereHas('plan', fn (Builder $plan) => $plan->whereNull('settled_at')))
            ->where(fn (Builder $q) => $q
                ->whereNull('invoice_id')
                ->orWhereHas('invoice', fn (Builder $invoice) => $invoice->whereNull('cancelled_at')))
            ->with(['plan', 'invoice.items', 'invoice.creditNotes', 'invoice.installments'])
            ->get(['id', 'public_id', 'payment_plan_id', 'invoice_id', 'amount', 'paid_amount', 'status', 'cancelled_at'])
            ->sum(fn (PaymentInstallment $rate) => $rate->remaining());

        $pendingQuotes = (int) ClientCase::query()
            ->whereIn('cases.id', $this->inPlayCases($viewer))
            ->with('currentQuote.items')
            ->get()
            ->sum(fn (ClientCase $case) => in_array($case->currentQuote?->status, [QuoteStatus::Draft, QuoteStatus::Sent], true)
                ? $case->currentQuote->gross()
                : 0);

        $monthStart = $now->startOfMonth();
        $nextMonthStart = $monthStart->addMonth();

        // paid_on is a date column without per-tranche ledger; single payments, partial payments and credit notes are exact in studio TZ.
        $paidRates = PaymentInstallment::query()
            ->own()
            ->whereIn('status', [PaymentInstallmentStatus::Paid, PaymentInstallmentStatus::Partial])
            ->whereNull('cancelled_at')
            ->whereNotNull('paid_on')
            ->whereDate('paid_on', '>=', $monthStart->toDateString())
            ->whereDate('paid_on', '<', $nextMonthStart->toDateString())
            ->where(fn (Builder $q) => $q
                ->whereNull('invoice_id')
                ->orWhereHas('invoice', fn (Builder $invoice) => $invoice->whereNull('cancelled_at')))
            ->get(['amount', 'paid_amount', 'status']);

        $paidSum = (int) $paidRates->sum(fn (PaymentInstallment $rate) => $rate->effectivePaidAmount());
        $receivedCount = $paidRates->filter(fn (PaymentInstallment $rate) => $rate->effectivePaidAmount() > 0)->count();

        $monthCredits = CreditNote::query()
            ->own()
            ->where('issued_at', '>=', $monthStart->utc())
            ->where('issued_at', '<', $nextMonthStart->utc())
            ->with(['invoice.installments', 'invoice.creditNotes'])
            ->get(['id', 'invoice_id', 'amount', 'refund_amount', 'imported_at']);

        // Legacy rows without refund_amount may exceed paid_amount; cap per invoice via refundedAmount().
        $creditedSum = (int) $monthCredits
            ->groupBy('invoice_id')
            ->sum(function ($notes): int {
                $invoice = $notes->first()->invoice;
                $raw = (int) $notes->sum(fn (CreditNote $note) => $note->effectiveRefundAmount());

                return $invoice === null ? $raw : min($invoice->refundedAmount(), $raw);
            });

        return [
            'open' => $open,
            'overdue' => $overdue,
            'pendingQuotes' => $pendingQuotes,
            'receivedThisMonth' => $paidSum - $creditedSum,
            'creditedThisMonth' => $creditedSum,
            'receivedCount' => $receivedCount,
            'receivedMonth' => $now->locale('de')->monthName,
        ];
    }

    /** @return array{todayShoots: list<array<string, mixed>>, nextShoot: ?array<string, mixed>, laterWork: list<array<string, mixed>>} */
    private function day(User $viewer, string $today): array
    {
        $visibleBooked = $this->visibleCases($viewer)->booked();

        $todayShoots = Shoot::query()
            ->with([
                'case.clientContacts',
                'case.notes' => fn ($query) => $query->latest()->limit(1),
                'case.paymentPlan.installments.quote',
                'case.invoices.installments',
                'case.invoices.creditNotes',
            ])
            ->whereIn('shoots.case_id', $visibleBooked)
            ->uncancelled()
            ->whereDate('shoots.date', $today)
            ->orderByRaw('call_time is null, call_time, id')
            ->get()
            ->map(fn (Shoot $shoot) => $this->serializeTodayShoot($shoot, $viewer))
            ->values()
            ->all();

        $nextShoot = null;
        if ($todayShoots === []) {
            $upcoming = Shoot::query()
                ->with('case')
                ->whereIn('shoots.case_id', $visibleBooked)
                ->uncancelled()
                ->whereNotNull('date')
                ->whereDate('date', '>', $today)
                ->orderBy('date')
                ->orderByRaw('call_time is null, call_time, id')
                ->first();

            if ($upcoming !== null) {
                $nextShoot = [
                    'date' => $upcoming->date->format('Y-m-d'),
                    'time' => $upcoming->call_time === null ? null : substr((string) $upcoming->call_time, 0, 5),
                    'title' => $upcoming->title(),
                    'venue' => $upcoming->venue(),
                    'href' => "/auftraege/{$upcoming->case->public_id}/shootings",
                ];
            }
        }

        $laterWork = $this->laterWork($viewer, $today);

        return [
            'todayShoots' => $todayShoots,
            'nextShoot' => $nextShoot,
            'laterWork' => $laterWork,
        ];
    }

    /** @return array<string, mixed> */
    private function serializeTodayShoot(Shoot $shoot, User $viewer): array
    {
        $case = $shoot->case;
        $activeContacts = $case->clientContacts
            ->filter(fn (Contact $contact) => ! $contact->isDsgvoErased())
            ->values();

        $people = $activeContacts->pluck('name')->filter()->implode(', ');
        $primaryActive = $activeContacts->first(fn (Contact $contact) => $contact->pivot->role === 'primary')
            ?? $activeContacts->first();
        $phone = $primaryActive?->phone
            ?: $activeContacts->first(fn (Contact $contact) => filled($contact->phone))?->phone;

        $venue = $shoot->venue();
        $note = $case->notes->first();
        $noteText = $note === null ? null : Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags($note->body)) ?? ''), 120);

        return [
            'id' => $shoot->public_id,
            'projectId' => $case->public_id,
            'time' => $shoot->call_time === null ? null : substr((string) $shoot->call_time, 0, 5),
            'title' => $shoot->title(),
            'venue' => $venue,
            'mapsUrl' => $venue === null ? null : 'https://www.openstreetmap.org/search?query='.rawurlencode($venue),
            'people' => $people !== '' ? $people : null,
            'importantNote' => $noteText !== '' ? $noteText : null,
            'paymentSummary' => $viewer->can('managePaymentPlan', $case) ? $this->paymentSummaryForCase($case) : null,
            'phone' => filled($phone) ? $phone : null,
            'shotListHref' => "/auftraege/{$case->public_id}/shootings",
            'projectHref' => "/auftraege/{$case->public_id}",
        ];
    }

    /** @return array{status: string, amount?: int, paid?: int, open?: int}|null */
    private function paymentSummaryForCase(ClientCase $case): ?array
    {
        $rates = collect();

        if ($case->paymentPlan !== null) {
            $planSettled = $case->paymentPlan->settled_at !== null;
            $planRates = $case->paymentPlan->installments
                ->reject->isCancelled()
                ->reject(fn (PaymentInstallment $rate) => ! $rate->isInvoiced() && ($planSettled || $rate->isCoveredByFreeInvoices()));
            $rates = $rates->concat($planRates);
        }

        $standingInvoices = $case->invoices->reject->isCancelled();
        foreach ($standingInvoices as $invoice) {
            $rates = $rates->concat($invoice->installments->reject->isCancelled());
        }

        $rates = $rates->unique('id')->values();
        if ($rates->isEmpty()) {
            return null;
        }

        $paid = (int) $rates->sum(fn (PaymentInstallment $rate) => $rate->effectivePaidAmount());
        $refunded = (int) $standingInvoices->sum(fn (Invoice $invoice) => $invoice->refundedAmount());
        $netPaid = max(0, $paid - $refunded);
        $open = (int) $rates
            ->filter(fn (PaymentInstallment $rate) => in_array($rate->status, PaymentInstallmentStatus::open(), true) && ! $rate->isCoveredByFreeInvoices())
            ->sum(fn (PaymentInstallment $rate) => $rate->remaining());

        if ($open === 0 && $netPaid > 0) {
            return ['status' => 'paid', 'amount' => $netPaid];
        }

        if ($netPaid > 0 && $open > 0) {
            return ['status' => 'partial', 'paid' => $netPaid, 'open' => $open];
        }

        return $open > 0 ? ['status' => 'open', 'amount' => $open] : null;
    }

    /** @return list<array{key: string, title: string, subtitle: ?string, href: string, actionLabel: string, assetCount: ?int}> */
    private function laterWork(User $viewer, string $today): array
    {
        if (! $viewer->can(Capability::ManageShoots->value)) {
            return [];
        }

        $draftGalleries = Gallery::query()
            ->whereIn('case_id', $this->visibleCases($viewer))
            ->where('is_external', false)
            ->whereNull('unpublished_at')
            ->whereDoesntHave('versions')
            ->whereHas('assets', fn (Builder $q) => $q->where('status', AssetStatus::Ready))
            ->withCount(['assets as ready_assets_count' => fn (Builder $q) => $q->where('status', AssetStatus::Ready)])
            ->orderByDesc('updated_at')
            ->limit(2)
            ->get();

        return $draftGalleries->map(function (Gallery $gallery) use ($today) {
            $count = (int) $gallery->ready_assets_count;
            $label = $count === 1 ? '1 Bild' : "{$count} Bilder";
            $deadline = $gallery->album_deadline_on?->format('Y-m-d');
            $subtitle = $deadline !== null && $deadline >= $today
                ? "{$label}, fällig am ".$gallery->album_deadline_on->format('d.m.')
                : $label;

            return [
                'key' => "gallery:{$gallery->public_id}",
                'title' => $gallery->title ?: __('dashboard.galleryWorkFallback'),
                'subtitle' => $subtitle,
                'href' => "/galerien/{$gallery->public_id}",
                'actionLabel' => __('dashboard.continueWork'),
                'assetCount' => $count,
            ];
        })->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function todoItems(User $viewer, CarbonImmutable $now, string $today): array
    {
        $items = collect()
            ->concat($this->overdueInvoiceItems($viewer))
            ->concat($this->openInquiryItems($viewer, $now))
            ->concat($this->acceptedQuoteItems($viewer))
            ->concat($this->expiringQuoteItems($viewer, $today))
            ->concat($this->todayTaskItems($viewer, $today))
            ->values();

        return $items
            ->map(fn (array $item, int $index) => [...$item, 'highlighted' => $index === 0])
            ->all();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function overdueInvoiceItems(User $viewer): Collection
    {
        if (! $viewer->can(Capability::ManageContracts->value)) {
            return collect();
        }

        $invoices = Invoice::query()
            ->own()
            ->whereNull('cancelled_at')
            ->where(fn (Builder $q) => $q
                ->when($viewer->can(Capability::ViewAllCases->value), fn (Builder $w) => $w->whereNull('case_id'))
                ->orWhereIn('case_id', $this->visibleCases($viewer)))
            ->whereHas('installments', fn (Builder $rate) => $rate->late()->whereNull('cancelled_at'))
            ->with([
                'installments.plan.case',
                'installments.stripeCheckoutSessions',
                'installments.stripeCheckoutSettlements',
                'creditNotes',
                'contact',
                'case.contacts',
                'views',
            ])
            ->get()
            ->filter(fn (Invoice $invoice) => $invoice->overdueAmount() > 0);

        if ($invoices->isEmpty()) {
            return collect();
        }

        $legacySent = ReadInvoiceReminders::legacySentMap($invoices);

        $callTaskMap = Task::query()
            ->open()
            ->whereNotNull('workflow_effect_key')
            ->where('workflow_effect_key', 'like', 'overdue-call:%')
            ->get(['public_id', 'case_id', 'workflow_effect_key'])
            ->keyBy(fn (Task $task) => Str::before(Str::after((string) $task->workflow_effect_key, 'overdue-call:'), ':'));

        return $invoices
            ->map(function (Invoice $invoice) use ($viewer, $legacySent, $callTaskMap) {
                $row = InvoiceRowData::fromModel($invoice, $legacySent);
                $overdueDays = $row->overdueDays ?? 0;

                $reminderState = match (true) {
                    $row->sentOn === null && ! $row->imported => 'unsent',
                    $row->reminderEscalatedAt !== null => 'escalated',
                    $row->secondReminderSentAt !== null => 'second_sent',
                    $row->firstReminderSentAt !== null => 'first_sent',
                    $row->legacyReminded => 'legacy',
                    default => 'unreminded',
                };

                $detail = match ($reminderState) {
                    'unsent' => __('dashboard.reminderInvoiceUnsent'),
                    'escalated' => __('dashboard.reminderEscalated'),
                    'second_sent' => __('dashboard.reminderSecondSent'),
                    'first_sent' => __('dashboard.reminderFirstSent'),
                    'legacy' => __('dashboard.reminderLegacySent'),
                    default => __('dashboard.reminderNotSent'),
                };

                $rate = $invoice->installments->first(fn (PaymentInstallment $item) => $item->isLate() && ! $item->isCancelled());
                $rateLabel = $rate !== null ? PaymentPlanData::labelForInstallment($rate) : null;
                $who = $this->safeRecipientLabel($invoice);
                $amountText = $this->money($row->overdueAmount);
                $title = $who !== null
                    ? trim(($rateLabel ? "{$rateLabel} " : '')."{$amountText} von {$who}")
                    : trim(($rateLabel ? "{$rateLabel} " : '')."{$amountText} ({$invoice->number})");

                $existingCallTask = $callTaskMap->get($invoice->public_id);
                $canCallTask = $invoice->case !== null
                    ? $viewer->can('manageTasks', $invoice->case)
                    : $viewer->can('create', Task::class);

                return [
                    'kind' => 'overdue_invoice',
                    'key' => "inv:{$invoice->public_id}",
                    'title' => $title,
                    'overdueDays' => $overdueDays,
                    'amount' => $row->overdueAmount,
                    'reminderState' => $reminderState,
                    'detail' => $detail,
                    'invoice' => $row->toArray(),
                    'canCallTask' => $canCallTask,
                    'hasCallTask' => $existingCallTask !== null,
                    'callTaskHref' => $existingCallTask === null
                        ? null
                        : ($invoice->case !== null ? "/auftraege/{$invoice->case->public_id}/aufgaben" : '/aufgaben'),
                    'href' => "/rechnungen/{$invoice->public_id}",
                ];
            })
            ->sortByDesc('overdueDays')
            ->values();
    }

    private function safeRecipientLabel(Invoice $invoice): ?string
    {
        if ($invoice->contact !== null && ! $invoice->contact->isDsgvoErased()) {
            return $invoice->contact->name;
        }

        if ($invoice->case !== null) {
            $active = $invoice->case->contacts->first(fn (Contact $contact) => ! $contact->isDsgvoErased());

            return $active?->name ?? $invoice->case->name;
        }

        return null;
    }

    /** @return Collection<int, array<string, mixed>> */
    private function openInquiryItems(User $viewer, CarbonImmutable $now): Collection
    {
        if (! $viewer->can(Capability::ViewAllCases->value)) {
            return collect();
        }

        $unansweredGroup = collect($this->leads->groups())->firstWhere('key', 'unbeantwortet');
        $cards = collect($unansweredGroup['rows'] ?? []);

        if ($cards->isEmpty()) {
            return collect();
        }

        $caseMap = ClientCase::query()
            ->whereIn('public_id', $cards->pluck('id')->all())
            ->with(['primaryShoot', 'lead'])
            ->get()
            ->keyBy('public_id');

        $canManageMessages = $viewer->can(Capability::ManageMessages->value)
            && $viewer->can(Capability::ManageLeads->value);

        return $cards
            ->map(function ($card) use ($caseMap, $canManageMessages, $now) {
                /** @var ClientCase|null $case */
                $case = $caseMap->get($card->id);
                $conflicts = collect($card->conflicts ?? []);
                $hasConflict = $conflicts->isNotEmpty();
                $date = $case?->primaryShoot?->date?->format('d.m.Y');
                $type = $case?->typeLabel();

                $hasBookedConflict = $conflicts->contains(
                    fn (DateConflictData $conflict) => $conflict->booked || $conflict->source !== 'shoot',
                );

                $statusPart = match (true) {
                    $date === null => null,
                    $hasBookedConflict => __('dashboard.dateConflictBooked'),
                    $hasConflict => __('dashboard.dateConflictCompeting'),
                    default => __('dashboard.dateFree'),
                };

                $detail = collect([
                    $date !== null ? trim(($type ? "{$type} am " : 'Termin am ').$date) : $type,
                    $statusPart,
                ])->filter()->implode(', ');

                $enteredAt = $case?->lead?->stage_entered_at;
                $waiting = $enteredAt !== null
                    ? max(0, (int) $enteredAt->copy()->setTimezone($now->timezone)->startOfDay()->diffInDays($now->startOfDay()))
                    : (int) $card->daysInStage;
                $name = $card->names;
                $isPluralSubject = str_contains($name, '&') || str_contains($name, ',') || preg_match('/\bund\b/i', $name) === 1;
                $waitingKey = $isPluralSubject ? 'dashboard.inquiryWaitingPlural' : 'dashboard.inquiryWaitingSingular';

                return [
                    'kind' => 'inquiry',
                    'key' => "lead:{$card->id}",
                    'caseId' => $card->id,
                    'title' => $waiting > 0
                        ? trans_choice($waitingKey, $waiting, ['name' => $name, 'count' => $waiting])
                        : $name,
                    'waitingDays' => $waiting,
                    'hasConflict' => $hasConflict,
                    'detail' => $detail,
                    'canReply' => $canManageMessages,
                    'href' => "/anfragen/{$card->id}",
                ];
            })
            ->sort(function (array $a, array $b) {
                if ($a['hasConflict'] !== $b['hasConflict']) {
                    return $a['hasConflict'] ? -1 : 1;
                }

                return $b['waitingDays'] <=> $a['waitingDays'];
            })
            ->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function acceptedQuoteItems(User $viewer): Collection
    {
        if (! $viewer->can(Capability::ViewAllCases->value)) {
            return collect();
        }

        $cases = ClientCase::query()
            ->whereIn('cases.id', $this->inPlayCases($viewer))
            ->whereHas('quotes', fn (Builder $q) => $q->own()->where('status', QuoteStatus::Accepted))
            ->with([
                'primaryShoot',
                'quotes' => fn ($q) => $q->own()->where('status', QuoteStatus::Accepted)->with('items')->latest('accepted_at')->latest('id'),
            ])
            ->get();

        return $cases
            ->map(function (ClientCase $case) use ($viewer) {
                $quote = $case->quotes->first();
                if ($quote === null) {
                    return null;
                }

                $amount = $quote->gross();
                $date = $case->primaryShoot?->date?->format('d.m.Y');
                $detail = collect([
                    $this->money($amount),
                    $date !== null ? "Termin am {$date}" : null,
                ])->filter()->implode(', ');

                return [
                    'kind' => 'accepted_quote',
                    'key' => "book:{$case->public_id}",
                    'caseId' => $case->public_id,
                    'title' => "{$case->name}, Angebot angenommen",
                    'amount' => $amount,
                    'detail' => $detail,
                    'canBook' => $viewer->can('book', $case),
                    'href' => "/anfragen/{$case->public_id}",
                    '_sort' => $quote->accepted_at?->getTimestamp() ?? 0,
                ];
            })
            ->filter()
            ->sortBy('_sort')
            ->map(fn (array $item) => collect($item)->except('_sort')->all())
            ->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function expiringQuoteItems(User $viewer, string $today): Collection
    {
        $end = CarbonImmutable::parse($today)->addDays(self::EXPIRING_QUOTE_DAYS)->toDateString();

        $quotes = Quote::query()
            ->own()
            ->where('status', QuoteStatus::Sent)
            ->whereNotNull('valid_until')
            ->whereDate('valid_until', '>=', $today)
            ->whereDate('valid_until', '<=', $end)
            ->whereIn('case_id', $this->inPlayCases($viewer))
            ->with(['case', 'items'])
            ->orderBy('valid_until')
            ->orderBy('id')
            ->get();

        return $quotes->map(function (Quote $quote) use ($viewer) {
            $nudges = $this->quoteNudgeCount($quote->case_id);
            $amount = $quote->gross();
            $validLabel = $quote->valid_until->format('d.m.');
            $detail = $nudges > 0
                ? $this->money($amount).', '.trans_choice('dashboard.remindedTimes', $nudges, ['count' => $nudges])
                : $this->money($amount);

            $canFollowUp = $viewer->can('manageQuotes', $quote->case);

            return [
                'kind' => 'expiring_quote',
                'key' => "quote:{$quote->public_id}",
                'quoteId' => $quote->public_id,
                'title' => "Angebot {$quote->case->name} endet am {$validLabel}",
                'validUntil' => $quote->valid_until->format('Y-m-d'),
                'amount' => $amount,
                'nudges' => $nudges,
                'detail' => $detail,
                'canFollowUp' => $canFollowUp,
                'href' => $canFollowUp ? "/angebote/{$quote->public_id}/nachfassen" : "/angebote/{$quote->public_id}",
            ];
        })->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function todayTaskItems(User $viewer, string $today): Collection
    {
        return $this->visibleTasksQuery($viewer)
            ->whereNotNull('due_on')
            ->whereDate('due_on', '<=', $today)
            ->orderBy('due_on')
            ->orderBy('id')
            ->with(['case', 'contact', 'assignee'])
            ->get()
            ->map(function (Task $task) use ($viewer, $today) {
                $row = TaskRowData::fromTask($task);
                $dueDate = $task->due_on->format('Y-m-d');
                $subject = $task->case?->name ?? ($task->contact && ! $task->contact->isDsgvoErased() ? $task->contact->name : null);
                $dueText = $dueDate < $today
                    ? 'überfällig seit '.$task->due_on->format('d.m.')
                    : 'heute fällig';

                $detail = collect([$subject, $dueText])->filter()->implode(', ');
                $href = $task->case !== null
                    ? "/auftraege/{$task->case->public_id}/aufgaben"
                    : ($task->contact !== null && ! $task->contact->isDsgvoErased() && $viewer->can('update', $task->contact)
                        ? "/kontakte/{$task->contact->public_id}"
                        : '/aufgaben');

                return [
                    'kind' => 'task',
                    'key' => "task:{$task->public_id}",
                    'title' => $task->title,
                    'detail' => $detail,
                    'task' => $row->toArray(),
                    'canComplete' => $viewer->can('update', $task),
                    'href' => $href,
                ];
            })
            ->values();
    }

    /**
     * Contributors without ViewAllCases only see tasks on their crewed cases
     * plus studio tasks explicitly assigned to them.
     *
     * @return Builder<Task>
     */
    private function visibleTasksQuery(User $viewer): Builder
    {
        $query = Task::query()->open();

        if ($viewer->can(Capability::ViewAllCases->value)) {
            return $query->visibleTo($viewer);
        }

        return $query->where(fn (Builder $q) => $q
            ->whereIn('case_id', $this->visibleCases($viewer))
            ->orWhere(fn (Builder $studio) => $studio->whereNull('case_id')->where('assignee_id', $viewer->id)));
    }

    /** @return list<array{key: string, kind: string, title: string, subtitle: string, href: string, count: ?int}> */
    private function sinceYesterday(User $viewer, CarbonImmutable $now): array
    {
        $sinceLocal = $now->subDay()->startOfDay();
        $sinceUtc = $sinceLocal->utc();
        $sinceDate = $sinceLocal->toDateString();
        $visible = $this->visibleCases($viewer);
        $canSeeMoney = $viewer->can(Capability::ManageContracts->value);

        $entries = collect();

        if ($canSeeMoney) {
            $paid = PaymentInstallment::query()
                ->own()
                ->whereIn('status', [PaymentInstallmentStatus::Paid, PaymentInstallmentStatus::Partial])
                ->whereNull('cancelled_at')
                ->whereNotNull('paid_on')
                ->whereDate('paid_on', '>=', $sinceDate)
                ->where(fn (Builder $q) => $q
                    ->whereHas('plan', fn (Builder $plan) => $plan->whereIn('case_id', $visible))
                    ->orWhereHas('invoice', fn (Builder $inv) => $inv
                        ->whereNull('cancelled_at')
                        ->where(fn (Builder $w) => $w
                            ->whereIn('case_id', $visible)
                            ->when($viewer->can(Capability::ViewAllCases->value), fn (Builder $free) => $free->orWhereNull('case_id')))))
                ->with(['plan.case', 'invoice.case', 'invoice.contact'])
                ->latest('updated_at')
                ->limit(self::SINCE_YESTERDAY_LIMIT)
                ->get();

            foreach ($paid as $rate) {
                $case = $rate->case();
                if (($case === null && $rate->invoice === null) || $rate->effectivePaidAmount() <= 0) {
                    continue;
                }

                $subtitle = $case?->name
                    ?? ($rate->invoice !== null ? ($this->safeRecipientLabel($rate->invoice) ?? $rate->invoice->number) : '');

                $entries->push([
                    'key' => "pay:{$rate->public_id}",
                    'kind' => 'payment',
                    'title' => $this->money($rate->effectivePaidAmount()).' eingegangen',
                    'subtitle' => $subtitle,
                    'href' => $rate->invoice !== null ? "/rechnungen/{$rate->invoice->public_id}" : "/auftraege/{$case->public_id}/angebote",
                    'count' => null,
                    '_at' => $rate->updated_at?->getTimestamp() ?? $rate->paid_on->getTimestamp(),
                ]);
            }
        }

        $forms = FormInstance::query()
            ->whereIn('case_id', $visible)
            ->whereNotNull('submitted_at')
            ->where('submitted_at', '>=', $sinceUtc)
            ->with('case')
            ->latest('submitted_at')
            ->limit(self::SINCE_YESTERDAY_LIMIT)
            ->get();

        foreach ($forms as $form) {
            $entries->push([
                'key' => "form:{$form->public_id}",
                'kind' => 'form',
                'title' => 'Fragebogen ausgefüllt',
                'subtitle' => $form->case->name,
                'href' => "/auftraege/{$form->case->public_id}/frageboegen",
                'count' => null,
                '_at' => $form->submitted_at->getTimestamp(),
            ]);
        }

        $canManageMediaGlobal = $viewer->can(Capability::ManageShoots->value);

        $favorites = AssetFavorite::query()
            ->where('asset_favorites.created_at', '>=', $sinceUtc)
            ->join('gallery_versions', 'gallery_versions.id', '=', 'asset_favorites.gallery_version_id')
            ->join('galleries', 'galleries.id', '=', 'gallery_versions.gallery_id')
            ->leftJoin('cases', 'cases.id', '=', 'galleries.case_id')
            ->where(fn (Builder $q) => $q
                ->whereIn('galleries.case_id', $visible)
                ->when($canManageMediaGlobal && $viewer->can(Capability::ViewAllCases->value), fn (Builder $w) => $w->orWhereNull('galleries.case_id')))
            ->groupBy('galleries.id', 'galleries.public_id', 'galleries.title', 'cases.public_id')
            ->selectRaw('galleries.public_id, galleries.title, cases.public_id as case_public_id, count(*) as fav_count, max(asset_favorites.created_at) as last_at')
            ->orderByDesc('last_at')
            ->limit(self::SINCE_YESTERDAY_LIMIT)
            ->get();

        foreach ($favorites as $fav) {
            $href = $canManageMediaGlobal
                ? "/galerien/{$fav->public_id}"
                : ($fav->case_public_id !== null ? "/auftraege/{$fav->case_public_id}/galerien" : null);
            if ($href === null) {
                continue;
            }

            $count = (int) $fav->fav_count;
            $entries->push([
                'key' => "fav:{$fav->public_id}",
                'kind' => 'favorites',
                'title' => trans_choice('dashboard.favoritesMarked', $count, ['count' => $count]),
                'subtitle' => (string) $fav->title,
                'href' => $href,
                'count' => $count,
                '_at' => CarbonImmutable::parse((string) $fav->last_at)->getTimestamp(),
            ]);
        }

        $selections = GalleryList::query()
            ->whereNotNull('sent_at')
            ->where('sent_at', '>=', $sinceUtc)
            ->whereHas('gallery', fn (Builder $g) => $g
                ->whereIn('case_id', $visible)
                ->when($canManageMediaGlobal && $viewer->can(Capability::ViewAllCases->value), fn (Builder $w) => $w->orWhereNull('case_id')))
            ->with('gallery.case')
            ->latest('sent_at')
            ->limit(self::SINCE_YESTERDAY_LIMIT)
            ->get();

        foreach ($selections as $list) {
            $href = $viewer->can('manageMedia', $list->gallery)
                ? "/galerien/{$list->gallery->public_id}/auswahl"
                : ($list->gallery->case !== null ? "/auftraege/{$list->gallery->case->public_id}/galerien" : null);
            if ($href === null) {
                continue;
            }

            $entries->push([
                'key' => "list:{$list->public_id}",
                'kind' => 'selection',
                'title' => 'Auswahl eingereicht',
                'subtitle' => $list->gallery->title ?: ($list->gallery->case?->name ?? ''),
                'href' => $href,
                'count' => null,
                '_at' => $list->sent_at->getTimestamp(),
            ]);
        }

        $documents = DocumentView::query()
            ->where('counts', true)
            ->where('viewed_at', '>=', $sinceUtc)
            ->where(function (Builder $query) use ($visible, $canSeeMoney) {
                $query->whereHas('quote', fn (Builder $q) => $q->whereIn('case_id', $visible))
                    ->orWhereHas('contract', fn (Builder $c) => $c->whereIn('case_id', $visible))
                    ->orWhereHas('formInstance', fn (Builder $f) => $f->whereIn('case_id', $visible));

                if ($canSeeMoney) {
                    $query->orWhereHas('invoice', fn (Builder $i) => $i->whereIn('case_id', $visible));
                }
            })
            ->with(['quote.case', 'invoice.case', 'contract.case', 'formInstance.case'])
            ->latest('viewed_at')
            ->limit(self::SINCE_YESTERDAY_LIMIT * 2)
            ->get()
            ->unique(fn (DocumentView $view) => match (true) {
                $view->quote_id !== null => "q:{$view->quote_id}",
                $view->invoice_id !== null => "i:{$view->invoice_id}",
                $view->contract_id !== null => "c:{$view->contract_id}",
                default => "f:{$view->form_instance_id}",
            });

        foreach ($documents as $view) {
            $mapped = match (true) {
                $view->quote !== null => [
                    'key' => "doc:q:{$view->quote->public_id}",
                    'title' => __('activity.quote.viewed'),
                    'subtitle' => $view->quote->case->name,
                    'href' => "/angebote/{$view->quote->public_id}",
                ],
                $view->invoice !== null => [
                    'key' => "doc:i:{$view->invoice->public_id}",
                    'title' => __('activity.invoice.viewed'),
                    'subtitle' => $view->invoice->case?->name ?? $view->invoice->number,
                    'href' => "/rechnungen/{$view->invoice->public_id}",
                ],
                $view->contract !== null => [
                    'key' => "doc:c:{$view->contract->public_id}",
                    'title' => __('activity.contract.viewed'),
                    'subtitle' => $view->contract->case->name,
                    'href' => "/auftraege/{$view->contract->case->public_id}/vertrag",
                ],
                default => [
                    'key' => "doc:f:{$view->formInstance->public_id}",
                    'title' => __('activity.form_instance.viewed'),
                    'subtitle' => $view->formInstance->case->name,
                    'href' => "/auftraege/{$view->formInstance->case->public_id}/frageboegen",
                ],
            };

            $entries->push([
                ...$mapped,
                'kind' => 'document_view',
                'count' => null,
                '_at' => $view->viewed_at->getTimestamp(),
            ]);
        }

        $galleryViews = GalleryView::query()
            ->whereDate('viewed_on', '>=', $sinceDate)
            ->whereHas('gallery', fn (Builder $g) => $g->whereIn('case_id', $visible))
            ->with('gallery.case')
            ->orderByDesc('viewed_on')
            ->limit(self::SINCE_YESTERDAY_LIMIT * 2)
            ->get()
            ->unique('gallery_id');

        foreach ($galleryViews as $view) {
            $href = $viewer->can('manageMedia', $view->gallery)
                ? "/galerien/{$view->gallery->public_id}"
                : ($view->gallery->case !== null ? "/auftraege/{$view->gallery->case->public_id}/galerien" : null);
            if ($href === null) {
                continue;
            }

            $entries->push([
                'key' => "gview:{$view->gallery->public_id}",
                'kind' => 'gallery_view',
                'title' => __('activity.gallery.viewed'),
                'subtitle' => $view->gallery->title ?: ($view->gallery->case?->name ?? ''),
                'href' => $href,
                'count' => null,
                '_at' => $view->viewed_on->getTimestamp(),
            ]);
        }

        $milestones = AuditLog::query()
            ->whereIn('case_id', $visible)
            ->whereIn('event', ['quote.accepted', 'contract.signed', 'lead.captured'])
            ->where('created_at', '>=', $sinceUtc)
            ->latest('created_at')
            ->limit(self::SINCE_YESTERDAY_LIMIT)
            ->get();

        if ($milestones->isNotEmpty()) {
            $casesById = ClientCase::query()
                ->whereIn('id', $milestones->pluck('case_id')->unique())
                ->get(['id', 'public_id', 'name'])
                ->keyBy('id');

            foreach ($milestones as $log) {
                $case = $casesById->get($log->case_id);
                if ($case === null) {
                    continue;
                }

                $title = match ($log->event) {
                    'quote.accepted' => 'Angebot angenommen',
                    'contract.signed' => 'Vertrag unterschrieben',
                    default => 'Neue Anfrage',
                };

                $entries->push([
                    'key' => "audit:{$log->public_id}",
                    'kind' => 'activity',
                    'title' => $title,
                    'subtitle' => $case->name,
                    'href' => $log->event === 'lead.captured' ? "/anfragen/{$case->public_id}" : "/auftraege/{$case->public_id}",
                    'count' => null,
                    '_at' => $log->created_at->getTimestamp(),
                ]);
            }
        }

        return $entries
            ->sortByDesc('_at')
            ->take(self::SINCE_YESTERDAY_LIMIT)
            ->map(fn (array $row) => collect($row)->except('_at')->all())
            ->values()
            ->all();
    }

    /** @return list<array{date: string, items: list<array{key: string, title: string, time: ?string, href: string}>}> */
    private function thisWeek(User $viewer, CarbonImmutable $now): array
    {
        $from = $now->addDay()->toDateString();
        $to = $now->addDays(6)->toDateString();
        $visible = $this->visibleCases($viewer);

        $rows = collect();

        $shoots = Shoot::query()
            ->with('case')
            ->whereIn('case_id', (clone $visible)->booked())
            ->uncancelled()
            ->whereNotNull('date')
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $to)
            ->orderBy('date')
            ->orderByRaw('call_time is null, call_time, id')
            ->get();

        foreach ($shoots as $shoot) {
            $rows->push([
                'date' => $shoot->date->format('Y-m-d'),
                'key' => "wshoot:{$shoot->public_id}",
                'title' => $shoot->title(),
                'time' => $shoot->call_time === null ? null : substr((string) $shoot->call_time, 0, 5),
                'href' => "/auftraege/{$shoot->case->public_id}/shootings",
            ]);
        }

        $tasks = $this->visibleTasksQuery($viewer)
            ->whereNotNull('due_on')
            ->whereDate('due_on', '>=', $from)
            ->whereDate('due_on', '<=', $to)
            ->with(['case', 'contact'])
            ->orderBy('due_on')
            ->orderBy('id')
            ->get();

        foreach ($tasks as $task) {
            $href = $task->case !== null
                ? "/auftraege/{$task->case->public_id}/aufgaben"
                : ($task->contact !== null && ! $task->contact->isDsgvoErased() && $viewer->can('update', $task->contact)
                    ? "/kontakte/{$task->contact->public_id}"
                    : '/aufgaben');

            $rows->push([
                'date' => $task->due_on->format('Y-m-d'),
                'key' => "wtask:{$task->public_id}",
                'title' => $task->title,
                'time' => null,
                'href' => $href,
            ]);
        }

        $quotes = Quote::query()
            ->own()
            ->where('status', QuoteStatus::Sent)
            ->whereNotNull('valid_until')
            ->whereDate('valid_until', '>=', $from)
            ->whereDate('valid_until', '<=', $to)
            ->whereIn('case_id', $this->inPlayCases($viewer))
            ->with('case')
            ->orderBy('valid_until')
            ->get();

        foreach ($quotes as $quote) {
            $rows->push([
                'date' => $quote->valid_until->format('Y-m-d'),
                'key' => "wquote:{$quote->public_id}",
                'title' => "Angebot {$quote->case->name} endet",
                'time' => null,
                'href' => "/angebote/{$quote->public_id}",
            ]);
        }

        $galleries = Gallery::query()
            ->whereIn('case_id', $visible)
            ->whereNull('unpublished_at')
            ->where(fn (Builder $q) => $q
                ->whereBetween('album_deadline_on', [$from, $to])
                ->orWhereBetween('expires_at', [CarbonImmutable::parse($from, $now->timezone)->startOfDay()->utc(), CarbonImmutable::parse($to, $now->timezone)->endOfDay()->utc()]))
            ->with('case')
            ->get();

        foreach ($galleries as $gallery) {
            $canManageMedia = $viewer->can('manageMedia', $gallery);
            $fallbackHref = $gallery->case !== null ? "/auftraege/{$gallery->case->public_id}/galerien" : null;

            if ($gallery->album_deadline_on !== null && $gallery->album_deadline_on->format('Y-m-d') >= $from && $gallery->album_deadline_on->format('Y-m-d') <= $to) {
                $href = $canManageMedia ? "/galerien/{$gallery->public_id}/auswahl" : $fallbackHref;
                if ($href !== null) {
                    $rows->push([
                        'date' => $gallery->album_deadline_on->format('Y-m-d'),
                        'key' => "walbum:{$gallery->public_id}",
                        'title' => "Auswahl {$gallery->title} fällig",
                        'time' => null,
                        'href' => $href,
                    ]);
                }
            }

            $expiresDate = $gallery->expires_at?->setTimezone($now->timezone)->toDateString();
            if ($expiresDate !== null && $expiresDate >= $from && $expiresDate <= $to) {
                $href = $canManageMedia ? "/galerien/{$gallery->public_id}" : $fallbackHref;
                if ($href !== null) {
                    $rows->push([
                        'date' => $expiresDate,
                        'key' => "wgal:{$gallery->public_id}",
                        'title' => "Galerie {$gallery->title} läuft ab",
                        'time' => null,
                        'href' => $href,
                    ]);
                }
            }
        }

        $absences = Absence::query()
            ->with('user')
            ->visibleTo($viewer)
            ->whereDate('ends_on', '>=', $from)
            ->whereDate('starts_on', '<=', $to)
            ->get();

        foreach ($absences as $absence) {
            $startDay = max($from, $absence->starts_on->format('Y-m-d'));
            $rows->push([
                'date' => $startDay,
                'key' => "wabs:{$absence->public_id}",
                'title' => "{$absence->user->name} abwesend",
                'time' => null,
                'href' => '/abwesenheiten',
            ]);
        }

        return $rows
            ->groupBy('date')
            ->sortKeys()
            ->map(fn (Collection $group, string $date) => [
                'date' => $date,
                'items' => $group->map(fn (array $row) => [
                    'key' => $row['key'],
                    'title' => $row['title'],
                    'time' => $row['time'],
                    'href' => $row['href'],
                ])->values()->all(),
            ])
            ->values()
            ->all();
    }

    /** @return array{lastInquiryAt: ?string, daysSinceLastInquiry: ?int, dormantContacts: ?array{count: int, yearLabel: ?string, href: string}, freeSaturdays: list<array{date: string, href: ?string}>} */
    private function emptyPipeline(User $viewer, CarbonImmutable $now, string $timezone): array
    {
        $lastCaptured = Lead::query()->max('captured_at');
        $lastInquiry = $lastCaptured === null ? null : CarbonImmutable::parse((string) $lastCaptured)->setTimezone($timezone);
        $daysSince = $lastInquiry === null
            ? null
            : max(0, (int) $lastInquiry->startOfDay()->diffInDays($now->startOfDay()));

        $dormant = $viewer->can('viewAny', Contact::class)
            ? $this->dormantContacts->summary($timezone)
            : null;

        $freeSaturdays = [];
        if (in_array(6, StudioSettings::current()->workingDays(), true)) {
            $candidates = [];
            $cursor = $now->addDay()->startOfDay();
            while (count($candidates) < 16) {
                if ($cursor->dayOfWeekIso === 6) {
                    $candidates[] = $cursor->toDateString();
                }
                $cursor = $cursor->addDay();
            }

            $conflicts = $this->availability->forDates($candidates);
            $canSchedule = $viewer->can(Capability::ManageShoots->value);

            $freeSaturdays = collect($candidates)
                ->filter(fn (string $date) => ($conflicts[$date] ?? []) === [])
                ->take(self::FREE_SATURDAYS_LIMIT)
                ->map(fn (string $date) => [
                    'date' => $date,
                    'href' => $canSchedule ? "/shootings/neu?datum={$date}" : null,
                ])
                ->values()
                ->all();
        }

        return [
            'lastInquiryAt' => $lastInquiry?->toIso8601String(),
            'daysSinceLastInquiry' => $daysSince,
            'dormantContacts' => $dormant,
            'freeSaturdays' => $freeSaturdays,
        ];
    }

    private function quoteNudgeCount(int $caseId): int
    {
        $legacy = AutomationRun::query()
            ->whereIn('automation_rule_id', AutomationRule::query()->where('key', 'quote-follow-up')->select('id'))
            ->whereMorphedTo('anchorable', (new ClientCase)->forceFill(['id' => $caseId]))
            ->where('status', AutomationRunStatus::Sent)
            ->count();

        return $legacy + WorkflowRunLog::query()
            ->where('node_id', 'erinnerung')
            ->where('result', WorkflowStepResult::Sent)
            ->whereHas('run', fn ($run) => $run->where('case_id', $caseId)->whereHas('definition', fn ($definition) => $definition->where('key', 'angebot')))
            ->count();
    }

    private function money(int $minorUnits): string
    {
        return Number::currency(
            $minorUnits / 100,
            in: 'EUR',
            locale: 'de',
            precision: $minorUnits % 100 === 0 ? 0 : 2,
        );
    }
}

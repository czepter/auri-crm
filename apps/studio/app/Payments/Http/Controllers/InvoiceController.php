<?php

namespace App\Payments\Http\Controllers;

use App\Automation\Actions\SendFirstPaymentReminder;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Notifications\PaymentReminderMail;
use App\Catalog\Data\CatalogItemData;
use App\Catalog\Data\PackageData;
use App\Catalog\Models\CatalogItem;
use App\Catalog\Models\Package;
use App\Crm\Actions\CreateContact;
use App\Crm\Actions\CreateTask;
use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Data\CaseSuggestionData;
use App\Crm\Data\ContactSuggestionData;
use App\Crm\Data\IssuedDeepLink;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Enums\TaskAudience;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Crm\Support\MailRecipient;
use App\Documents\Actions\SeedStarterTemplates;
use App\Documents\Data\MailTemplateData;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Support\InlineHtmlSanitizer;
use App\Documents\Support\MergeFieldVocabulary;
use App\Documents\Support\OriginalDownload;
use App\Documents\Support\StarterTemplateCatalog;
use App\Enums\Capability;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Notifications\NotificationService;
use App\Notifications\Support\MailPreview;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\RecordInvoicePayment;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Actions\UndoInvoicePayment;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Data\InvoiceRowData;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\CreditNote;
use App\Payments\Models\CreditNoteDraft;
use App\Payments\Models\CreditNoteRefundAttempt;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceDraft;
use App\Payments\Models\InvoiceItem;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Notifications\CreditNoteSent;
use App\Payments\Notifications\InvoiceSent;
use App\Payments\Notifications\PaymentReminder;
use App\Payments\Screens\ReadInvoiceReminders;
use App\Payments\Support\InvoiceDocument;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\InvoiceMailRecipient;
use App\Payments\Support\InvoiceMergeData;
use App\Payments\Support\InvoicePaymentRule;
use App\Payments\Support\MergeDataSnapshot;
use App\Payments\Support\PdfFilename;
use App\Payments\Support\QuoteDeviation;
use App\Payments\Support\QuoteLines;
use App\Payments\Support\ServiceDate;
use App\Payments\Support\StoredPdf;
use App\Portal\Support\PortalSettings;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Settings\Data\StudioSettingsData;
use App\Settings\Support\StudioReadiness;
use App\Support\AuditLogger;
use App\Support\LiveUpdate;
use App\Tax\Data\TaxContext;
use App\Tax\Enums\TaxCategory;
use App\Tax\Support\TaxCalculator;
use App\Tax\Support\TaxRates;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * #480: the invoice as a document of its own — listed, issued, sent, retired
 * and credited here. Every action checks the same authority the project's
 * payment plan does; an invoice without a project needs the capability alone.
 */
class InvoiceController extends Controller
{
    public function index(Request $request): Response
    {
        self::authorizeProject(null);

        $viewer = $request->user('staff');

        $invoices = Invoice::query()
            ->where(fn ($query) => $query->whereNull('case_id')->orWhereHas('case', fn ($project) => $project->visibleTo($viewer)))
            ->with(['items', 'installments.stripeCheckoutSessions', 'installments.stripeCheckoutSettlements', 'creditNotes.stripeRefundSkippedBy', 'contact', 'case', 'views'])
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->get();

        $drafts = InvoiceDraft::query()
            ->where(fn ($query) => $query->whereNull('case_id')->orWhereHas('case', fn ($project) => $project->visibleTo($viewer)))
            ->with(['case', 'contact'])
            ->latest('updated_at')
            ->get()
            ->map(fn (InvoiceDraft $draft) => [
                'id' => $draft->public_id,
                'recipient' => $draft->contact?->name ?? $draft->payload['contact']['name'] ?? null,
                'projectName' => $draft->case?->name,
                'updatedOn' => $draft->updated_at->toDateString(),
                'dueOn' => $draft->payload['due_on'] ?? null,
                'amount' => $this->draft($draft->payload, checkPriceMode: false)->amount(),
            ]);

        $creditNoteDrafts = CreditNoteDraft::query()
            ->whereIn('invoice_id', $invoices->modelKeys())
            ->with(['invoice.items.installment', 'invoice.installments.plan', 'invoice.creditNotes', 'invoice.case.primaryShoot'])
            ->latest('updated_at')
            ->get()
            ->map(fn (CreditNoteDraft $draft): array => [
                'invoiceId' => $draft->invoice->public_id,
                'updatedOn' => $draft->updated_at->toDateString(),
                'amount' => $draft->resolvedAmount(),
            ]);

        $legacySent = ReadInvoiceReminders::legacySentMap($invoices);

        return Inertia::render('Invoices/Index', [
            'invoices' => LiveUpdate::live(InvoiceRowData::collect($invoices->map(fn (Invoice $invoice) => InvoiceRowData::fromModel($invoice, $legacySent)))),
            'drafts' => LiveUpdate::live($drafts),
            'creditNoteDrafts' => LiveUpdate::live($creditNoteDrafts),
            // The export route is gated by ManageSettings, so the years appear only for roles it lets in.
            'exportYears' => LiveUpdate::live($viewer->can(Capability::ManageSettings->value)
                ? Invoice::query()->pluck('issued_at')->map(fn ($at) => (int) $at->format('Y'))->unique()->sortDesc()->values()
                : []),
        ]);
    }

    public function show(Invoice $invoice, ReadInvoiceReminders $reminders): Response
    {
        self::authorizeProject($invoice->case);
        $invoice->loadMissing('installments');

        return Inertia::render('Invoices/Show', [
            'invoice' => LiveUpdate::live(InvoiceDetailData::fromModel($invoice, $reminders($invoice), ReadInvoiceReminders::legacySentMap(collect([$invoice])))),
            'hasCreditNoteDraft' => $invoice->creditNoteDraft()->exists(),
        ]);
    }

    public function create(
        Request $request,
        RenderInvoicePdf $render,
        SeedStarterTemplates $seed,
        StudioReadiness $readiness,
        ?InvoiceDraft $draft = null,
    ): Response {
        self::authorizeProject(null);

        // Die Rechnungsvorlage entsteht hier statt beim Abschluss des
        // Assistenten: erst jetzt steht fest, ob sie eine USt.-Zeile trägt.
        // SeedStarterTemplates dedupliziert über Typ und Name, ein zweiter
        // Aufruf schreibt also nichts.
        $seed(
            StarterTemplateCatalog::invoiceDefaults(StudioSettings::current()->vat_mode),
            $request->user('staff'),
            StudioSettings::current()->client_register,
        );

        $viewer = $request->user('staff');

        // The Schnellwahl: every rate still to be billed, keyed by project.
        $plans = PaymentPlan::query()
            ->whereNull('settled_at')
            ->whereHas('installments', fn ($query) => $query->whereNull('invoice_id')->whereNull('cancelled_at'))
            ->whereHas('case', fn ($query) => $query->visibleTo($viewer))
            ->with(['installments.invoice.installments', 'case'])
            ->get();

        $rates = $plans->mapWithKeys(fn (PaymentPlan $plan) => [
            $plan->case->public_id => collect(PaymentPlanData::fromModel($plan)->installments)
                ->filter(fn ($row) => $row->invoiceNumber === null && $row->status !== 'cancelled')
                ->map(function ($row) use ($plan) {
                    $model = $plan->installments->firstWhere('public_id', $row->id);

                    return [
                        'id' => $row->id,
                        'label' => $row->label,
                        'amount' => $row->amount,
                        'net' => $row->amount - (new TaxCalculator)->vatFromGross($row->amount, TaxContext::for(now())->rate(TaxCategory::Standard)),
                        'dueOn' => $row->dueOn,
                        'unclear' => $row->unclear,
                        'quoteId' => $model?->assignedQuote()?->public_id,
                        'doubleBilling' => $row->doubleBilling,
                    ];
                })
                ->values(),
        ]);

        // What the search offers before anyone types: the projects with a rate
        // still open, which is the invoice someone came here to write.
        $billable = $plans
            ->filter(fn (PaymentPlan $plan) => $rates[$plan->case->public_id]->isNotEmpty())
            ->map(fn (PaymentPlan $plan) => CaseSuggestionData::fromModel($plan->case))
            ->values();

        $projectId = $draft === null ? $request->query('projekt') : $draft->case?->public_id;
        $project = $projectId === null
            ? null
            : ClientCase::query()->visibleTo($viewer)->where('public_id', $projectId)->first();

        return Inertia::render('Invoices/Create', [
            'rates' => $rates,
            ...$this->quotePositions($this->acceptedQuotes($viewer)),
            'billable' => $billable,
            'project' => $project === null ? null : CaseSuggestionData::fromModel($project),
            'packages' => PackageData::collect(Package::active()->with('items')->orderBy('name')->get()),
            'catalogItems' => CatalogItemData::collect(CatalogItem::query()->orderBy('title')->get()),
            'serviceDates' => $billable->pluck('id')->when($project, fn ($ids) => $ids->push($project->public_id))
                ->mapWithKeys(fn (string $id) => [$id => app(ServiceDate::class)->known(ClientCase::query()->where('public_id', $id)->first())?->toDateString()])
                ->filter(),
            'vatSettings' => [
                'mode' => StudioSettings::current()->vat_mode,
                'rate' => TaxContext::for(now())->rate(TaxCategory::Standard),
                'note' => StudioSettings::current()->vat_note,
            ],
            // The invoice template's prose: the starting point for this
            // invoice's own letter, merge fields left for the render.
            'intro' => InlineHtmlSanitizer::letter($render->currentTemplate(DocumentTemplateType::Invoice)?->body) ?? '',
            'studioSettings' => StudioSettingsData::current(),
            // Was IssueInvoice beim Ausstellen ohnehin verlangt, steht hier
            // vor dem Formular statt hinter dem Absenden.
            'missingInvoiceData' => $readiness->missingForInvoice(),
            'firstInvoice' => ! Invoice::query()->own()->exists(),
            'draft' => $draft === null ? null : [
                'id' => $draft->public_id,
                'payload' => InlineHtmlSanitizer::letterPayload($draft->payload),
                'contact' => $draft->contact === null ? null : ContactSuggestionData::fromModel($draft->contact->loadCount('cases')),
            ],
        ]);
    }

    public function showDraft(
        Request $request,
        InvoiceDraft $draft,
        RenderInvoicePdf $render,
        SeedStarterTemplates $seed,
        StudioReadiness $readiness,
    ): Response {
        self::authorizeProject($draft->case);

        return $this->create($request, $render, $seed, $readiness, $draft);
    }

    public function storeDraft(Request $request): RedirectResponse
    {
        self::authorizeProject(null);

        $draft = InvoiceDraft::create([...$this->draftAttributes($request), 'created_by' => $request->user('staff')->id]);

        return redirect("/rechnungen/entwuerfe/{$draft->public_id}")->with('status', __('payments.draftSaved'));
    }

    public function updateDraft(Request $request, InvoiceDraft $draft): RedirectResponse
    {
        self::authorizeProject($draft->case);

        $draft->update($this->draftAttributes($request));

        return back()->with('status', __('payments.draftSaved'));
    }

    public function destroyDraft(InvoiceDraft $draft): RedirectResponse
    {
        self::authorizeProject($draft->case);

        $draft->delete();

        return redirect('/rechnungen');
    }

    /** @return array{payload: array<string, mixed>, case_id: ?int, contact_id: ?int} */
    private function draftAttributes(Request $request): array
    {
        $validated = InlineHtmlSanitizer::letterPayload($request->validate($this->rules()));
        $project = $this->case($validated);
        QuoteLines::refuse($validated);

        return [
            'payload' => $validated,
            'case_id' => $project?->id,
            'contact_id' => isset($validated['contact_id'])
                ? Contact::query()->where('public_id', $validated['contact_id'])->firstOrFail()->id
                : null,
        ];
    }

    /**
     * The latest accepted quote of each visible project.
     *
     * @return EloquentCollection<int, Quote>
     */
    private function acceptedQuotes($viewer): EloquentCollection
    {
        return Quote::query()
            ->own()
            ->where('status', QuoteStatus::Accepted)
            ->whereHas('case', fn ($project) => $project->visibleTo($viewer))
            ->with(['items', 'case'])
            ->orderBy('accepted_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * The booked lines of each visible project's accepted quotes that no
     * standing invoice carries yet, keyed by project, with what the form says
     * about them: per quote where more than one offers lines. ponytail: every
     * visible project, not just the ones with an open rate — add a lookup when
     * that list grows past what a form should be sent.
     *
     * @param  EloquentCollection<int, Quote>  $quotes
     * @return array<string, Collection<string, mixed>>
     */
    private function quotePositions(EloquentCollection $quotes): array
    {
        $lines = QuoteLines::unbilled($quotes);
        $positions = ['quoteLines' => collect(), 'quoteNotices' => collect(), 'quoteGap' => collect(), 'quoteOffers' => collect(), 'quoteBilling' => collect()];
        $notice = fn (Quote $quote) => $quote->hasSlider() ? QuoteLines::notice($quote) : null;

        foreach ($quotes->toBase()->groupBy(fn (Quote $quote) => $quote->case->public_id, preserveKeys: true) as $project => $accepted) {
            $positions['quoteBilling'][$project] = $accepted->map(function (Quote $quote): array {
                $summary = QuoteLines::billingSummary($quote);

                return [
                    'id' => $quote->public_id,
                    'number' => $quote->number,
                    'gross' => $summary['gross'],
                    'freeBilled' => $summary['freeBilled'],
                    'planInvoiced' => $summary['planInvoiced'],
                    'planScheduled' => $summary['planScheduled'],
                    'planTotal' => $summary['planTotal'],
                    'alreadyBilled' => $summary['alreadyBilled'],
                ];
            })->values();

            $offering = $accepted->filter(fn (Quote $quote, int $key) => $lines[$key]->isNotEmpty());
            // Quotes of one project may differ in rate, so their lines name it.
            $several = $accepted->count() > 1;

            if ($offering->isNotEmpty()) {
                $positions['quoteLines'][$project] = $offering->flatMap(fn (Quote $quote, int $key) => $lines[$key]->map(fn (array $line) => [
                    ...$line,
                    'quoteId' => $quote->public_id,
                    'vatRate' => $several && $quote->vat_mode === 'standard' ? $line['vatRate'] ?? (int) $quote->vat_rate : $line['vatRate'],
                ]))->values();
            }

            if ($offering->count() > 1) {
                $positions['quoteOffers'][$project] = $offering->map(fn (Quote $quote) => [
                    'id' => $quote->public_id,
                    'number' => $quote->number,
                    'gross' => $quote->gross(),
                    'notice' => $notice($quote),
                    'gap' => QuoteLines::gap($quote),
                ])->values();

                continue;
            }

            $only = $offering->first() ?? $accepted->last();

            foreach (['quoteNotices' => $notice($only), 'quoteGap' => QuoteLines::gap($only)] as $key => $value) {
                if ($value !== null) {
                    $positions[$key][$project] = $value;
                }
            }
        }

        return $positions;
    }

    public function store(Request $request, IssueInvoice $issue, CreateContact $createContact): RedirectResponse
    {
        self::authorizeProject(null);

        $validated = $request->validate([
            ...$this->rules(),
            'issued_on' => [...$this->rules()['issued_on'], $this->notBeforeLatestInvoice(...)],
            'draft_id' => ['nullable', 'string'],
            'contact.name' => ['required_without_all:contact_id,case_id', 'nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.title' => ['required', 'string', 'max:255'],
        ]);

        $project = $this->case($validated);
        QuoteLines::refuse($validated);
        $contact = match (true) {
            isset($validated['contact_id']) => Contact::query()->where('public_id', $validated['contact_id'])->firstOrFail(),
            isset($validated['contact']['name']) => $createContact(array_filter($validated['contact'], fn ($value) => $value !== null)),
            default => $project?->primaryContact(),
        };

        $draft = isset($validated['draft_id'])
            ? InvoiceDraft::query()->where('public_id', $validated['draft_id'])->first()
            : null;
        self::authorizeProject($draft?->case);

        $invoice = $issue->positions(
            $contact,
            $project,
            $this->positions($validated, strict: true),
            $validated['due_on'] ?? null,
            [
                'issued_on' => $validated['issued_on'] ?? null,
                'service_on' => $validated['service_on'] ?? null,
                'intro' => InlineHtmlSanitizer::letter($validated['intro'] ?? null),
                'outro' => InlineHtmlSanitizer::letter($validated['outro'] ?? null),
                'discount_type' => $validated['discount_type'] ?? null,
                'discount_value' => $validated['discount_value'] ?? null,
                'prices_include_vat' => isset($validated['prices_include_vat']) ? (bool) $validated['prices_include_vat'] : null,
            ],
            $request->user('staff'),
        );

        if ($draft !== null) {
            // The live update from the issue lands after the delete; the tab still on the draft URL reloads it.
            cache()->put("invoice-draft-issued:{$draft->public_id}", $invoice->public_id, now()->addMinutes(10));
            $draft->delete();
        }

        return redirect("/rechnungen/{$invoice->public_id}/versenden");
    }

    /** Invoice numbers run on in sequence, so their dates must not run backwards. */
    public static function notBeforeLatestInvoice(string $attribute, mixed $value, \Closure $fail): void
    {
        $latest = Invoice::query()->own()->orderByDesc('issued_at')->first()?->issued_at;

        if ($latest !== null && $value !== null && Carbon::parse($value)->startOfDay()->lt($latest->startOfDay())) {
            $fail(__('payments.issuedBeforeLatest', ['date' => $latest->format('d.m.Y')]));
        }
    }

    /**
     * The sheet the create screen shows beside the form: an unsaved invoice
     * rendered through the same RenderInvoicePdf the issued one takes.
     * Every field optional, since the form posts on each debounced keystroke.
     * Nothing is written and no number drawn.
     */
    public function preview(
        Request $request,
        RenderInvoicePdf $render,
        InvoiceMergeData $mergeData,
    ): HttpResponse|JsonResponse {
        self::authorizeProject(null);

        $validated = $request->validate([...$this->rules(), 'format' => ['nullable', 'in:pdf,portal,mail,figures']]);

        // The form keeps its figures while it says what is wrong with the price mode.
        if (($validated['format'] ?? null) === 'figures') {
            return response()->json($mergeData->editorFigures($this->draft($validated, checkPriceMode: false)));
        }

        $invoice = $this->draft($validated);

        return match ($validated['format'] ?? 'pdf') {
            'portal' => response()->json(
                InvoiceDocument::forInvoice($invoice, $mergeData->forInvoice($invoice))->page(),
            ),
            'mail' => response(MailPreview::html(
                new InvoiceSent($invoice, '', InvoiceSent::defaultMessage($invoice)),
                $invoice->contact ?? (object) [],
            ), 200, ['Content-Type' => 'text/html']),
            default => response($render->forInvoice($invoice), 200, ['Content-Type' => 'text/html']),
        };
    }

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'contact_id' => ['nullable', 'string'],
            'contact.name' => ['nullable', 'string', 'max:255'],
            'contact.email' => ['nullable', 'email', 'max:255'],
            'contact.street' => ['nullable', 'string', 'max:255'],
            'contact.postcode' => ['nullable', 'string', 'max:20'],
            'contact.city' => ['nullable', 'string', 'max:255'],
            'case_id' => ['nullable', 'string'],
            'prices_include_vat' => ['sometimes', 'boolean'],
            'issued_on' => ['nullable', 'date', 'before_or_equal:today'],
            'service_on' => ['nullable', 'date'],
            'due_on' => ['nullable', 'date'],
            'intro' => ['nullable', 'string', 'max:20000'],
            'outro' => ['nullable', 'string', 'max:20000'],
            'discount_type' => ['nullable', 'in:percentage,amount'],
            'discount_value' => ['nullable', 'integer', 'min:1'],
            'items' => ['nullable', 'array'],
            'items.*.title' => ['nullable', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:2000'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1'],
            'items.*.unit_price' => ['nullable', 'integer', 'min:0'],
            'items.*.discount_type' => ['nullable', 'in:percentage,amount'],
            'items.*.discount_value' => ['nullable', 'integer', 'min:1'],
            'items.*.vat_rate' => ['prohibited'],
            'items.*.tax_category' => ['nullable', Rule::enum(TaxCategory::class), 'prohibits:items.*.installment_id'],
            'items.*.installment_id' => ['nullable', 'string'],
            'items.*.quote_item_id' => ['nullable', 'string', 'prohibits:items.*.installment_id'],
            'items.*.time_quote_id' => ['nullable', 'string', 'prohibits:items.*.installment_id,items.*.quote_item_id'],
        ];
    }

    /** @param  array<string, mixed>  $validated */
    private function case(array $validated): ?ClientCase
    {
        if (! isset($validated['case_id'])) {
            return null;
        }

        $project = ClientCase::query()->where('public_id', $validated['case_id'])->firstOrFail();
        self::authorizeProject($project);

        return $project;
    }

    /**
     * The request's items as IssueInvoice::positions() takes them. A rate named
     * by a stale form is a 404 on issue and simply left out of a preview.
     *
     * @param  array<string, mixed>  $validated
     * @return list<array<string, mixed>>
     */
    public static function positions(array $validated, bool $strict): array
    {
        $ids = collect($validated['items'] ?? [])->pluck('installment_id')->filter();
        $rows = PaymentInstallment::query()->whereIn('public_id', $ids)->with(['plan.case', 'quote'])->get()->keyBy('public_id');

        abort_if($strict && $rows->count() !== $ids->unique()->count(), 404);

        // A position may only name a line of the accepted quote of the project it is billed to.
        $lineIds = collect($validated['items'] ?? [])->pluck('quote_item_id')->filter();
        $lines = QuoteLines::items($lineIds->all(), $validated['case_id'] ?? null)->get()->keyBy('public_id');
        $timeIds = collect($validated['items'] ?? [])->pluck('time_quote_id')->filter();
        $times = QuoteLines::hourlyQuotes($timeIds->all(), $validated['case_id'] ?? null)->get()->keyBy('public_id');

        abort_if($strict && ($lines->count() !== $lineIds->unique()->count() || $times->count() !== $timeIds->unique()->count()), 404);

        return collect($validated['items'] ?? [])
            ->reject(fn (array $item) => isset($item['installment_id']) && ! $rows->has($item['installment_id']))
            ->map(fn (array $item) => [
                'title' => isset($item['installment_id']) ? PaymentPlanData::invoiceLineFor($rows[$item['installment_id']]) : ($item['title'] ?? ''),
                'description' => $item['description'] ?? null,
                'quantity' => $item['quantity'] ?? 1,
                'unit_price' => $item['unit_price'] ?? 0,
                'discount_type' => $item['discount_type'] ?? null,
                'discount_value' => $item['discount_value'] ?? null,
                'vat_rate' => self::rateOf(
                    $item,
                    isset($item['quote_item_id']) ? $lines->get($item['quote_item_id']) : null,
                    isset($item['time_quote_id']) ? $times->get($item['time_quote_id']) : null,
                    app(ServiceDate::class)->for(
                        isset($validated['case_id']) ? ClientCase::query()->where('public_id', $validated['case_id'])->first() : null,
                        $validated['service_on'] ?? null,
                    ) ?? IssueInvoice::issuedAt($validated['issued_on'] ?? null),
                ),
                'installment' => isset($item['installment_id']) ? $rows[$item['installment_id']] : null,
                'quote_item_id' => isset($item['quote_item_id']) ? $lines->get($item['quote_item_id'])?->id : null,
                'time_quote_id' => isset($item['time_quote_id']) ? $times->get($item['time_quote_id'])?->id : null,
            ])
            ->values()
            ->all();
    }

    /** A position billing a quote line keeps that quote's rate until it names another category. */
    private static function rateOf(array $item, ?QuoteItem $line, ?Quote $time, CarbonImmutable $issuedAt): ?int
    {
        $category = TaxCategory::tryFrom($item['tax_category'] ?? '');
        $quote = $time ?? $line?->quote;

        if ($quote?->vat_mode === 'standard' && ($category === null || $category === ($line?->taxCategory() ?? TaxCategory::Standard))) {
            return TaxRates::scheduled($category ?? $line?->taxCategory() ?? TaxCategory::Standard, $issuedAt) ?? $line?->vat_rate ?? $quote->vat_rate;
        }

        return TaxRates::column($category, $issuedAt);
    }

    /**
     * An unsaved invoice from the create form: nothing is written and no
     * number drawn, and every field may still be half filled.
     *
     * @param  array<string, mixed>  $validated
     */
    private function draft(array $validated, bool $checkPriceMode = true): Invoice
    {
        $project = $this->case($validated);

        $issuedAt = IssueInvoice::issuedAt($validated['issued_on'] ?? null);
        $invoice = new Invoice([
            'number' => __('payments.previewNumber'),
            'issued_at' => $issuedAt,
            'intro' => InlineHtmlSanitizer::letter($validated['intro'] ?? null),
            'outro' => InlineHtmlSanitizer::letter($validated['outro'] ?? null),
            'discount_type' => $validated['discount_type'] ?? null,
            'discount_value' => $validated['discount_value'] ?? null,
        ]);
        $invoice->case_id = $project?->id;
        $positions = collect($this->positions($validated, strict: false));
        $written = isset($validated['prices_include_vat']) ? (bool) $validated['prices_include_vat'] : null;
        // The list shows a saved draft in the unit it was typed in; editing and issuing refuse a conflict.
        $mode = $checkPriceMode
            ? IssueInvoice::linePriceMode($positions, $written)
            : rescue(fn () => IssueInvoice::linePriceMode($positions, $written), $written, report: false);
        $invoice->prices_include_vat = $mode ?? StudioSettings::current()->prices_include_vat;
        $invoice->service_on = app(ServiceDate::class)->for($project, $validated['service_on'] ?? null);

        if (StudioSettings::current()->taxed_since !== null) {
            $context = TaxContext::for($issuedAt, $invoice->service_on);
            $invoice->vat_mode = $context->taxed ? 'standard' : 'small_business';
            $invoice->vat_rate = $context->rate(TaxCategory::Standard);
            $invoice->vat_note = $context->taxed ? null : StudioSettings::current()->vat_note;
        }

        $items = $positions->map(function (array $position) {
            $item = new InvoiceItem(collect($position)->except('installment')->all());
            $item->payment_installment_id = $position['installment']?->id;

            return $item->setRelation('installment', $position['installment']);
        });

        $free = $items->whereNull('payment_installment_id');
        $installments = $items->pluck('installment')->filter()->values();
        $invoice->due_on = IssueInvoice::dueOn($issuedAt, $installments, $validated['due_on'] ?? null) ?? $issuedAt->toDateString();

        if ($free->isNotEmpty()) {
            $installments->push(new PaymentInstallment([
                'amount' => InvoiceFigures::forPositions($free, $invoice->discount_type, $invoice->discount_value, invoice: $invoice)->gross,
                'due_on' => $validated['due_on'] ?? null,
                'status' => PaymentInstallmentStatus::Invoiced,
            ]));
        }

        $installments->each->setRelation('invoice', $invoice);

        $contact = match (true) {
            isset($validated['contact_id']) => Contact::query()->where('public_id', $validated['contact_id'])->first(),
            isset($validated['contact']['name']) => new Contact($validated['contact']),
            default => $project?->primaryContact(),
        };

        return $invoice
            ->setRelation('creditNotes', collect())
            ->setRelation('template', null)
            ->setRelation('case', $project)
            ->setRelation('contact', $contact)
            ->setRelation('items', $items)
            ->setRelation('installments', $installments);
    }

    /**
     * Inline rather than an attachment: the browser's own viewer is what a studio
     * wants when checking its own paperwork, and the client-side `download`
     * attribute still saves it.
     */
    public function download(Invoice $invoice): StreamedResponse
    {
        self::authorizeProject($invoice->case);

        if ($invoice->isImported()) {
            return OriginalDownload::response($invoice);
        }

        return StoredPdf::response($invoice, PdfFilename::for($invoice));
    }

    public function previewSheet(Invoice $invoice, RenderInvoicePdf $render): HttpResponse
    {
        self::authorizeProject($invoice->case);
        abort_if($invoice->isImported(), 404);

        $invoice->loadMissing(['template', 'case', 'contact', 'installments.plan.case', 'items']);

        // A GET must not freeze data: the snapshot is only read, never written here.
        $path = $invoice->pdf_path;
        $frozen = $path !== null && Storage::disk('documents')->exists(MergeDataSnapshot::pathFor($path));

        return response($render->forInvoice($invoice, snapshotPath: $frozen ? $path : null, screen: true), 200, ['Content-Type' => 'text/html']);
    }

    /**
     * #415's compose screen, after the blueprint in SendByMailView.vue: the
     * recipient, the subject and the message on the left, this notification's
     * own render on the right.
     */
    public function sendView(Invoice $invoice): Response
    {
        self::authorizeProject($invoice->case);
        abort_if($invoice->isImported(), 404);

        $recipient = self::mailRecipient($invoice);
        $contact = $recipient->contact;
        // A stand-in for the link send() issues, so the preview has the button the mail will have.
        $link = $invoice->case === null ? null : new IssuedDeepLink(config('portal.url').'/link', ClientDeepLink::expiryFor(DeepLinkTarget::Invoice, $invoice->case));
        $mail = (new InvoiceSent($invoice, '', MailPreview::MESSAGE, $link))->toMail($contact ?? (object) []);

        return Inertia::render('Invoices/Send', [
            'invoiceId' => $invoice->public_id,
            'invoice' => [
                'number' => $invoice->number,
                'date' => $invoice->issued_at->format('d.m.Y'),
                'amount' => $invoice->amount(),
                'statusLabel' => __("payments.invoiceStatus.{$invoice->status()}"),
                'sentOn' => $invoice->sent_at?->setTimezone(StudioSettings::current()->localTimezone())->format('d.m.Y'),
            ],
            'sendToken' => (string) Str::uuid(),
            'recipients' => filled($contact?->email) ? [['name' => $contact->name, 'email' => $contact->email]] : [],
            'blocker' => $recipient->blocker,
            'subject' => InvoiceSent::defaultSubject($invoice, $contact),
            'message' => InvoiceSent::defaultMessage($invoice, $contact),
            'mailTemplates' => MailTemplateData::forCompose($invoice->case?->primaryShoot?->kind, InvoiceSent::mergeData($invoice, $contact)),
            'mergeFields' => collect(MergeFieldVocabulary::samples())->map(fn (string $sample, string $path) => ['path' => $path, 'sample' => $sample])->values()->all(),
            'shootKinds' => Shoot::kindSuggestions(),
            'occasion' => 'invoice_sent',
            'mailHtml' => (string) $mail->render(),
            'pdfMissing' => $mail->rawAttachments === [],
        ]);
    }

    /**
     * No automatic send on issue (#415): the photographer decides when the
     * mail goes. `sent_at` records the first one and is not moved by a
     * second — it answers when the client was told, not how often.
     */
    public function send(Request $request, Invoice $invoice, NotificationService $notifications, IssueClientDeepLink $issueLink): RedirectResponse
    {
        self::authorizeProject($invoice->case);
        abort_if($invoice->isImported(), 404);

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['nullable', 'string'],
            'resend' => ['nullable', 'boolean'],
            'send_token' => ['nullable', 'string', 'max:64'],
        ]);

        if (StoredPdf::contents($invoice) === null) {
            return back()->withErrors(['pdf' => __('payments.pdfUnavailable')]);
        }

        $contact = self::mailRecipient($invoice)->orFail('recipient');
        $resend = (bool) ($validated['resend'] ?? false);
        $token = $validated['send_token'] ?? null;

        $tokenKey = $token === null ? null : "invoice-send-token:{$invoice->id}:{$token}";

        if ($tokenKey !== null && ! Cache::add($tokenKey, true, now()->addMinutes(10))) {
            return redirect('/rechnungen');
        }

        $result = DB::transaction(function () use ($invoice, $resend) {
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($locked->sent_at !== null && ! $resend) {
                return $locked->sent_at->setTimezone(StudioSettings::current()->localTimezone())->format('d.m.Y');
            }

            if ($locked->sent_at === null) {
                $locked->update(['sent_at' => now()]);

                return 'first';
            }

            return 'resend';
        });

        if (! in_array($result, ['first', 'resend'], true)) {
            if ($tokenKey !== null) {
                Cache::forget($tokenKey);
            }

            return back()->withErrors(['resend' => __('payments.alreadySentConfirm', ['date' => $result])]);
        }

        try {
            $link = $invoice->case === null ? null : $issueLink($contact, $invoice->case, DeepLinkTarget::Invoice, $invoice->public_id);

            $notifications->send($contact, new InvoiceSent($invoice->fresh(), $validated['subject'], $validated['message'] ?? null, $link));
        } catch (\Throwable $e) {
            if ($tokenKey !== null) {
                Cache::forget($tokenKey);
            }

            if ($result === 'first') {
                Invoice::query()->whereKey($invoice->id)->update(['sent_at' => null]);
            }

            throw $e;
        }

        AuditLogger::record(
            event: 'payments.invoice.sent',
            actor: $request->user('staff'),
            context: ['number' => $invoice->number],
            subject: $invoice->public_id,
            projectId: $invoice->case_id,
        );

        return redirect('/rechnungen');
    }

    public function cancel(Request $request, Invoice $invoice, CancelInvoice $cancel): RedirectResponse
    {
        self::authorizeProject($invoice->case);

        $validated = $request->validate([
            'kind' => ['required', Rule::enum(CancellationKind::class)],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $cancel($invoice, CancellationKind::from($validated['kind']), $validated['reason'], auth('staff')->user());

        return back();
    }

    public function confirmDeviation(Invoice $invoice): RedirectResponse
    {
        self::authorizeProject($invoice->case);

        $rate = $invoice->installments->last();
        abort_unless($invoice->was_final === true && ! $invoice->isCancelled() && $rate !== null, 404);

        $invoice->update(['confirmed_deviation' => QuoteDeviation::difference($rate)]);

        return back();
    }

    /** The Gutschrift written on the invoice's own positions; what it may take back is what was paid and not yet credited. */
    public function creditNoteForm(Invoice $invoice): Response
    {
        self::authorizeProject($invoice->case);

        $invoice->loadMissing(['case.primaryShoot', 'installments.plan', 'items.installment', 'creditNotes']);
        $isOrderCancelled = $invoice->isOrderCancelled();
        $unpaidPartialAmount = $isOrderCancelled ? $invoice->openPartialPlanUnpaidAmount() : 0;
        $unpaidFreeAmount = $isOrderCancelled ? $invoice->openFreeUnpaidAmount() : 0;
        $creditable = $invoice->refundableAmount();

        abort_unless($invoice->canIssueCreditNote(), 404);

        $pendingAttempt = CreditNoteRefundAttempt::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', 'pending')
            ->whereNull('refund_installment_id')
            ->where('request_token', 'not like', 'api:%')
            ->where('request_token', 'not like', 'settle:%')
            ->latest('id')
            ->first();
        $oldToken = request()->old('refund_token');
        $reusableOldToken = is_string($oldToken) && $oldToken !== ''
            && ! CreditNoteRefundAttempt::query()
                ->where('request_token', $oldToken)
                ->where('status', 'completed')
                ->exists()
            ? $oldToken
            : null;

        $detail = InvoiceDetailData::fromModel($invoice);

        $otherPendingAttempts = CreditNoteRefundAttempt::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', 'pending')
            ->when($pendingAttempt !== null, fn ($q) => $q->whereKeyNot($pendingAttempt->id))
            ->get();

        $stripeRefundable = IssueCreditNote::stripeRefundableAmount($invoice, $otherPendingAttempts);

        $otherPendingItemIds = $otherPendingAttempts
            ->flatMap(fn (CreditNoteRefundAttempt $attempt) => is_array($attempt->credited_item_ids) ? $attempt->credited_item_ids : []);

        $creditedItemIds = $invoice->creditNotes
            ->flatMap(fn (CreditNote $note) => is_array($note->credited_item_ids) ? $note->credited_item_ids : [])
            ->merge($otherPendingItemIds)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $creditedPositions = IssueCreditNote::itemIdsToPositions($invoice, $creditedItemIds);
        $pendingPositions = is_array($pendingAttempt?->credited_item_ids)
            ? IssueCreditNote::itemIdsToPositions($invoice, array_values(array_map('intval', $pendingAttempt->credited_item_ids)))
            : null;

        $unallocatedCreditAmount = (int) $invoice->creditNotes
            ->filter(fn (CreditNote $note) => $note->credited_item_ids === null)
            ->sum('amount');

        $creditGrosses = InvoiceFigures::creditGrosses($invoice);
        $uncreditedGross = collect($creditGrosses)
            ->reject(fn (int $gross, int $index) => in_array($index + 1, $creditedPositions, true))
            ->sum();

        $hasMixedVat = count($detail->taxLines) > 1;
        $hasImportedCreditNote = $invoice->creditNotes->contains(fn (CreditNote $note) => $note->isImported());
        $hasSettledRetention = ! $isOrderCancelled && $hasMixedVat && IssueCreditNote::hasSettledPlanRetention($invoice, $invoice->creditNotes);

        $canCreditFullRemainder = $isOrderCancelled
            ? ($creditable > 0 || $unpaidPartialAmount > 0 || $unpaidFreeAmount > 0)
            : ($invoice->creditNotes->isNotEmpty()
                && $creditable > 0
                && $invoice->paidAmount() === $detail->gross
                && ! $hasSettledRetention
                && ($unallocatedCreditAmount > 0 || $uncreditedGross !== $creditable));

        $unpaidFreeItemIds = $unpaidFreeAmount > 0
            ? IssueCreditNote::filterItemsWithRemainingGross(
                $invoice,
                $invoice->items
                    ->whereNull('payment_installment_id')
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->sort()
                    ->values()
                    ->all(),
                $invoice->creditNotes,
                $otherPendingAttempts,
            )
            : [];
        $unpaidFreePositions = $unpaidFreeItemIds !== []
            ? IssueCreditNote::itemIdsToPositions($invoice, $unpaidFreeItemIds)
            : null;

        $ownCreditBlockedMessage = null;

        if ($hasImportedCreditNote) {
            $ownCreditBlockedMessage = IssueCreditNote::importedPaperBlocksOwnMessage($invoice);
        } elseif (! $isOrderCancelled && IssueCreditNote::hasOpenPartialPlanRate($invoice, $invoice->installments)) {
            $ownCreditBlockedMessage = __('payments.creditNotePartialPlanRateBlocked');
        } elseif ($isOrderCancelled && IssueCreditNote::combiRequiresPlanSettlement($invoice, $invoice->installments)) {
            $ownCreditBlockedMessage = __('payments.creditNoteCombiUseSettlePlan');
        } elseif ($hasMixedVat && $invoice->creditNotes->isNotEmpty()
            && ! InvoiceFigures::taxBucketsAllowCredit($invoice, $invoice->creditNotes)) {
            $ownCreditBlockedMessage = IssueCreditNote::remainderTaxUnclearMessage($invoice);
        } elseif (! $isOrderCancelled && $hasMixedVat && ($invoice->paidAmount() < $detail->gross || $hasSettledRetention)) {
            $ownCreditBlockedMessage = IssueCreditNote::mixedVatBlockedMessage($invoice, $invoice->creditNotes);
        }

        $sanitizedDraft = InlineHtmlSanitizer::letterPayload($invoice->creditNoteDraft?->payload);
        $draftState = CreditNoteDraft::resolveState(
            $invoice,
            $sanitizedDraft,
            $creditedItemIds,
            $pendingAttempt,
            min($creditable, $stripeRefundable),
        );

        return Inertia::render('Invoices/CreditNote', [
            'invoice' => $detail,
            'creditable' => $creditable,
            'creditGrosses' => $creditGrosses,
            'isOrderCancelled' => $isOrderCancelled,
            'unpaidPartialAmount' => $unpaidPartialAmount,
            'unpaidFreeAmount' => $unpaidFreeAmount,
            'unpaidFreePositions' => $unpaidFreePositions,
            'stripeRefundable' => min($creditable, $stripeRefundable),
            'creditedPositions' => $creditedPositions,
            'pendingPositions' => $pendingPositions,
            'unallocatedCreditAmount' => $unallocatedCreditAmount,
            'canCreditFullRemainder' => $canCreditFullRemainder,
            'ownCreditBlockedMessage' => $ownCreditBlockedMessage,
            'draft' => $sanitizedDraft,
            'draftState' => $draftState,
            'studioName' => StudioSettings::current()->display_name,
            'refundToken' => $pendingAttempt?->request_token
                ?? $reusableOldToken
                ?? (string) Str::uuid(),
        ]);
    }

    /** @return array<string, list<mixed>> */
    public static function creditNoteDraftRules(): array
    {
        return [
            ...self::creditNoteRules(),
            'taken' => ['array'],
            'taken.*' => ['boolean'],
            'positions' => ['nullable', 'array'],
            'positions.*' => ['integer', 'min:1'],
            'credit_full_remainder' => ['sometimes', 'boolean'],
            'credit_free_only' => ['sometimes', 'boolean'],
            'refund_amount' => ['nullable', 'integer', 'min:0'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'send' => ['boolean'],
        ];
    }

    public function saveCreditNoteDraft(Request $request, Invoice $invoice): RedirectResponse
    {
        self::authorizeProject($invoice->case);

        $validated = InlineHtmlSanitizer::letterPayload($request->validate(self::creditNoteDraftRules()));

        CreditNoteDraft::updateOrCreate(
            ['invoice_id' => $invoice->id],
            ['payload' => $validated, 'created_by' => $request->user('staff')->id],
        );

        return back()->with('status', __('payments.draftSaved'));
    }

    public function destroyCreditNoteDraft(Invoice $invoice): RedirectResponse
    {
        self::authorizeProject($invoice->case);

        $invoice->creditNoteDraft()->delete();

        return back();
    }

    public function creditNote(Request $request, Invoice $invoice, IssueCreditNote $issue): RedirectResponse
    {
        self::authorizeProject($invoice->case);

        $validated = $request->validate([
            ...$this->creditNoteRules(),
            'issued_on' => [...$this->creditNoteRules()['issued_on'], fn (string $attribute, mixed $value, \Closure $fail) => $this->notBeforeLatestCreditNote($invoice, $attribute, $value, $fail)],
            'positions' => ['nullable', 'array', 'min:1'],
            'positions.*' => ['integer', 'min:1'],
            'amount' => ['required_without_all:positions,refund_amount', 'nullable', 'integer', 'min:1'],
            'refund_amount' => ['nullable', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'max:1000'],
            'send' => ['sometimes', 'boolean'],
            'refund_token' => ['nullable', 'string', 'max:128'],
            'without_stripe_refund' => ['sometimes', 'boolean'],
        ]);

        $itemIds = isset($validated['positions'])
            ? IssueCreditNote::resolvePositionsToItemIds($invoice, $validated['positions'])
            : null;

        $note = $issue(
            $invoice,
            $validated['amount'] ?? null,
            $validated['reason'],
            auth('staff')->user(),
            $validated['issued_on'] ?? null,
            InlineHtmlSanitizer::letter($validated['intro'] ?? null),
            InlineHtmlSanitizer::letter($validated['outro'] ?? null),
            idempotencyKey: $validated['refund_token'] ?? null,
            skipStripeRefund: $request->boolean('without_stripe_refund'),
            itemIds: $itemIds,
            refundAmount: isset($validated['refund_amount']) ? (int) $validated['refund_amount'] : null,
        );

        $invoice->creditNoteDraft()->delete();

        $recipient = self::mailRecipient($invoice, CreditNoteSent::class);

        if ($note->wasRecentlyCreated && $request->boolean('send') && $recipient->blocker === null) {
            app(NotificationService::class)->send($recipient->contact, new CreditNoteSent($note));
        }

        return redirect("/rechnungen/{$invoice->public_id}");
    }

    /** Gutschriften laufen in eigener Reihe, ihre Daten also auch; keine liegt vor der Rechnung. */
    public static function notBeforeLatestCreditNote(Invoice $invoice, string $attribute, mixed $value, \Closure $fail): void
    {
        $latest = collect([CreditNote::query()->own()->orderByDesc('issued_at')->first()?->issued_at, $invoice->issued_at])->filter()->max();

        if ($latest !== null && $value !== null && Carbon::parse($value)->startOfDay()->lt($latest->startOfDay())) {
            $fail(__('payments.issuedBeforeLatest', ['date' => $latest->format('d.m.Y')]));
        }
    }

    /** @return array<string, list<mixed>> */
    public static function creditNoteRules(): array
    {
        return [
            'issued_on' => ['nullable', 'date', 'before_or_equal:today'],
            'intro' => ['nullable', 'string', 'max:20000'],
            'outro' => ['nullable', 'string', 'max:20000'],
        ];
    }

    /** Live server-side state/amount calculation for CreditNote.vue on user interaction. */
    public function creditNoteState(Request $request, Invoice $invoice): JsonResponse
    {
        self::authorizeProject($invoice->case);

        $invoice->loadMissing(['case.primaryShoot', 'installments.plan', 'items.installment', 'creditNotes']);
        abort_unless($invoice->canIssueCreditNote(), 404);

        $validated = $request->validate([
            'positions' => ['nullable', 'array'],
            'positions.*' => ['integer', 'min:1'],
            'credit_full_remainder' => ['sometimes', 'boolean'],
            'credit_free_only' => ['sometimes', 'boolean'],
            'refund_amount' => ['nullable', 'integer', 'min:0'],
            'without_stripe_refund' => ['sometimes', 'boolean'],
            'refund_token' => ['nullable', 'string', 'max:128'],
        ]);

        $refundToken = isset($validated['refund_token']) && trim((string) $validated['refund_token']) !== ''
            ? trim((string) $validated['refund_token'])
            : null;

        $otherPendingAttempts = CreditNoteRefundAttempt::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', 'pending')
            ->when($refundToken !== null, fn ($q) => $q->where('request_token', '!=', $refundToken))
            ->get();

        $creditable = $invoice->refundableAmount();
        $stripeRefundable = IssueCreditNote::stripeRefundableAmount($invoice, $otherPendingAttempts);
        $creditedItemIds = $invoice->creditNotes
            ->flatMap(fn (CreditNote $note) => is_array($note->credited_item_ids) ? $note->credited_item_ids : [])
            ->merge($otherPendingAttempts->flatMap(fn (CreditNoteRefundAttempt $attempt) => is_array($attempt->credited_item_ids) ? $attempt->credited_item_ids : []))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $state = CreditNoteDraft::resolveState(
            $invoice,
            $validated,
            $creditedItemIds,
            stripeRefundable: min($creditable, $stripeRefundable),
            withoutStripeRefund: $request->boolean('without_stripe_refund'),
        );

        return response()->json($state);
    }

    /** Die Vorschau der Gutschrift aus einem ungespeicherten Entwurf: keine Nummer gezogen, nichts geschrieben. */
    public function creditNotePreview(
        Request $request,
        Invoice $invoice,
        RenderInvoicePdf $render,
        IssueCreditNote $issue,
    ): HttpResponse {
        self::authorizeProject($invoice->case);

        $validated = $request->validate([
            ...$this->creditNoteRules(),
            'issued_on' => [...$this->creditNoteRules()['issued_on'], fn (string $attribute, mixed $value, \Closure $fail) => $this->notBeforeLatestCreditNote($invoice, $attribute, $value, $fail)],
            'positions' => ['nullable', 'array', 'min:1'],
            'positions.*' => ['integer', 'min:1'],
            'amount' => ['nullable', 'integer', 'min:0'],
            'refund_amount' => ['nullable', 'integer', 'min:0'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'refund_token' => ['nullable', 'string', 'max:128'],
            'format' => ['nullable', 'in:pdf,mail'],
        ]);

        $invoice->load(['case.primaryShoot', 'contact', 'installments.plan.case', 'items.installment', 'creditNotes']);

        $creditedItemIds = null;
        $refundAmount = isset($validated['refund_amount']) ? (int) $validated['refund_amount'] : null;
        $amount = (int) ($validated['amount'] ?? 0);

        if (isset($validated['positions'])) {
            $creditedItemIds = IssueCreditNote::resolvePositionsToItemIds($invoice, $validated['positions']);
            $amount = IssueCreditNote::resolveItemSelectionAmount(
                $invoice,
                $creditedItemIds,
                isset($validated['amount']) ? (int) $validated['amount'] : null,
                refundAmount: $refundAmount,
                requestToken: $validated['refund_token'] ?? null,
            );
        } elseif ($amount === 0 && $refundAmount !== null) {
            $openUnpaid = $invoice->isOrderCancelled() ? $invoice->openPartialPlanUnpaidAmount() : 0;
            $amount = $openUnpaid + $refundAmount;
        }

        $proposedFigures = $issue->preflight(
            $invoice,
            $amount,
            itemIds: $creditedItemIds,
            checkStripe: false,
            requestToken: $validated['refund_token'] ?? null,
            refundAmount: $refundAmount,
        );

        $note = (new CreditNote([
            'number' => __('payments.previewNumber'),
            'issued_at' => isset($validated['issued_on']) ? now()->setDateFrom($validated['issued_on']) : now(),
            'amount' => $amount,
            'refund_amount' => $refundAmount ?? $amount,
            'credited_item_ids' => $creditedItemIds,
            'tax_lines' => $proposedFigures?->rates,
            'reason' => $validated['reason'] ?? '',
            'intro' => InlineHtmlSanitizer::letter($validated['intro'] ?? null),
            'outro' => InlineHtmlSanitizer::letter($validated['outro'] ?? null),
        ]))->setRelation('invoice', $invoice)->setRelation('template', null);

        $html = ($validated['format'] ?? 'pdf') === 'mail'
            ? MailPreview::html(new CreditNoteSent($note), self::mailRecipient($invoice, CreditNoteSent::class)->contact ?? (object) [])
            : $render->forCreditNote($note);

        return response($html, 200, ['Content-Type' => 'text/html']);
    }

    public function downloadCreditNote(Invoice $invoice, CreditNote $creditNote): StreamedResponse
    {
        self::authorizeProject($invoice->case);

        abort_if($creditNote->invoice_id !== $invoice->id, 404);

        if ($creditNote->isImported()) {
            return OriginalDownload::response($creditNote);
        }

        return StoredPdf::response($creditNote, PdfFilename::for($creditNote));
    }

    /**
     * ClientCasePolicy::managePaymentPlan where there is a project; the same
     * capability without one, since nothing narrows who may see it.
     */
    public static function authorizeProject(?ClientCase $project): void
    {
        $user = auth('staff')->user();

        abort_unless(
            $project === null ? $user->can(Capability::ManageContracts->value) : $user->can('managePaymentPlan', $project),
            403,
        );
    }

    public function reminderPreview(Request $request, Invoice $invoice): JsonResponse
    {
        self::authorizeProject($invoice->case);
        abort_if($invoice->isImported(), 404);

        $invoice->loadMissing([
            'items',
            'creditNotes',
            'installments.plan.case',
            'installments.stripeCheckoutSessions',
            'installments.stripeCheckoutSettlements',
            'contact',
            'case',
            'views',
        ]);

        $timezone = StudioSettings::current()->localTimezone();
        $legacySent = ReadInvoiceReminders::legacySentMap(collect([$invoice]));
        $openRates = $invoice->isCancelled()
            ? collect()
            : $invoice->installments
                ->filter(fn (PaymentInstallment $row) => in_array($row->status, PaymentInstallmentStatus::open(), true) && ! $row->isCancelled() && $row->remaining() > 0)
                ->sortBy(fn (PaymentInstallment $row) => [$row->payableOn()->format('Y-m-d'), $row->sort_order, $row->id])
                ->values();

        $isReminded = fn (PaymentInstallment $row): bool => $row->first_reminder_sent_at !== null
            || $row->last_reminded_at !== null
            || isset($legacySent[$row->id]);

        $requestedInstallmentId = $request->query('installment_id');
        $target = is_string($requestedInstallmentId) && $requestedInstallmentId !== ''
            ? ($openRates->firstWhere('public_id', $requestedInstallmentId) ?? $invoice->installments->firstWhere('public_id', $requestedInstallmentId))
            : null;

        $target ??= $openRates->first(fn (PaymentInstallment $row) => $row->isLate() && ! $isReminded($row))
            ?? $openRates->first($isReminded)
            ?? $openRates->first()
            ?? $invoice->installments->first($isReminded);

        $recipient = self::mailRecipient($invoice, PaymentReminderMail::class);
        $hasPendingStripe = $target !== null && InvoicePaymentRule::hasPendingStripePayment($target);
        $existingDraft = $target === null ? null : AutomationRun::query()
            ->whereMorphedTo('anchorable', $target)
            ->where('status', AutomationRunStatus::AwaitingApproval)
            ->latest('id')
            ->first();

        $draft = $target !== null && $recipient->contact !== null
            ? ($existingDraft !== null
                ? (new PaymentReminder($target))->refreshStoredDraft(
                    $existingDraft->subject,
                    $existingDraft->body,
                    $recipient->contact,
                    $existingDraft->idempotency_key === PaymentInstallment::secondReminderDraftKey($target->id),
                )
                : (new PaymentReminder($target))->draft($recipient->contact))
            : ['subject' => '', 'body' => ''];

        $dueOn = $target?->payableOn();
        $legacyAt = $target !== null ? ($legacySent[$target->id] ?? null) : null;
        $lastReminded = $target?->last_reminded_at ?? $legacyAt;
        $legacyReminded = $target !== null
            && $target->first_reminder_sent_at === null
            && ($target->last_reminded_at !== null || $legacyAt !== null);

        return response()->json([
            'installmentId' => $target?->public_id,
            'installmentLabel' => $target === null ? null : PaymentPlanData::labelForInstallment($target),
            'installmentRemaining' => $target?->remaining() ?? 0,
            'amount' => $invoice->amount(),
            'openAmount' => $invoice->openAmount(),
            'dueOn' => $dueOn?->format('Y-m-d'),
            'overdueDays' => $target !== null && $target->isLate() ? (int) abs($dueOn->diffInDays(PaymentInstallment::studioToday())) : null,
            'sentOn' => $invoice->sent_at?->setTimezone($timezone)->format('Y-m-d'),
            'viewedOn' => $invoice->views->where('counts', true)->min('viewed_at')?->setTimezone($timezone)->format('Y-m-d'),
            'recipientName' => $recipient->contact?->name ?? $invoice->contact?->name,
            'recipientEmail' => $recipient->blocker === null ? $recipient->contact?->email : null,
            'blocker' => $hasPendingStripe ? __('payments.reminderBlockedByActiveStripe') : $recipient->blocker,
            'hasPendingStripePayment' => $hasPendingStripe,
            'subject' => $draft['subject'],
            'message' => $draft['body'],
            'sendToken' => (string) Str::uuid(),
            'firstReminderSentAt' => $target?->first_reminder_sent_at?->setTimezone($timezone)->toIso8601String(),
            'secondReminderSentAt' => $target?->second_reminder_sent_at?->setTimezone($timezone)->toIso8601String(),
            'secondReminderDraftStatus' => $target?->hasPendingSecondReminderDraft()
                ? 'pending'
                : ($target?->hasDiscardedSecondReminderDraft() ? 'discarded' : null),
            'lastRemindedAt' => $lastReminded?->setTimezone($timezone)->toIso8601String(),
            'legacyReminded' => $legacyReminded,
            'reminderPausedAt' => $target?->reminder_automation_paused_at?->setTimezone($timezone)->toIso8601String(),
            'reminderEscalatedAt' => $target?->reminder_escalated_at?->setTimezone($timezone)->toIso8601String(),
            'nextReminderOn' => $target?->nextSecondReminderDate($timezone)?->toDateString(),
            'escalateOn' => $target?->nextEscalationDate($timezone)?->toDateString(),
            'portalVisible' => (bool) $invoice->case?->portal_visible
                && ! (bool) StudioSettings::current()->portal_maintenance_enabled
                && app(PortalSettings::class)->paymentStatusEnabled($recipient->contact),
            'installments' => $openRates->map(fn (PaymentInstallment $row) => [
                'id' => $row->public_id,
                'label' => PaymentPlanData::labelForInstallment($row),
                'remaining' => $row->remaining(),
                'dueOn' => $row->payableOn()->format('Y-m-d'),
                'reminded' => $isReminded($row),
            ])->values()->all(),
        ]);
    }

    public function sendReminder(
        Request $request,
        Invoice $invoice,
        SendFirstPaymentReminder $sendReminder,
    ): JsonResponse|RedirectResponse {
        self::authorizeProject($invoice->case);
        abort_if($invoice->isImported(), 404);

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:20000'],
            'installment_id' => ['nullable', 'string'],
            'send_token' => ['nullable', 'string', 'max:64'],
        ]);

        $outcome = $sendReminder(
            $invoice,
            $request->user('staff'),
            $validated['subject'],
            $validated['message'],
            $validated['installment_id'] ?? null,
            $validated['send_token'] ?? null,
        );

        if ($request->expectsJson()) {
            $timezone = StudioSettings::current()->localTimezone();
            $rate = $outcome['installment'];
            $recipient = self::mailRecipient($invoice->fresh(['contact', 'case']), PaymentReminderMail::class);

            return response()->json([
                'sent' => $outcome['sent'],
                'installmentId' => $rate->public_id,
                'recipientEmail' => $recipient->contact?->email,
                'firstReminderSentAt' => $rate->first_reminder_sent_at?->setTimezone($timezone)->toIso8601String(),
                'secondReminderSentAt' => $rate->second_reminder_sent_at?->setTimezone($timezone)->toIso8601String(),
                'reminderPausedAt' => $rate->reminder_automation_paused_at?->setTimezone($timezone)->toIso8601String(),
                'reminderEscalatedAt' => $rate->reminder_escalated_at?->setTimezone($timezone)->toIso8601String(),
                'nextReminderOn' => $rate->nextSecondReminderDate($timezone)?->toDateString(),
                'escalateOn' => $rate->nextEscalationDate($timezone)?->toDateString(),
            ]);
        }

        return back();
    }

    public function recordPayment(
        Request $request,
        Invoice $invoice,
        RecordInvoicePayment $recordPayment,
    ): RedirectResponse {
        self::authorizeProject($invoice->case);

        $validated = $request->validate([
            'paid_on' => ['required', 'date', 'before_or_equal:'.now(StudioSettings::current()->localTimezone())->toDateString()],
            'method' => ['required', Rule::in(SettledVia::manualValues())],
            'reference' => ['nullable', 'string', 'max:255'],
            'amount' => ['nullable', 'integer', 'min:1'],
            'expected_remaining' => ['required', 'integer', 'min:0'],
            'send_thanks' => ['sometimes', 'boolean'],
        ], $request->input('method') === SettledVia::Stripe->value ? ['method.in' => __('payments.stripeManualNotAllowed')] : []);

        $recordPayment(
            $invoice,
            SettledVia::from($validated['method']),
            $validated['paid_on'],
            $validated['reference'] ?? null,
            auth('staff')->user(),
            $validated['amount'] ?? null,
            (int) $validated['expected_remaining'],
            $request->boolean('send_thanks'),
        );

        return back();
    }

    public function undoPayment(Invoice $invoice, UndoInvoicePayment $undo): RedirectResponse
    {
        self::authorizeProject($invoice->case);

        try {
            $undo($invoice, auth('staff')->user());
        } catch (DomainException) {
            throw ValidationException::withMessages(['installment' => __('payments.undoRefused')]);
        }

        return back();
    }

    public function createCallTask(Request $request, Invoice $invoice, CreateTask $createTask): JsonResponse|RedirectResponse
    {
        self::authorizeProject($invoice->case);
        abort_if($invoice->isImported(), 404);

        if ($invoice->case !== null) {
            $this->authorize('manageTasks', $invoice->case);
        } else {
            $this->authorize('create', Task::class);
        }

        $actor = $request->user('staff');
        $prefix = "overdue-call:{$invoice->public_id}";

        $result = DB::transaction(function () use ($invoice, $actor, $prefix, $createTask): array {
            $locked = Invoice::query()
                ->with(['case', 'contact', 'installments'])
                ->lockForUpdate()
                ->findOrFail($invoice->id);

            abort_if($locked->isCancelled() || $locked->openAmount() === 0, 422);

            $existing = Task::query()
                ->open()
                ->whereNotNull('workflow_effect_key')
                ->where(fn ($q) => $q
                    ->where('workflow_effect_key', $prefix)
                    ->orWhere('workflow_effect_key', 'like', "{$prefix}:%"))
                ->first();

            if ($existing !== null) {
                return [
                    'taskId' => $existing->public_id,
                    'created' => false,
                    'title' => $existing->title,
                    'href' => $locked->case !== null ? "/auftraege/{$locked->case->public_id}/aufgaben" : '/aufgaben',
                ];
            }

            $effectKey = "{$prefix}:".Str::lower((string) Str::ulid());
            $contact = $locked->contact !== null && ! $locked->contact->isDsgvoErased() ? $locked->contact : null;
            $title = __('dashboard.callTaskTitle', ['number' => $locked->number]);
            $description = $contact !== null && filled($contact->phone)
                ? "{$contact->name}, {$contact->phone}"
                : $contact?->name;

            $task = $createTask([
                'case_id' => $locked->case_id,
                'contact_id' => $locked->case_id === null ? $contact?->id : null,
                'title' => $title,
                'description' => $description,
                'audience' => TaskAudience::Internal,
                'due_on' => PaymentInstallment::studioToday()->toDateString(),
                'assignee_id' => $actor->id,
                'workflow_effect_key' => $effectKey,
            ]);

            return [
                'taskId' => $task->public_id,
                'created' => true,
                'title' => $task->title,
                'href' => $locked->case !== null ? "/auftraege/{$locked->case->public_id}/aufgaben" : '/aufgaben',
            ];
        }, 3);

        LiveUpdate::publish();

        if ($request->expectsJson()) {
            return response()->json($result);
        }

        return back();
    }

    /** Only an erased or missing invoice contact hands the mail to the project's primary; the document keeps its own. */
    public static function mailRecipient(Invoice $invoice, string $notification = InvoiceSent::class): MailRecipient
    {
        return InvoiceMailRecipient::for($invoice, $notification);
    }
}

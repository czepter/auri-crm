<?php

namespace App\Payments\Actions;

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Documents\Support\DocumentMergeData;
use App\Enums\WorkflowEventType;
use App\Models\StudioSettings;
use App\Models\User;
use App\Models\WorkflowEvent;
use App\Numbering\Actions\AllocateDocumentNumber;
use App\Numbering\Enums\DocumentType;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceItem;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\QuoteLines;
use App\Payments\Support\ServiceDate;
use App\Quotes\Enums\DiscountType;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Support\AuditLogger;
use App\Tax\Data\TaxContext;
use App\Tax\Enums\TaxCategory;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * M-06's "Fällig stellen", since #480 for any number of rates of one plan at
 * once, and for an invoice without a project at all.
 *
 * Drawing the number and writing the invoice share one transaction. The
 * render is deliberately outside it: a Gotenberg round trip is not something
 * a number allocation should wait on, and a failed render leaves an issued
 * invoice whose PDF can be re-run, not a number that was silently never used.
 *
 * Idempotent where it can be: rates that already sit together on one invoice
 * return that invoice rather than drawing a second number, which is what makes
 * the button safe to double-click. Two concurrent first calls are settled by
 * reading the rates again under lock: the second one finds them invoiced and is
 * refused before it draws a number.
 *
 * A paid rate can still be invoiced: transfers arrive before paperwork more
 * often than the other way round.
 *
 * What it does refuse is a studio with neither Steuernummer nor USt-IdNr.:
 * § 14 UStG requires one of them. Neither is asked for during first-run
 * setup — this is where they fall due. Equally an invoice nobody can receive
 * (AURIC-357): a project's goes to its primary contact, and an erased one
 * would print "[gelöscht]" on a number that can then only be voided.
 */
class IssueInvoice
{
    public function __construct(
        private readonly AllocateDocumentNumber $allocate,
    ) {}

    /**
     * @param  iterable<PaymentInstallment>|PaymentInstallment  $installments
     * @param  array{intro?: ?string, outro?: ?string, service_on?: ?string}  $texts
     */
    public function __invoke(iterable|PaymentInstallment $installments, ?User $actor = null, array $texts = [], bool $dispatchRender = true): Invoice
    {
        $installments = Collection::wrap($installments)->values();

        if ($installments->isEmpty() || $installments->pluck('payment_plan_id')->unique()->count() > 1 || $installments->contains('payment_plan_id', null)) {
            throw ValidationException::withMessages(['installments' => __('payments.invoiceOnePlan')]);
        }

        if ($installments->contains(fn (PaymentInstallment $row) => $row->isCancelled())) {
            throw ValidationException::withMessages(['installments' => __('payments.cancelledNotIssuable')]);
        }

        $issued = $installments->pluck('invoice_id')->filter()->unique();

        if ($issued->count() === 1 && ! $installments->contains('invoice_id', null)) {
            return Invoice::findOrFail($issued->first());
        }

        if ($issued->isNotEmpty()) {
            throw ValidationException::withMessages(['installments' => __('payments.alreadyInvoiced')]);
        }

        $project = $installments->first()->plan->case;

        return $this->positions(
            $project->primaryContact(),
            $project,
            $installments->map(fn (PaymentInstallment $row) => ['title' => PaymentPlanData::invoiceLineFor($row), 'installment' => $row])->all(),
            null,
            $texts,
            $actor,
            $dispatchRender,
        );
    }

    /**
     * #480: positions written with the quote's builder. A position carrying an
     * `installment` bills that rate of the project's plan at its own gross;
     * every other position is charged on top, as one more receivable due on
     * $dueOn. An Endrechnung prints the quote's whole Leistung instead of its
     * positions (#411), so it takes no free positions beside it.
     *
     * @param  list<array{title: string, description?: ?string, quantity?: int, unit_price?: ?int, discount_type?: ?string, discount_value?: ?int, vat_rate?: ?int, installment?: ?PaymentInstallment, quote_item_id?: ?int, time_quote_id?: ?int}>  $positions
     * @param  array{issued_on?: ?string, intro?: ?string, outro?: ?string, discount_type?: ?string, discount_value?: ?int}  $attributes
     */
    public function positions(?Contact $contact, ?ClientCase $project, array $positions, ?string $dueOn, array $attributes = [], ?User $actor = null, bool $dispatchRender = true): Invoice
    {
        self::ensureRecipient($contact, $project);

        $positions = collect($positions)->values();
        [$picked, $free] = $positions->partition(fn (array $position) => ($position['installment'] ?? null) !== null);

        foreach ($picked as $position) {
            $row = $position['installment'];

            if ($row->plan?->case_id !== $project?->id) {
                throw ValidationException::withMessages(['items' => __('payments.invoiceOnePlan')]);
            }

            if ($row->isCancelled()) {
                throw ValidationException::withMessages(['items' => __('payments.cancelledNotIssuable')]);
            }

            if ($row->isInvoiced()) {
                throw ValidationException::withMessages(['items' => __('payments.alreadyInvoiced')]);
            }

            if ($row->hasUnclearQuote()) {
                throw ValidationException::withMessages(['items' => __('payments.unclearQuoteNotIssuable')]);
            }

            if ($row->hasBlockingUnclearInvoicedSiblings()) {
                throw ValidationException::withMessages(['items' => __('payments.unclearInvoicedSiblingNotIssuable')]);
            }

            if ($row->hasBlockingUnclearSiblings()) {
                throw ValidationException::withMessages(['items' => __('payments.unclearSiblingNotIssuable')]);
            }
        }

        if ($picked->map(fn (array $position) => $position['installment']->quoteGroupKey())->unique()->count() > 1) {
            throw ValidationException::withMessages(['items' => __('payments.mixedQuotes')]);
        }

        $final = $picked->contains(fn (array $position) => $position['installment']->isFinal());

        if ($free->isNotEmpty() && $final) {
            throw ValidationException::withMessages(['items' => __('payments.finalTakesNoPositions')]);
        }

        if ($free->isNotEmpty() && blank($dueOn)) {
            throw ValidationException::withMessages(['due_on' => __('validation.required', ['attribute' => 'Fällig am'])]);
        }

        $issuedAt = self::issuedAt(Arr::pull($attributes, 'issued_on'));

        if ($free->isNotEmpty() && filled($dueOn) && Carbon::parse($dueOn)->toDateString() < $issuedAt->toDateString()) {
            throw ValidationException::withMessages(['due_on' => __('payments.dueBeforeIssued')]);
        }

        $linePriceMode = self::linePriceMode($positions, $attributes['prices_include_vat'] ?? null);
        unset($attributes['prices_include_vat']);

        $attributes['service_on'] = app(ServiceDate::class)->for($project, $attributes['service_on'] ?? null)
            ?? throw ValidationException::withMessages(['service_on' => __('payments.serviceDateMissing')]);

        return $this->issue(
            ['contact_id' => $contact?->id, 'case_id' => $project?->id, 'issued_at' => $issuedAt, 'due_on' => $issuedAt->toDateString(), ...$attributes],
            function (Invoice $invoice) use ($positions, $free, $dueOn) {
                $smallBusiness = $invoice->vat_mode === 'small_business';
                $defaultRate = $smallBusiness ? 0 : ($invoice->vat_rate ?? TaxContext::for(now())->rate(TaxCategory::Standard));

                foreach ($positions as $index => $position) {
                    $row = $position['installment'] ?? null;

                    $invoice->items()->create([
                        'title' => $position['title'],
                        'description' => $position['description'] ?? $row?->note,
                        'quantity' => $row === null ? ($position['quantity'] ?? 1) : 1,
                        'unit_price' => $row === null
                            ? ($position['unit_price'] ?? 0)
                            : InvoiceFigures::forInstallment($row, $position['vat_rate'] ?? null, $smallBusiness, $defaultRate, $free->isEmpty() ? $invoice : null, $invoice)->net,
                        'discount_type' => $row === null ? ($position['discount_type'] ?? null) : null,
                        'discount_value' => $row === null ? ($position['discount_value'] ?? null) : null,
                        'vat_rate' => $position['vat_rate'] ?? null,
                        'payment_installment_id' => $row?->id,
                        'quote_item_id' => $position['quote_item_id'] ?? null,
                        'time_quote_id' => $position['time_quote_id'] ?? null,
                        'sort_order' => $index,
                    ]);

                    // An installment already settled keeps saying so —
                    // issuing the paperwork afterwards must not un-pay it.
                    $row?->update([
                        'invoice_id' => $invoice->id,
                        'status' => in_array($row->status, [PaymentInstallmentStatus::Paid, PaymentInstallmentStatus::Partial], true)
                            ? $row->status
                            : PaymentInstallmentStatus::Invoiced,
                    ]);
                }

                $free = $invoice->items()->whereNull('payment_installment_id')->get();

                if ($free->isNotEmpty()) {
                    $installment = PaymentInstallment::create([
                        'invoice_id' => $invoice->id,
                        'amount' => InvoiceFigures::forPositions($free, $invoice->discount_type, $invoice->discount_value, invoice: $invoice)->gross,
                        'due_on' => $dueOn,
                        'status' => PaymentInstallmentStatus::Invoiced,
                    ]);

                    if ($invoice->case_id !== null) {
                        WorkflowEvent::record(WorkflowEventType::InstallmentCreated, $invoice->case_id, ['installment' => $installment->public_id]);
                    }
                }
            },
            $actor,
            function () use ($project, $positions, $picked, $free, $issuedAt, $dueOn, $attributes) {
                self::ensureQuotePartsOpen($project, $positions);

                $invoiceDueOn = self::dueOn($issuedAt, $picked->pluck('installment'), $dueOn);

                if (($free->isNotEmpty() || $invoiceDueOn !== null) && filled($dueOn) && Carbon::parse($dueOn)->toDateString() < $issuedAt->toDateString()) {
                    throw ValidationException::withMessages(['due_on' => __('payments.dueBeforeIssued')]);
                }

                $wasFinal = self::ensureFinalComplete($positions);

                self::ensureNonZeroRateInvoice($picked, $free, $wasFinal, $attributes);

                return [
                    'due_on' => $invoiceDueOn ?? $issuedAt->toDateString(),
                    'was_final' => $wasFinal,
                ];
            },
            $free->isEmpty() ? ($picked->first()['installment'] ?? null)?->assignedQuote() : null,
            $dispatchRender,
            $linePriceMode,
        );
    }

    /**
     * Locks what the positions bill before looking, so two issues at once
     * cannot both take it. Always project, quotes, lines, rates, or two issues
     * deadlock. A rate without a quote may belong to any accepted one.
     *
     * @param  Collection<int, array<string, mixed>>  $positions
     */
    private static function ensureQuotePartsOpen(?ClientCase $project, Collection $positions): void
    {
        if ($project !== null) {
            ClientCase::query()->whereKey($project->id)->lockForUpdate()->first();
        }

        $rates = $positions->pluck('installment')->filter();
        $quoteIds = $positions->pluck('time_quote_id')->merge($rates->pluck('quote_id'))->filter()->unique();

        if ($rates->contains('quote_id', null)) {
            $quoteIds = $quoteIds->merge(Quote::query()->own()->where('case_id', $project?->id)->where('status', QuoteStatus::Accepted)->pluck('id'));
        }

        $quotes = Quote::query()->whereKey($quoteIds->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $items = QuoteItem::query()->whereKey($positions->pluck('quote_item_id')->filter()->all())
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        self::lockRates($rates);

        QuoteLines::ensureOpen($positions->map(fn (array $position) => [
            'item' => $items->get($position['quote_item_id'] ?? 0),
            'quote' => $quotes->get($position['time_quote_id'] ?? 0),
            'rate' => $position['installment'] ?? null,
        ])->all());
    }

    /**
     * The rates were loaded before the transaction. Each takes the locked row's
     * state, so what is written from it afterwards is current.
     *
     * @param  Collection<int, PaymentInstallment>  $rates
     */
    private static function lockRates(Collection $rates): void
    {
        $current = PaymentInstallment::query()->whereKey($rates->pluck('id')->all())
            ->with('plan.case')
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        foreach ($rates as $rate) {
            $row = $current->get($rate->id);

            $refusal = match (true) {
                $row === null || $row->isCancelled() => 'payments.cancelledNotIssuable',
                $row->isInvoiced() => 'payments.alreadyInvoiced',
                $row->hasUnclearQuote() => 'payments.unclearQuoteNotIssuable',
                $row->hasBlockingUnclearInvoicedSiblings() => 'payments.unclearInvoicedSiblingNotIssuable',
                $row->hasBlockingUnclearSiblings() => 'payments.unclearSiblingNotIssuable',
                default => null,
            };

            if ($refusal !== null) {
                throw ValidationException::withMessages(['items' => __($refusal)]);
            }

            $rate->setRawAttributes($row->getAttributes(), true);
        }
    }

    /**
     * The Schlussrechnung deducts what was billed before it, so its quote's
     * other rates have to be billed first or sit on it. Read after the locks.
     *
     * @param  Collection<int, array<string, mixed>>  $positions
     * @return bool whether this is a Schlussrechnung
     */
    private static function ensureFinalComplete(Collection $positions): bool
    {
        $ids = $positions->pluck('installment')->filter()->pluck('id');
        $final = PaymentInstallment::query()->whereKey($ids->all())->get()->filter->isFinal();
        $open = $final->toBase()
            ->flatMap(fn (PaymentInstallment $row) => $row->groupRows())
            ->reject(fn (PaymentInstallment $row) => $row->isInvoiced() || $ids->contains($row->id))
            ->unique('id');

        if ($open->isNotEmpty()) {
            throw ValidationException::withMessages(['items' => __('payments.finalNeedsOthers', [
                'rates' => $open->map(fn (PaymentInstallment $row) => PaymentPlanData::labelForInstallment($row).' über '.DocumentMergeData::money((int) $row->amount))->implode(', '),
            ])]);
        }

        return $final->isNotEmpty();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $picked
     * @param  Collection<int, array<string, mixed>>  $free
     * @param  array<string, mixed>  $attributes
     */
    /**
     * @param  Collection<int, array<string, mixed>>  $picked
     * @param  Collection<int, array<string, mixed>>  $free
     * @param  array<string, mixed>  $attributes
     */
    private static function ensureNonZeroRateInvoice(Collection $picked, Collection $free, bool $wasFinal, array $attributes): void
    {
        if ($picked->isEmpty()) {
            return;
        }

        $totalGross = (int) $picked->sum(fn (array $position) => (int) $position['installment']->amount);

        if ($free->isNotEmpty()) {
            $freeItems = $free->map(fn (array $position) => new InvoiceItem([
                'title' => $position['title'],
                'quantity' => $position['quantity'] ?? 1,
                'unit_price' => $position['unit_price'] ?? 0,
                'discount_type' => $position['discount_type'] ?? null,
                'discount_value' => $position['discount_value'] ?? null,
                'vat_rate' => $position['vat_rate'] ?? null,
            ]));
            $totalGross += InvoiceFigures::forPositions(
                $freeItems,
                isset($attributes['discount_type']) ? DiscountType::tryFrom((string) $attributes['discount_type']) : null,
                $attributes['discount_value'] ?? null,
            )->gross;
        }

        if ($totalGross > 0) {
            return;
        }

        $probe = new Invoice;
        $probe->setRelation('installments', $picked->pluck('installment')->values());
        $hasDeposits = $wasFinal && InvoiceFigures::deposits($probe)->sum(fn (array $deposit) => $deposit['figures']->gross) > 0;

        if (! $hasDeposits) {
            throw ValidationException::withMessages(['items' => __('payments.zeroRateInvoiceBlocked')]);
        }
    }

    private static function storePositionLines(Invoice $invoice, InvoiceFigures $figures): void
    {
        $breakdown = InvoiceFigures::itemBreakdown($invoice, $figures);

        foreach ($invoice->items as $item) {
            $smallBusiness = $invoice->vat_mode === 'small_business';
            $categories = $smallBusiness ? [] : InvoiceFigures::positionCategories($invoice, $item);

            $item->update(['tax_lines' => array_map(fn (array $line) => [
                'category' => ($smallBusiness
                    ? $item->quoteItem?->taxCategory() ?? TaxCategory::Standard
                    // A position without a quote was priced at today's rate a moment ago.
                    : $categories[$line['rate']] ?? TaxCategory::ofRate($line['rate']))->value,
                ...$line,
            ], $breakdown[$item->id]['rates'] ?? [])]);
        }
    }

    private static function ensureRecipient(?Contact $contact, ?ClientCase $project): void
    {
        $primary = $project?->primaryContact();

        $refusal = match (true) {
            $project !== null && $primary === null => 'payments.invoiceNoPrimaryContact',
            (bool) $primary?->isDsgvoErased() => 'payments.invoicePrimaryContactErased',
            $contact === null => 'payments.invoiceNoRecipient',
            $contact->isDsgvoErased() => 'payments.invoiceRecipientErased',
            default => null,
        };

        if ($refusal !== null) {
            throw ValidationException::withMessages(['invoice' => __($refusal)]);
        }
    }

    public static function issuedAt(?string $issuedOn): CarbonImmutable
    {
        return $issuedOn === null ? now()->toImmutable() : now()->toImmutable()->setDateFrom($issuedOn);
    }

    /**
     * AURIC-341: what a rate billed after its own date is payable by — the
     * form's date, else the studio's Zahlungsziel from the day of issue. Null
     * when every rate is still ahead, which leaves each its own date.
     *
     * @param  Collection<int, PaymentInstallment>  $rates
     */
    public static function dueOn(CarbonImmutable $issuedAt, Collection $rates, ?string $dueOn): ?string
    {
        $issuedOn = $issuedAt->toDateString();

        if (! $rates->contains(fn (PaymentInstallment $row) => $row->due_on->toDateString() < $issuedOn)) {
            return null;
        }

        return filled($dueOn)
            ? Carbon::parse($dueOn)->toDateString()
            : CarbonImmutable::parse($issuedOn)->addDays(StudioSettings::current()->payment_term_days)->toDateString();
    }

    /**
     * The unit the typed prices are in: that of the quote whose lines are
     * billed, else what the form was written in, else the studio's (null).
     * A free position without a stated unit is in the studio's. Rates alone
     * carry no typed price and follow their quote.
     *
     * @param  Collection<int, array<string, mixed>>  $positions
     */
    public static function linePriceMode(Collection $positions, ?bool $written): ?bool
    {
        $typed = $positions->filter(fn (array $position) => ($position['installment'] ?? null) === null);

        if ($typed->isEmpty()) {
            return ($positions->first()['installment'] ?? null)?->assignedQuote()?->prices_include_vat;
        }

        $modes = Quote::query()
            ->whereKey($positions->pluck('time_quote_id')->filter()->all())
            ->orWhereHas('items', fn ($items) => $items->whereKey($positions->pluck('quote_item_id')->filter()->all()))
            ->pluck('prices_include_vat')
            ->map(fn ($mode) => (bool) $mode)
            ->unique();

        $free = $typed->contains(fn (array $position) => ($position['quote_item_id'] ?? null) === null && ($position['time_quote_id'] ?? null) === null);

        if ($free && $modes->isNotEmpty()) {
            $written ??= StudioSettings::current()->prices_include_vat;
        }

        if ($modes->count() > 1 || ($modes->isNotEmpty() && $written !== null && $modes->first() !== $written)) {
            throw ValidationException::withMessages(['prices_include_vat' => __('payments.priceModesMixed')]);
        }

        if ($modes->isEmpty() && $written !== null && $written !== StudioSettings::current()->prices_include_vat) {
            throw ValidationException::withMessages(['prices_include_vat' => __('payments.priceModeChanged')]);
        }

        return $modes->first() ?? $written;
    }

    /** @param  array<string, mixed>  $attributes */
    private function issue(array $attributes, \Closure $attach, ?User $actor, \Closure $guard, ?Quote $quote = null, bool $dispatchRender = true, ?bool $linePriceMode = null): Invoice
    {
        // Ahead of the transaction: a number drawn for a document that cannot
        // be issued would leave a gap in the tenant's invoice sequence.
        $settings = StudioSettings::current();
        $studio = $settings->profile();

        if (blank($studio['tax_number']) && blank($studio['vat_id'])) {
            throw ValidationException::withMessages(['invoice' => __('payments.taxIdentifierMissing')]);
        }

        $template = DocumentTemplate::query()
            ->current()
            ->ofType(DocumentTemplateType::Invoice)
            ->orderBy('id')
            ->first();

        $invoice = DB::transaction(function () use ($attributes, $attach, $template, $actor, $guard, $quote, $linePriceMode) {
            $extra = $guard();
            // A switch of the tax status waits for this invoice, or this invoice for it.
            $settings = StudioSettings::query()->sharedLock()->firstOrFail();
            StudioSettings::forgetCurrent();
            $context = TaxContext::for($attributes['issued_at'], $attributes['service_on']);
            $switched = $settings->taxed_since !== null;
            $vatMode = match (true) {
                $switched => $context->taxed ? 'standard' : 'small_business',
                $quote?->vat_mode !== null => $quote->vat_mode,
                default => $settings->vat_mode,
            };
            $useQuote = $quote?->vat_mode === $vatMode;
            $vatRate = match (true) {
                $vatMode === 'small_business' => 0,
                $useQuote => (int) $quote->vat_rate,
                default => $context->rate(TaxCategory::Standard),
            };
            $vatNote = $vatMode === 'small_business'
                ? ($useQuote ? $quote->vat_note : $settings->vat_note)
                : null;

            $invoice = Invoice::create([
                ...$attributes,
                ...$extra,
                // Lines copied from a quote keep the unit they were written in.
                'prices_include_vat' => $linePriceMode ?? $quote?->prices_include_vat ?? $settings->prices_include_vat,
                'vat_mode' => $vatMode,
                'vat_rate' => $vatRate,
                'vat_note' => $vatNote,
                'number' => ($this->allocate)(documentType: DocumentType::Invoice)['number'],
                'template_id' => $template?->id,
            ]);

            $attach($invoice);

            $loaded = $invoice->fresh([
                'items.installment.plan.case',
                'items.installment.quote.items',
                'installments.plan.case',
                'installments.quote.items',
                'case',
                'creditNotes',
            ]);
            $figures = InvoiceFigures::forInvoice($loaded);

            $invoice->forceFill(['offset_amount' => $figures->offset]);

            if ($figures->rates !== []) {
                $invoice->forceFill(['tax_lines' => $figures->rates]);
            }

            $invoice->save();

            // A studio whose standard rate is 0 has no 0 % position to explain.
            $zeroPosition = $loaded->items->toBase()
                ->merge($loaded->installments->flatMap(fn (PaymentInstallment $row) => $row->quote?->items ?? []))
                ->contains(fn (InvoiceItem|QuoteItem $item) => $item->vat_rate === 0);

            if ($vatMode === 'standard' && $zeroPosition && collect($figures->rates)->contains(fn (array $line) => $line['rate'] === 0 && $line['net'] !== 0)) {
                if (blank($settings->zero_rate_note)) {
                    throw ValidationException::withMessages(['items' => __('payments.zeroRateNoteMissing')]);
                }

                $invoice->forceFill(['zero_rate_note' => $settings->zero_rate_note])->save();
            }

            self::storePositionLines($loaded, $figures);

            AuditLogger::record(
                event: 'payments.invoice.issued',
                actor: $actor,
                context: ['number' => $invoice->number, 'amount' => $invoice->load('installments')->amount()],
                subject: $invoice->public_id,
                projectId: $invoice->case_id,
            );

            return $invoice;
        }, 3);

        if ($template !== null && $dispatchRender) {
            RenderInvoiceJob::dispatch($invoice);
        }

        return $invoice;
    }
}

<?php

namespace App\Quotes\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasHourlyPricing;
use App\Concerns\HasPublicId;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Concerns\HasOriginalFile;
use App\Documents\Models\DocumentView;
use App\Media\Concerns\HasShowcaseImages;
use App\Models\StudioSettings;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Enums\DiscountType;
use App\Quotes\Enums\PricingMode;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Support\DiscountCalculator;
use App\Quotes\Support\PaymentStageSplitter;
use App\Quotes\Support\QuoteRange;
use App\Tax\Data\TaxContext;
use App\Tax\Enums\TaxCategory;
use App\Tax\Support\TaxCalculator;
use Carbon\CarbonInterface;
use Database\Factories\Quotes\QuoteFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * What a project is offered, priced line by line, in minor units throughout.
 *
 * Draft is mutable in place. Q-06's SendQuote is the only writer that ever
 * moves a quote past it — sent_at and the Q-04/Q-03 snapshot columns
 * all land in that one transaction — and from the moment status reads sent,
 * booted()'s guard below refuses every further write except the two
 * transitions Q-06 and Q-07 make from there: sent -> superseded
 * (App\Quotes\Actions\ReviseQuote's predecessor half) and sent -> accepted
 * (App\Quotes\Actions\AcceptQuote).
 *
 * A quote a previous system issued has imported_at set: its VAT is frozen in
 * tax_lines, its original file in the file columns, and it has no share
 * token. Nothing the app computes, sends or shows a client derives from it.
 */
class Quote extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use HasHourlyPricing;
    use HasOriginalFile;
    use HasPublicId;
    use HasShowcaseImages;

    /** Set by RevokeStudioAcceptance alone: the one way an accepted quote goes back to sent. */
    public bool $revokingAcceptance = false;

    /** Set by ExtendQuoteValidity alone: the one way a sent quote's valid_until may move forward. */
    public bool $extendingValidity = false;

    protected $fillable = ['case_id', 'predecessor_id', 'is_addendum', 'status', 'pricing_mode', 'intro', 'outro', 'currency', 'valid_until', 'sent_at', 'sent_channel', 'number', 'total', 'discount_type', 'discount_value', 'discount_amount', 'discount_hidden', 'net', 'vat_mode', 'vat_rate', 'vat_note', 'vat_amount', 'tax_lines', 'vat_covers_time', 'prices_include_vat', 'payments_waived_at', 'accepted_at', 'accepted_ip', 'accepted_by_contact_id', 'hourly_rate', 'min_hours', 'max_hours', 'images_per_hour', 'hours', 'time_title', 'time_description', 'time_sort_order', 'recipient_contact_id', 'recipient_street', 'recipient_postcode', 'recipient_city', 'showcase_paths'];

    // The bearer credential QuoteShareController checks — never worth
    // serialising alongside the rest of the model, the same call
    // HasPublicId's own $hidden makes for the raw id.
    protected $hidden = ['share_token'];

    // Mirrors every column default in memory (the same reason Project's own
    // $attributes gives for portal_visible): without net and discount_amount
    // here, a freshly created()d instance reports them as null until it is
    // reloaded, even though the row itself already holds the column
    // defaults — and Q-06's SendQuote can run against a quote that was never
    // re-fetched after creation.
    protected $attributes = ['status' => 'draft', 'pricing_mode' => 'classic', 'currency' => 'EUR', 'total' => 0, 'discount_amount' => 0, 'discount_hidden' => false, 'net' => 0, 'time_sort_order' => 0, 'vat_covers_time' => false];

    protected function casts(): array
    {
        return [
            'status' => QuoteStatus::class,
            'pricing_mode' => PricingMode::class,
            'valid_until' => 'date',
            'sent_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'discount_type' => DiscountType::class,
            'is_addendum' => 'boolean',
            'discount_hidden' => 'boolean',
            'vat_covers_time' => 'boolean',
            'payments_waived_at' => 'immutable_datetime',
            'showcase_paths' => 'array',
            'imported_at' => 'immutable_datetime',
            'tax_lines' => 'array',
            'prices_include_vat' => 'boolean',
        ];
    }

    /**
     * Refuses a write to an already-sent or already-superseded quote, rather
     * than trusting the UI to hide the form that would have produced one —
     * Q-06's acceptance criterion, proven directly against a raw model
     * write. `updating` (not `saving`) is deliberate: it never fires on the
     * INSERT that creates a quote, so SendQuote's own writes — made while
     * the row still reads draft in the database — go through untouched, the
     * same shape App\Quotes\Models\QuoteItem's own booted() guard uses.
     *
     * A sent quote allows exactly two further writes: status alone, to
     * superseded — what ReviseQuote's predecessor half performs — or status
     * bundled with the acceptance columns together, to accepted — what
     * App\Quotes\Actions\AcceptQuote performs, including Q-12's `hours`
     * and `total`. An accepted quote
     * still takes `payments_waived_at`, which no document prints; a
     * superseded one allows nothing more, ever.
     */
    protected static function booted(): void
    {
        // The share link's whole credential (QuoteShareController) — a
        // separate value from public_id because public_id already leaves the
        // server toward an authenticated contact elsewhere; this one leaves
        // toward whoever holds the link, no session required.
        static::creating(function (self $quote) {
            $quote->prices_include_vat ??= $quote->imported_at === null && StudioSettings::current()->prices_include_vat;

            if ($quote->imported_at === null) {
                $quote->share_token ??= Str::random(40);
            }
        });

        static::updating(function (self $quote) {
            // Keyed on the stored value: no request can turn an own quote into an import or back.
            if ($quote->isDirty('imported_at')) {
                throw new RuntimeException("Quote {$quote->public_id}: imported_at cannot change.");
            }

            if ($quote->getRawOriginal('imported_at') !== null) {
                return;
            }

            $original = $quote->getRawOriginal('status');

            if (! in_array($original, [QuoteStatus::Sent->value, QuoteStatus::Accepted->value, QuoteStatus::Superseded->value, QuoteStatus::Expired->value], true)) {
                return;
            }

            // Q-12: `hours` and `total` join the list by name rather than by
            // softening the guard. A slider quote turns from a configuration
            // into an amount at exactly one moment, and it is this one.
            // #442: the chosen amount replaces the preselection's net and VAT,
            // and with it the discount taken off that amount.
            $sliderAcceptance = $quote->isConfigurable() && $quote->status === QuoteStatus::Accepted
                ? ['discount_amount', 'net', 'vat_amount', 'tax_lines']
                : [];
            $allowed = match (true) {
                $original === QuoteStatus::Sent->value && $quote->extendingValidity => ['valid_until', 'updated_at'],
                $original === QuoteStatus::Sent->value && $quote->status === QuoteStatus::Accepted => ['status', 'accepted_at', 'accepted_ip', 'accepted_by_contact_id', 'hours', 'total', ...$sliderAcceptance],
                $original === QuoteStatus::Sent->value && in_array($quote->status, [QuoteStatus::Superseded, QuoteStatus::Expired], true) => ['status'],
                $original === QuoteStatus::Accepted->value && $quote->revokingAcceptance && $quote->status === QuoteStatus::Sent => ['status', 'accepted_at', 'accepted_ip', 'accepted_by_contact_id', 'payments_waived_at', ...AcceptQuote::CONFIGURED],
                $original === QuoteStatus::Accepted->value => ['payments_waived_at', 'updated_at'],
                default => [],
            };
            $blocked = array_diff(array_keys($quote->getDirty()), $allowed);

            if ($blocked !== []) {
                throw new RuntimeException(
                    "Quote {$quote->public_id} is {$original} and immutable: cannot modify [".implode(', ', $blocked).'].'
                );
            }
        });
    }

    public function isConfigurable(): bool
    {
        return $this->hasSlider()
            || ($this->pricing_mode === PricingMode::Choice && $this->items->contains('selectable', true));
    }

    public function isImported(): bool
    {
        return $this->imported_at !== null;
    }

    public function scopeOwn(Builder $query): void
    {
        $query->whereNull('imported_at');
    }

    public function scopeImported(Builder $query): void
    {
        $query->whereNotNull('imported_at');
    }

    /** The one date a quote document and the admin list print. */
    public function issuedAt(): ?CarbonInterface
    {
        return $this->sent_at ?? $this->created_at;
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(ClientCase::class);
    }

    public function views(): HasMany
    {
        return $this->hasMany(DocumentView::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(QuoteItem::class)->orderBy('sort_order');
    }

    /** Q-11: the shares a plan is materialised from at booking. Empty on a classic quote. */
    /**
     * The percent the stages add up to where that has to be 100: not without
     * stages, and not beside a fixed amount, whose rest the last stage takes.
     */
    public function wrongStageSum(): ?int
    {
        $stages = $this->paymentStages()->get();
        $sum = (int) $stages->sum('percent');

        return $stages->isEmpty() || $sum === 100 || $stages->contains(fn ($stage) => $stage->percent === 0 && $stage->minimum > 0)
            ? null
            : $sum;
    }

    public function paymentStages(): HasMany
    {
        return $this->hasMany(QuotePaymentStage::class)->orderBy('sort_order');
    }

    /**
     * The stages in euros, against what the client pays in total: the same
     * split CreatePaymentPlan charges at booking.
     *
     * @return list<array{label: string, amount: int}>
     */
    public function paymentSplit(): array
    {
        return array_map(
            fn (array $row) => ['label' => $row['label'], 'amount' => $row['amount']],
            PaymentStageSplitter::split($this->gross(), $this->paymentStages),
        );
    }

    public function gross(): int
    {
        if ($this->prices_include_vat) {
            return $this->priced();
        }

        // A draft has no frozen VAT yet; the tenant's current setting stands in, as QuoteData does.
        $vat = $this->vat_mode !== null
            ? ['vat_mode' => $this->vat_mode, 'vat_amount' => $this->vat_amount]
            : self::computeVat($this->net, $this->items, $this->vatTime());

        return $this->net + ($vat['vat_mode'] === 'standard' ? ($vat['vat_amount'] ?? 0) : 0);
    }

    /**
     * What the studio's prices add up to, in their own unit: `net`, or the end
     * price where they include VAT.
     */
    public function priced(): int
    {
        return match (true) {
            ! $this->prices_include_vat => (int) $this->net,
            $this->vat_mode === null => $this->unfrozenPrice(),
            $this->vat_mode === 'standard' => (int) $this->net + (int) $this->vat_amount,
            default => (int) $this->net,
        };
    }

    /** A draft's VAT at today's status; `net` leaves it out whatever unit the prices are in. */
    public function fillLiveVat(): static
    {
        $included = (bool) $this->prices_include_vat;
        $price = $included ? $this->unfrozenPrice() : (int) $this->net;
        $vat = self::computeVat($price, $this->items, $this->vatTime(), $included);

        return $this->forceFill([...$vat, 'net' => $price - ($included ? $vat['vat_amount'] : 0)]);
    }

    private function unfrozenPrice(): int
    {
        return $this->hasSlider()
            ? QuoteRange::preselected($this)
            : self::computeTotals($this->items, $this->discount_type, $this->discount_value)['net'];
    }

    public function timeAmount(?int $hours = null): int
    {
        return $this->hasSlider() ? (int) ($hours ?? $this->hours ?? $this->min_hours) * (int) $this->hourly_rate : 0;
    }

    /**
     * The time amount that carries VAT. A quote sent before AURIC-409 has no
     * vat_covers_time and keeps the split its client read; a draft is always
     * computed anew.
     */
    public function vatTime(?int $hours = null): int
    {
        return $this->status !== QuoteStatus::Draft && ! $this->vat_covers_time ? 0 : $this->timeAmount($hours);
    }

    /** The quote this one revises, if any — App\Quotes\Actions\ReviseQuote's own new row. */
    public function predecessor(): BelongsTo
    {
        return $this->belongsTo(self::class, 'predecessor_id');
    }

    /** The revision that superseded this quote, if any. */
    public function revision(): HasOne
    {
        return $this->hasOne(self::class, 'predecessor_id');
    }

    public function acceptances(): HasMany
    {
        return $this->hasMany(QuoteAcceptance::class);
    }

    /** The day of the acceptance on the studio's clock, as every portal screen prints it. */
    public function acceptedOn(): ?string
    {
        return $this->accepted_at?->setTimezone(StudioSettings::current()->localTimezone())->toDateString();
    }

    /** The portal contact who accepted this quote — App\Quotes\Actions\AcceptQuote's own write. Null until then. */
    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'accepted_by_contact_id');
    }

    public function recipientContact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'recipient_contact_id');
    }

    /**
     * The only writer of total, discount_amount and net. Sums fresh from the
     * database rather than trusting a possibly-stale relation, so it is safe
     * to call right after items()->createMany().
     */
    public function recalculateTotal(): void
    {
        // Q-15: a slider quote has no total before acceptance, but snapshotVat()
        // taxes net, so net follows the studio's preselection until AcceptQuote.
        if ($this->hasSlider()) {
            $this->update(['net' => $this->netOf(QuoteRange::preselected($this->load('items')), $this->items)]);

            return;
        }

        $items = $this->items()->get();
        $totals = self::computeTotals($items, $this->discount_type, $this->discount_value);

        $this->update([...$totals, 'net' => $this->netOf($totals['net'], $items)]);
    }

    /**
     * Net and VAT per rate over the charged lines and the hours, largest first.
     *
     * @param  iterable<QuoteItem>  $items
     * @param  int  $price  what the lines come to after the quote's discount
     * @param  int  $time  the hours of an hourly quote, which no line carries
     * @return list<array{rate: int, net: int, vat: int}>
     */
    public static function rateLines(iterable $items, int $defaultRate, int $price, int $time = 0, bool $included = false): array
    {
        $bases = [];

        foreach ($items as $item) {
            if ($item->discountedLineTotal() !== 0 && $item->isCharged()) {
                $rate = $item->vat_rate ?? $defaultRate;
                $bases[$rate] = ($bases[$rate] ?? 0) + $item->discountedLineTotal();
            }
        }

        if ($time > 0) {
            $bases[$defaultRate] = ($bases[$defaultRate] ?? 0) + $time;
        }

        // Nothing charged on any line still keeps one row at the quote's rate.
        return (new TaxCalculator)->byRate($bases === [] ? [$defaultRate => $price] : $bases, $price, $included);
    }

    /** @param  iterable<QuoteItem>  $items */
    private function netOf(int $price, iterable $items): int
    {
        return $this->prices_include_vat
            ? $price - self::computeVat($price, $items, $this->vatTime(), true)['vat_amount']
            : $price;
    }

    /**
     * The pure sums recalculateTotal() persists — pulled out so
     * App\Quotes\Http\Controllers\QuoteController::preview() can run the
     * same arithmetic on an unsaved quote's request-built items without a
     * second, drifting copy of it.
     *
     * total and subtotal both sum each charged item's discountedLineTotal()
     * (matching AcceptQuote and buildPreviewQuote), excluding included lines
     * whose lineTotal() is zero. The quote-level discount then resolves once
     * against that subtotal (DiscountCalculator::resolve()), and net is
     * subtotal minus that single resolved amount.
     *
     * @param  iterable<QuoteItem>  $items
     * @return array{total: int, discount_amount: int, net: int}
     */
    public static function computeTotals(iterable $items, ?DiscountType $discountType, ?int $discountValue): array
    {
        $items = collect($items)->filter(fn (QuoteItem $item) => $item->isCharged());
        $subtotal = $items->sum(fn (QuoteItem $item) => $item->discountedLineTotal());
        $discountAmount = DiscountCalculator::resolve($subtotal, $discountType, $discountValue);

        return [
            'total' => $subtotal,
            'discount_amount' => $discountAmount,
            'net' => $subtotal - $discountAmount,
        ];
    }

    /** Derived from the price and discount_amount so frozen legacy rows whose total predates item discounts still match their lines. */
    public function subtotal(): int
    {
        return $this->priced() + (int) $this->discount_amount;
    }

    /**
     * The quote as a client reads it. With discount_hidden, every discount is
     * folded into the line prices: each rate's net from rateLines() is shared
     * out over that rate's lines, so the per-rate nets and the VAT a renderer
     * recomputes from the lines match what the row froze. Never saved.
     *
     * ponytail: unit_price is floored to amount / quantity, so "3 × 68,52 €"
     * can trail the line amount by up to quantity − 1 cents.
     */
    public function asSeenByClient(): self
    {
        // Accepted without a rate the choice is frozen, and the invoice prints these lines.
        if (! $this->discount_hidden || $this->hasSlider() || ($this->isConfigurable() && $this->status !== QuoteStatus::Accepted)) {
            return $this;
        }

        $nets = $this->chargedByRate();
        $items = $this->items->map(fn (QuoteItem $item) => clone $item);
        // Eine Verrechnung bleibt, wie sie ist; der Rabatt verteilt sich nur auf die Zeilen darueber.
        $deductions = $items->filter(fn (QuoteItem $item) => $item->isCharged() && $item->discountedLineTotal() < 0)
            ->groupBy(fn (QuoteItem $item) => $this->rateOf($item))
            ->map(fn ($group) => $group->sum(fn (QuoteItem $item) => $item->discountedLineTotal()));

        foreach ($items->filter(fn (QuoteItem $item) => $item->isCharged() && $item->discountedLineTotal() > 0)->groupBy(fn (QuoteItem $item) => $this->rateOf($item)) as $key => $group) {
            $amounts = DiscountCalculator::spread($group->map(fn (QuoteItem $item) => $item->discountedLineTotal())->all(), ($nets[$key] ?? 0) - ($deductions[$key] ?? 0));

            foreach ($group as $index => $item) {
                $item->unit_price = intdiv($amounts[$index], $item->quantity);
                $item->discount_type = null;
                $item->discount_value = null;
                $item->discount_amount = $item->lineTotal() - $amounts[$index];
            }
        }

        $client = clone $this;
        $client->forceFill(['total' => $this->priced(), 'discount_type' => null, 'discount_value' => null, 'discount_amount' => 0]);
        $client->setRelation('items', $items);

        return $client;
    }

    /**
     * Freezes vat_mode, vat_rate, vat_note and vat_amount onto this quote
     * from the tenant's current settings and this quote's own already-
     * rounded net. App\Quotes\Actions\SendQuote is the only caller, and
     * calls this before flipping status to sent — the quote's own row still
     * reads draft in the database at that point, so booted()'s immutability
     * guard above has nothing to say about it yet.
     *
     * Once these four columns are populated, QuoteData::fromModel() reads
     * them straight off the row and never falls through to
     * StudioSettings::current() again — that is what makes a later change to
     * the tenant's VAT mode alter nothing an already-sent quote renders.
     */
    public function snapshotVat(): void
    {
        $items = $this->items()->get();
        $included = (bool) $this->prices_include_vat;
        $price = $included ? $this->unfrozenPrice() : (int) $this->net;
        $vat = self::computeVat($price, $items, $this->vatTime(), $included);

        $this->update([
            ...$vat,
            ...($included ? ['net' => $price - $vat['vat_amount']] : []),
            'tax_lines' => self::taxLinesFor($vat['vat_mode'], $vat['vat_rate'], $price, $items, $this->vatTime(), $included),
            'vat_covers_time' => true,
        ]);
    }

    /**
     * ADR-0006: what the client was offered, per category. Under § 19 the rate is zero.
     *
     * @param  iterable<QuoteItem>  $items
     * @return list<array{category: string, rate: int, net: int, vat: int}>
     */
    public static function taxLinesFor(string $mode, int $rate, int $price, iterable $items, int $time = 0, bool $included = false): array
    {
        if ($mode !== 'small_business') {
            $categories = collect($items)
                ->filter(fn (QuoteItem $item) => $item->isCharged())
                ->mapWithKeys(fn (QuoteItem $item) => [$item->vat_rate ?? $rate => $item->taxCategory()]);

            // The hours sit at the quote's own rate, which is the standard one.
            return array_map(
                fn (array $line) => ['category' => ($categories[$line['rate']] ?? TaxCategory::Standard)->value, ...$line],
                self::rateLines($items, $rate, $price, $time, $included),
            );
        }

        $weights = $time > 0 ? [TaxCategory::Standard->value => $time] : [];

        foreach (collect($items)->filter(fn (QuoteItem $item) => $item->isCharged()) as $item) {
            $category = $item->taxCategory()->value;
            $weights[$category] = ($weights[$category] ?? 0) + $item->discountedLineTotal();
        }

        $weights = array_filter($weights) ?: [TaxCategory::Standard->value => 1];
        arsort($weights);

        return collect(DiscountCalculator::spread($weights, $price))
            ->map(fn (int $share, string $category) => ['category' => $category, 'rate' => 0, 'net' => $share, 'vat' => 0])
            ->values()
            ->all();
    }

    /**
     * #412: the Entgelt by tax rate — § 14 Abs. 4 Nr. 7 UStG. One line at the
     * quote's own rate for every quote whose lines carry no rate of their
     * own, which is every quote written before this existed; empty under the
     * small-business rule, where there is no rate to break out.
     *
     * @return list<array{rate: int, net: int, vat: int}>
     */
    public function vatLines(): array
    {
        if ($this->vat_mode !== 'standard') {
            return [];
        }

        if ($this->isImported()) {
            return $this->tax_lines;
        }

        return self::rateLines($this->items, (int) $this->vat_rate, $this->priced(), $this->vatTime(), (bool) $this->prices_include_vat);
    }

    /** vatLines() with the category behind each rate, which a rate alone no longer tells once it was corrected. */
    public function categoryLines(): array
    {
        if ($this->vat_mode !== 'standard') {
            return [];
        }

        if ($this->isImported()) {
            return array_map(fn (array $line) => ['category' => $line['category'] ?? TaxCategory::ofRate($line['rate'])->value, ...$line], $this->tax_lines);
        }

        return self::taxLinesFor($this->vat_mode, (int) $this->vat_rate, $this->priced(), $this->items, $this->vatTime(), (bool) $this->prices_include_vat);
    }

    /** Under § 19 the quote has one rate, also after the switch gave its reduced lines one of their own. */
    public function rateOf(QuoteItem $item): int
    {
        return (int) ($this->vat_mode === 'small_business' ? $this->vat_rate : $item->vat_rate ?? $this->vat_rate);
    }

    /** @return array<int, int> rate => what the lines at it are charged after the quote's discount */
    public function chargedByRate(int $time = 0): array
    {
        if ($this->vat_mode === 'small_business') {
            return [(int) $this->vat_rate => $this->priced()];
        }

        $included = (bool) $this->prices_include_vat;

        return (new TaxCalculator)->bases(self::rateLines($this->items, (int) $this->vat_rate, $this->priced(), $time, $included), $included);
    }

    /**
     * The pure VAT snapshot snapshotVat() persists — see computeTotals()'s
     * docblock for why this is split out the same way.
     *
     * vat_amount reuses DiscountCalculator::resolve() rather than a second
     * rounding rule: a VAT rate is a percentage of a base exactly like a
     * discount is, round-half-up, computed off net (Q-03's one rounding),
     * never off an unrounded intermediate line.
     *
     * #412: with lines at their own rates it is the sum over the rate lines
     * instead — the same rounding, applied once per rate rather than once,
     * so the total still matches the rows a client reads.
     *
     * @param  iterable<QuoteItem>  $items
     * @return array{vat_mode: string, vat_rate: int, vat_note: ?string, vat_amount: int}
     */
    public static function computeVat(int $price, iterable $items = [], int $time = 0, bool $included = false): array
    {
        $mode = StudioSettings::current()->vat_mode;
        $rate = TaxContext::for(now())->rate(TaxCategory::Standard);

        return [
            'vat_mode' => $mode,
            'vat_rate' => $rate,
            // Only small_business prints anything — see the mockup and
            // QuoteData: standard shows a computed VAT line instead, so it
            // has no use for the note text.
            'vat_note' => $mode === 'small_business' ? StudioSettings::current()->vat_note : null,
            // § 19 UStG: no rate is charged, so a line's own rate is ignored
            // rather than broken out against a base that carries no tax.
            'vat_amount' => $mode === 'small_business'
                ? 0
                : collect(self::rateLines($items, $rate, $price, $time, $included))->sum('vat'),
        ];
    }

    protected static function newFactory(): Factory
    {
        return QuoteFactory::new();
    }
}

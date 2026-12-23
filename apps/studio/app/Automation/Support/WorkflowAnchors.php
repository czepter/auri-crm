<?php

namespace App\Automation\Support;

use App\Automation\Models\Campaign;
use App\Automation\Models\WorkflowRun;
use App\Crm\Enums\StageAnchor;
use App\Crm\Enums\StagePipeline;
use App\Crm\Enums\TaskAudience;
use App\Crm\Models\ClientCase;
use App\Crm\Support\CrmVocabulary;
use App\Models\StudioSettings;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\PaymentInstallment;
use App\Quotes\Enums\QuoteStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The date a relative_date wait counts from, on the studio's wall clock.
 * A date column is the start of that day in the studio's zone, a timestamp
 * keeps its time. null when the case has no such date: an open quote, rate,
 * task or gallery is what carries one, a recurring date is the occurrence
 * its yearly run serves, a campaign is the next one not yet past, a voucher is the case's own while it is open.
 */
class WorkflowAnchors
{
    public const FROM_CASE = ['inquiry_captured', 'quote_valid_until', 'installment_due', 'questionnaire_due', 'shoot_date', 'delivered', 'gallery_expiry'];

    public function __construct(
        private readonly CrmVocabulary $stages,
        private readonly WorkflowClock $clock,
    ) {}

    /**
     * When a relative_date wait wakes, null while its anchor has no date.
     *
     * @param  array<string, mixed>  $params
     */
    public function wake(array $params, ClientCase $case, ?WorkflowRun $run = null): ?CarbonImmutable
    {
        $anchor = $this->date($params['anchor'], $case, $run);

        return $anchor === null ? null : $this->clock->offset(
            $anchor,
            $params['direction'] === 'before' ? -$params['amount'] : $params['amount'],
            $params['unit'],
            $params['time'] ?? null,
        );
    }

    public function date(string $anchor, ClientCase $case, ?WorkflowRun $run = null): ?CarbonImmutable
    {
        $zone = StudioSettings::current()->localTimezone();
        $value = match ($anchor) {
            'recurring_date' => $run?->occurs_on?->toDateString(),
            'inquiry_captured' => $case->lead?->captured_at,
            'quote_valid_until' => $case->quotes()->where('status', QuoteStatus::Sent)->whereNotNull('valid_until')->first()?->valid_until?->toDateString(),
            // AURIC-326: only a rate the client has an invoice for.
            'installment_due' => $case->paymentPlan?->installments()
                ->whereIn('status', [PaymentInstallmentStatus::Scheduled, PaymentInstallmentStatus::Invoiced])
                ->whereNotNull('due_on')
                ->invoiced()
                ->with('invoice')
                ->get()
                ->map(fn (PaymentInstallment $rate) => $rate->owedFrom())
                ->min()
                ?->toDateString(),
            'questionnaire_due' => $case->tasks()->open()->where('audience', TaskAudience::Client)->whereNotNull('due_on')->min('due_on'),
            'shoot_date' => $case->shoots()->uncancelled()->whereNotNull('date')->reorder()->orderByDesc('is_primary')->orderBy('date')->first()?->date?->toDateString(),
            'delivered' => $case->primaryShoot()
                ->where('status', $this->stages->anchored(StagePipeline::Project, StageAnchor::Delivered)?->key)
                ->first()?->status_entered_at,
            'gallery_expiry' => $case->galleries()->whereNotNull('expires_at')->orderBy('expires_at')->first()?->expires_at,
            'voucher_expiry' => ($voucher = $case->voucher) !== null && $voucher->isOpen() ? $voucher->expires_on->toDateString() : null,
            'campaign_date' => Campaign::query()->where('date', '>=', CarbonImmutable::now($zone)->toDateString())->orderBy('date')->first()?->date?->toDateString(),
            default => null,
        };

        return match (true) {
            $value === null => null,
            $value instanceof CarbonInterface => CarbonImmutable::instance($value)->setTimezone($zone),
            default => CarbonImmutable::parse($value, $zone),
        };
    }

    /**
     * AURIC-326: no date yet, but one is coming: a rate on a live plan still
     * waits for its invoice. A wait on it parks instead of stopping, and
     * RescheduleWaitingRuns wakes it once the invoice is issued.
     */
    public function awaited(string $anchor, ClientCase $case): bool
    {
        return $anchor === 'installment_due'
            && $case->paymentPlan?->isSettled() === false
            && $case->paymentPlan->installments()
                ->whereIn('status', PaymentInstallmentStatus::open())
                ->notInvoiced()
                ->exists();
    }
}

<?php

namespace App\Crm\Screens;

use App\Crm\Data\UpcomingData;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Models\User;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Overdue first, then by date. */
class ReadUpcoming
{
    private const QUOTE_DAYS = 7;

    private const SHOOT_DAYS = 14;

    /** @return list<UpcomingData> */
    public function __invoke(ClientCase $project, User $viewer): array
    {
        $base = "/auftraege/{$project->public_id}";

        $manages = $viewer->can('managePaymentPlan', $project);
        $invoices = $manages ? $this->invoices($project) : collect();

        $quotes = $project->quotes()->own()
            ->where('status', QuoteStatus::Sent)
            ->whereDate('valid_until', '>=', today()->toDateString())
            ->whereDate('valid_until', '<=', today()->addDays(self::QUOTE_DAYS)->toDateString())
            ->get()
            ->map(fn (Quote $quote) => $this->item("quote-{$quote->public_id}", 'quoteExpiring', $quote->number, $quote->valid_until, "/angebote/{$quote->public_id}"));

        $tasks = $project->tasks()->open()
            ->whereDate('due_on', '<=', today()->toDateString())
            ->get()
            ->map(fn (Task $task) => $this->item("task-{$task->public_id}", 'task', $task->title, $task->due_on, "{$base}/aufgaben", $task->due_on->lt(today())));

        $shoots = $project->shoots()->uncancelled()
            ->whereDate('date', '>=', today()->toDateString())
            ->whereDate('date', '<=', today()->addDays(self::SHOOT_DAYS)->toDateString())
            ->get()
            ->map(fn (Shoot $shoot) => $this->item("shoot-{$shoot->public_id}", 'shoot', $shoot->label ?? $shoot->kind, $shoot->date, "{$base}/shootings"));

        return collect()
            ->concat($this->missingInvoice($project, $manages))
            ->concat($invoices)
            ->concat($quotes)
            ->concat($tasks)
            ->concat($shoots)
            ->sort(fn (UpcomingData $a, UpcomingData $b) => [! $a->overdue, $a->date] <=> [! $b->overdue, $b->date])
            ->values()
            ->all();
    }

    /** @return Collection<int, UpcomingData> */
    private function missingInvoice(ClientCase $project, bool $manages): Collection
    {
        $rates = PaymentInstallment::query()
            ->missingInvoice()
            ->whereHas('plan', fn (Builder $plan) => $plan->where('case_id', $project->id))
            ->orderBy('due_on')
            ->get();

        if ($rates->isEmpty()) {
            return collect();
        }

        return collect([$this->item(
            'invoice-missing',
            'invoiceMissing',
            null,
            $rates->first()->due_on,
            null,
            amount: $rates->sum(fn (PaymentInstallment $rate) => $rate->remaining()),
            installment: $manages ? $rates->first()->public_id : null,
        )]);
    }

    /** @return Collection<int, UpcomingData> */
    private function invoices(ClientCase $project): Collection
    {
        return Invoice::query()
            ->where('case_id', $project->id)
            ->whereNull('cancelled_at')
            ->with('installments')
            ->get()
            ->map(function (Invoice $invoice) {
                $href = "/rechnungen/{$invoice->public_id}";
                $late = $invoice->installments->filter(fn (PaymentInstallment $rate) => $rate->isLate());

                if ($late->isNotEmpty()) {
                    return $this->item("invoice-{$invoice->public_id}", 'invoiceOverdue', $invoice->number, $late->map->payableOn()->min(), $href, true, $invoice->overdueAmount());
                }

                return $invoice->sent_at === null && ! $invoice->isImported() && ! $invoice->isPaid()
                    ? $this->item("invoice-{$invoice->public_id}", 'invoiceUnsent', $invoice->number, $invoice->issued_at, $href)
                    : null;
            })
            ->filter()
            ->values();
    }

    private function item(string $key, string $kind, ?string $title, CarbonInterface $date, ?string $href, bool $overdue = false, ?int $amount = null, ?string $installment = null): UpcomingData
    {
        return new UpcomingData(
            key: $key,
            kind: $kind,
            title: $title,
            date: $date->format('Y-m-d'),
            overdue: $overdue,
            days: $overdue ? (int) $date->copy()->startOfDay()->diffInDays(today()) : 0,
            amount: $amount,
            href: $href,
            installment: $installment,
        );
    }
}

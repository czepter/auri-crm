<?php

namespace App\Reporting\Support;

use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\ProjectType;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Support\InvoiceFigures;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * S-13's money half: what a booked project is worth, and what a client is
 * worth across all of theirs.
 *
 * Reads payment plan totals rather than quote totals. A quote is what the
 * studio offered; a plan is what it will actually invoice, and by the time a
 * project is booked the second is the true one.
 */
class RevenueReport
{
    /**
     * Booked projects and their totals for a window, keyed on the booking
     * date — the moment the money became an obligation rather than a hope.
     *
     * @return array{projects: int, revenue: int, averagePerProject: int|null}
     */
    public static function forWindow(CarbonInterface $from, CarbonInterface $to, ?ProjectType $type = null): array
    {
        $query = PaymentPlan::query()
            ->join('cases', 'cases.id', '=', 'payment_plans.case_id')
            ->whereBetween('cases.booked_at', [$from, $to]);

        ProjectFilter::apply($query, $type, 'payment_plans.case_id');

        $plans = $query->get(['payment_plans.case_id', 'payment_plans.total']);

        $booked = (int) $plans->sum('total');
        $count = $plans->count();
        $bookedCaseIds = $plans->pluck('case_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        $ownFree = self::ownFreeInstallments($from, $to, $type);
        $ownCredits = self::ownLiveCredits($from, $to, $type);

        $bookedAdjustments = (int) $ownFree->whereIn('case_id', $bookedCaseIds)->sum('amount')
            - (int) $ownCredits->whereIn('case_id', $bookedCaseIds)->sum('amount');
        $bookedNet = $booked + $bookedAdjustments;

        return [
            'projects' => $count,
            'revenue' => $booked
                + (int) self::importedInvoices($from, $to, $type)->sum('gross')
                - (int) self::importedCredits($from, $to, $type)->sum('amount')
                + (int) $ownFree->sum('amount')
                - (int) $ownCredits->sum('amount'),
            // Null on nothing booked, the same rule the rates follow: an
            // average of no projects is not €0. Imports describe no booked project.
            'averagePerProject' => $count === 0 ? null : (int) round($bookedNet / $count),
        ];
    }

    /**
     * Umsatz je Kunde, best first. Scoped to the primary contact of each
     * booked project — a partner or a planner on the same project is not a
     * second paying client, and counting them as one would double the
     * studio's revenue.
     *
     * @return list<array{id: int, name: string, projects: int, revenue: int}>
     */
    public static function perContact(CarbonInterface $from, CarbonInterface $to, ?ProjectType $type = null, int $limit = 10): array
    {
        $query = Contact::query()
            ->join('case_contacts', 'case_contacts.contact_id', '=', 'contacts.id')
            ->join('cases', 'cases.id', '=', 'case_contacts.case_id')
            ->leftJoin('payment_plans', 'payment_plans.case_id', '=', 'cases.id')
            ->where('case_contacts.role', CaseContactRole::Primary->value)
            ->whereBetween('cases.booked_at', [$from, $to])
            ->groupBy('contacts.id', 'contacts.name')
            ->selectRaw('contacts.id, contacts.name, count(distinct cases.id) as projects, coalesce(sum(payment_plans.total), 0) as revenue');

        ProjectFilter::apply($query, $type, 'case_contacts.case_id');

        $rows = $query->get()
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'name' => $row->name,
                'projects' => (int) $row->projects,
                'revenue' => (int) $row->revenue,
            ])
            ->keyBy('id');

        foreach (self::importedInvoices($from, $to, $type)->whereNotNull('contact_id')->groupBy('contact_id') as $contactId => $invoices) {
            $row = $rows->get($contactId) ?? ['id' => (int) $contactId, 'name' => $invoices->first()->contact->name, 'projects' => 0, 'revenue' => 0];
            $row['revenue'] += (int) $invoices->sum('gross');
            $rows->put($contactId, $row);
        }

        foreach (self::importedCredits($from, $to, $type)->whereNotNull('invoice.contact_id')->groupBy('invoice.contact_id') as $contactId => $notes) {
            $row = $rows->get($contactId) ?? ['id' => (int) $contactId, 'name' => $notes->first()->invoice->contact->name, 'projects' => 0, 'revenue' => 0];
            $row['revenue'] -= (int) $notes->sum('amount');
            $rows->put($contactId, $row);
        }

        foreach (self::ownFreeInstallments($from, $to, $type)->whereNotNull('contact_id')->groupBy('contact_id') as $contactId => $entries) {
            $row = $rows->get($contactId) ?? ['id' => (int) $contactId, 'name' => $entries->first()['contact_name'], 'projects' => 0, 'revenue' => 0];
            $row['revenue'] += (int) $entries->sum('amount');
            $rows->put($contactId, $row);
        }

        foreach (self::ownLiveCredits($from, $to, $type)->whereNotNull('contact_id')->groupBy('contact_id') as $contactId => $entries) {
            $row = $rows->get($contactId) ?? ['id' => (int) $contactId, 'name' => $entries->first()['contact_name'], 'projects' => 0, 'revenue' => 0];
            $row['revenue'] -= (int) $entries->sum('amount');
            $rows->put($contactId, $row);
        }

        return $rows->reject(fn (array $row) => $row['projects'] === 0 && $row['revenue'] <= 0)->sortByDesc('revenue')->take($limit)->values()->all();
    }

    /**
     * Net revenue adjustment (own free installments minus own live credit notes)
     * per case_id. Shared by forWindow(), perProjectType(), and BookingFunnel::bySource()
     * so every screen on /auswertungen applies the exact same revenue formula.
     *
     * @param  list<int>  $caseIds
     * @return array<int, int>
     */
    public static function netAdjustmentsByCase(array $caseIds, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        if ($caseIds === []) {
            return [];
        }

        $adjustments = [];

        foreach (self::ownFreeInstallments($from, $to, null, $caseIds) as $entry) {
            if ($entry['case_id'] === null) {
                continue;
            }

            $adjustments[$entry['case_id']] = ($adjustments[$entry['case_id']] ?? 0) + $entry['amount'];
        }

        foreach (self::ownLiveCredits($from, $to, null, $caseIds) as $entry) {
            if ($entry['case_id'] === null) {
                continue;
            }

            $adjustments[$entry['case_id']] = ($adjustments[$entry['case_id']] ?? 0) - $entry['amount'];
        }

        return $adjustments;
    }

    /**
     * Imported invoices without a payment plan, by issue date, gross, cancelled
     * ones out. A project with a payment plan leaves imports out so they never
     * double-count payment_plans.total.
     *
     * @return Collection<int, Invoice>
     */
    private static function importedInvoices(CarbonInterface $from, CarbonInterface $to, ?ProjectType $type): Collection
    {
        $query = Invoice::query()
            ->imported()
            ->whereBetween('issued_at', [$from, $to])
            ->withSum('installments as gross', 'amount')
            ->with('contact');

        self::countingImported($query, $type);

        return $query->get();
    }

    /**
     * Imported credit notes on imported invoices without a payment plan,
     * by their own date, under the same rule as their invoice.
     *
     * @return Collection<int, CreditNote>
     */
    private static function importedCredits(CarbonInterface $from, CarbonInterface $to, ?ProjectType $type): Collection
    {
        return CreditNote::query()
            ->imported()
            ->whereBetween('issued_at', [$from, $to])
            ->whereHas('invoice', fn ($invoice) => self::countingImported($invoice->imported(), $type))
            ->with('invoice.contact')
            ->get();
    }

    /**
     * Live own free installments (outside any payment plan — standalone free
     * invoices with or without a planned project, plus free #480 positions on
     * combi invoices), keyed by invoice issue date.
     *
     * @param  list<int>|null  $caseIds
     * @return Collection<int, array{case_id: ?int, contact_id: ?int, contact_name: string, amount: int}>
     */
    private static function ownFreeInstallments(
        ?CarbonInterface $from,
        ?CarbonInterface $to,
        ?ProjectType $type,
        ?array $caseIds = null,
    ): Collection {
        $rows = PaymentInstallment::query()
            ->whereNull('payment_plan_id')
            ->whereNull('cancelled_at')
            ->whereHas('invoice', function (Builder $invoice) use ($from, $to, $type, $caseIds): void {
                $invoice->own()->whereNull('cancelled_at');

                if ($from !== null && $to !== null) {
                    $invoice->whereBetween('issued_at', [$from, $to]);
                }

                if ($caseIds !== null) {
                    $invoice->whereIn('case_id', $caseIds);
                }

                ProjectFilter::apply($invoice, $type, 'invoices.case_id');
            })
            ->with(['invoice.contact', 'invoice.case.clientContacts'])
            ->get();

        return $rows->map(function (PaymentInstallment $row): array {
            $invoice = $row->invoice;
            $primary = $invoice?->case?->primaryContact() ?? $invoice?->contact;

            return [
                'case_id' => $invoice?->case_id === null ? null : (int) $invoice->case_id,
                'contact_id' => $primary?->id,
                'contact_name' => $primary?->name ?? '',
                'amount' => (int) $row->amount,
            ];
        })->filter(fn (array $entry) => $entry['amount'] > 0)->values();
    }

    /**
     * Own credit notes against live revenue installments (live plan rates of
     * booked projects plus live free installments), keyed by credit-note date.
     * Never double-deducts cancelled plan rates already removed from
     * payment_plans.total.
     *
     * @param  list<int>|null  $caseIds
     * @return Collection<int, array{case_id: ?int, contact_id: ?int, contact_name: string, amount: int}>
     */
    private static function ownLiveCredits(
        ?CarbonInterface $from,
        ?CarbonInterface $to,
        ?ProjectType $type,
        ?array $caseIds = null,
    ): Collection {
        $notes = CreditNote::query()
            ->own()
            ->when($from !== null && $to !== null, fn (Builder $q) => $q->whereBetween('issued_at', [$from, $to]))
            ->whereHas('invoice', function (Builder $invoice) use ($type, $caseIds): void {
                $invoice->own()->whereNull('cancelled_at');

                if ($caseIds !== null) {
                    $invoice->whereIn('case_id', $caseIds);
                }

                ProjectFilter::apply($invoice, $type, 'invoices.case_id');
            })
            ->with(['invoice.installments.plan', 'invoice.items', 'invoice.creditNotes', 'invoice.contact', 'invoice.case.clientContacts'])
            ->get();

        return $notes->map(function (CreditNote $note): array {
            $invoice = $note->invoice;
            $includePlan = $invoice?->case?->booked_at !== null;
            $amount = $invoice === null
                ? 0
                : InvoiceFigures::creditAmountForLiveInstallments($invoice, $note, includePlan: $includePlan);
            $primary = $invoice?->case?->primaryContact() ?? $invoice?->contact;

            return [
                'case_id' => $invoice?->case_id === null ? null : (int) $invoice->case_id,
                'contact_id' => $primary?->id,
                'contact_name' => $primary?->name ?? '',
                'amount' => $amount,
            ];
        })->filter(fn (array $entry) => $entry['amount'] > 0)->values();
    }

    private static function countingImported(Builder $invoices, ?ProjectType $type): void
    {
        $invoices->whereNull('cancelled_at')
            ->where(fn ($invoice) => $invoice->whereNull('case_id')->orWhereNotIn('case_id', PaymentPlan::query()->select('case_id')));

        ProjectFilter::apply($invoices, $type, 'invoices.case_id');
    }

    /**
     * Was ein Auftrag je Projekttyp im Schnitt bringt, bester zuerst.
     *
     * Der Schnitt ist Umsatz durch Aufträge desselben Typs, nicht der
     * Studio-Schnitt nach Typ aufgeteilt: eine Hochzeit und ein Portrait
     * teilen sich keinen Durchschnitt.
     *
     * @return list<array{type: string, label: string, projects: int, revenue: int, average: int}>
     */
    public static function perProjectType(CarbonInterface $from, CarbonInterface $to): array
    {
        $cases = ClientCase::query()
            ->leftJoin('payment_plans', 'payment_plans.case_id', '=', 'cases.id')
            ->whereBetween('cases.booked_at', [$from, $to])
            ->selectRaw('cases.id, cases.type, coalesce(payment_plans.total, 0) as plan_total')
            ->toBase()
            ->get();

        $caseIds = $cases->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $adjustments = self::netAdjustmentsByCase($caseIds, $from, $to);

        return $cases
            ->groupBy('type')
            ->map(function (Collection $group, string $rawType) use ($adjustments): array {
                $type = ProjectType::tryFrom($rawType);
                $projects = $group->pluck('id')->unique()->count();
                $revenue = (int) $group->sum(fn ($row) => (int) $row->plan_total + ($adjustments[(int) $row->id] ?? 0));

                return [
                    'type' => $rawType,
                    'label' => $type?->label() ?? $rawType,
                    'projects' => $projects,
                    'revenue' => $revenue,
                    'average' => $projects === 0 ? 0 : (int) round($revenue / $projects),
                ];
            })
            ->sortByDesc('average')
            ->values()
            ->all();
    }
}

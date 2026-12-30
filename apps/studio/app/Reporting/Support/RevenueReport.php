<?php

namespace App\Reporting\Support;

use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\ProjectType;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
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

        $plans = $query->get(['payment_plans.total']);

        $booked = (int) $plans->sum('total');
        $count = $plans->count();

        $ownPlanCredits = self::ownPlanCredits($from, $to, $type);

        return [
            'projects' => $count,
            'revenue' => $booked
                + (int) self::standaloneInvoices($from, $to, $type)->sum('gross')
                - (int) self::standaloneCredits($from, $to, $type)->sum('amount')
                - (int) $ownPlanCredits->sum('amount'),
            // Null on nothing booked, the same rule the rates follow: an
            // average of no projects is not €0. Imports describe no booked project.
            'averagePerProject' => $count === 0 ? null : (int) round($booked / $count),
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

        foreach (self::standaloneInvoices($from, $to, $type)->whereNotNull('contact_id')->groupBy('contact_id') as $contactId => $invoices) {
            $row = $rows->get($contactId) ?? ['id' => (int) $contactId, 'name' => $invoices->first()->contact->name, 'projects' => 0, 'revenue' => 0];
            $row['revenue'] += (int) $invoices->sum('gross');
            $rows->put($contactId, $row);
        }

        foreach (self::standaloneCredits($from, $to, $type)->whereNotNull('invoice.contact_id')->groupBy('invoice.contact_id') as $contactId => $notes) {
            $row = $rows->get($contactId) ?? ['id' => (int) $contactId, 'name' => $notes->first()->invoice->contact->name, 'projects' => 0, 'revenue' => 0];
            $row['revenue'] -= (int) $notes->sum('amount');
            $rows->put($contactId, $row);
        }

        foreach (self::ownPlanCredits($from, $to, $type)->whereNotNull('contact_id')->groupBy('contact_id') as $contactId => $entries) {
            $row = $rows->get($contactId) ?? ['id' => (int) $contactId, 'name' => $entries->first()['contact_name'], 'projects' => 0, 'revenue' => 0];
            $row['revenue'] -= (int) $entries->sum('amount');
            $rows->put($contactId, $row);
        }

        return $rows->reject(fn (array $row) => $row['projects'] === 0 && $row['revenue'] <= 0)->sortByDesc('revenue')->take($limit)->values()->all();
    }

    /**
     * Invoices without a payment plan (imported and own standalone free invoices),
     * by issue date, gross, cancelled ones out. A project with a payment plan is
     * left out: its plan total already stands for it.
     *
     * @return Collection<int, Invoice>
     */
    private static function standaloneInvoices(CarbonInterface $from, CarbonInterface $to, ?ProjectType $type): Collection
    {
        $query = Invoice::query()
            ->whereBetween('issued_at', [$from, $to])
            ->withSum('installments as gross', 'amount')
            ->with('contact');

        self::counting($query, $type);

        return $query->get();
    }

    /**
     * Credit notes on invoices without a payment plan (imported and own),
     * by their own date, under the same rule as their invoice.
     *
     * @return Collection<int, CreditNote>
     */
    private static function standaloneCredits(CarbonInterface $from, CarbonInterface $to, ?ProjectType $type): Collection
    {
        return CreditNote::query()
            ->whereBetween('issued_at', [$from, $to])
            ->whereHas('invoice', fn ($invoice) => self::counting($invoice, $type))
            ->with('invoice.contact')
            ->get();
    }

    /**
     * Own credit notes against live payment-plan installments of booked projects,
     * keyed by issue date so settled plans reflect kept revenue without
     * double-deducting rates already removed from payment_plans.total.
     *
     * @return Collection<int, array{contact_id: ?int, contact_name: string, amount: int}>
     */
    private static function ownPlanCredits(CarbonInterface $from, CarbonInterface $to, ?ProjectType $type): Collection
    {
        $notes = CreditNote::query()
            ->own()
            ->whereBetween('issued_at', [$from, $to])
            ->whereHas('invoice', function (Builder $invoice) use ($type): void {
                $invoice->own()
                    ->whereNull('cancelled_at')
                    ->whereIn('case_id', PaymentPlan::query()->select('case_id'))
                    ->whereHas('case', fn (Builder $case) => $case->whereNotNull('booked_at'));

                ProjectFilter::apply($invoice, $type, 'invoices.case_id');
            })
            ->with(['invoice.installments', 'invoice.items', 'invoice.contact', 'invoice.case.clientContacts'])
            ->get();

        return $notes->map(function (CreditNote $note): array {
            $invoice = $note->invoice;
            $amount = $invoice === null
                ? 0
                : InvoiceFigures::creditAmountForLivePlanInstallments($invoice, $note);
            $primary = $invoice?->case?->primaryContact() ?? $invoice?->contact;

            return [
                'contact_id' => $primary?->id,
                'contact_name' => $primary?->name ?? '',
                'amount' => $amount,
            ];
        })->filter(fn (array $entry) => $entry['amount'] > 0)->values();
    }

    private static function counting(Builder $invoices, ?ProjectType $type): void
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
        return ClientCase::query()
            ->leftJoin('payment_plans', 'payment_plans.case_id', '=', 'cases.id')
            ->whereBetween('cases.booked_at', [$from, $to])
            ->groupBy('cases.type')
            ->selectRaw('cases.type, count(distinct cases.id) as projects, coalesce(sum(payment_plans.total), 0) as revenue')
            // The raw key, not Project's type accessor.
            ->toBase()
            ->get()
            ->map(function ($row) {
                $type = ProjectType::tryFrom($row->type);
                $projects = (int) $row->projects;
                $revenue = (int) $row->revenue;

                return [
                    'type' => $row->type,
                    'label' => $type?->label() ?? $row->type,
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

<?php

namespace App\Payments\Http\Controllers;

use App\Concerns\AuthorizesStaffSettings;
use App\Http\Controllers\Controller;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Support\InvoiceFigures;
use App\Settings\Support\StudioRecords;
use App\Tax\Support\TaxRates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * #416: the list the Steuerberater asks for. One row per issued invoice of
 * one year, in number order, then one per Gutschrift — Storno rows included, because an invoice that
 * was retired is part of the sequence and a gap in it is the question the
 * export exists to answer.
 *
 * Semicolons and a BOM: Excel opens a comma-separated UTF-8 file as one
 * column of mojibake, and nobody who needs this list will convert it first.
 */
class InvoiceExportController extends Controller
{
    use AuthorizesStaffSettings;

    private const COLUMNS = [
        'Nummer', 'Datum', 'Kunde', 'Projekt', 'Netto', 'Steuersatz', 'Steuer',
        'Brutto', 'bezahlt am', 'Status', 'Gutschriften', 'Importiert', 'Hinweis', 'Angerechnet', 'Zahlbetrag',
    ];

    public function __invoke(Request $request): StreamedResponse|RedirectResponse
    {
        $this->authorizeSettings();

        $year = (int) $request->validate([
            'jahr' => ['required', 'integer', 'min:2000', 'max:2100'],
        ])['jahr'];

        $invoices = Invoice::query()
            ->whereYear('issued_at', $year)
            ->with(['installments', 'creditNotes', 'contact', 'case', 'items'])
            ->orderBy('number')
            ->get();

        $notes = CreditNote::query()
            ->whereYear('issued_at', $year)
            ->with(['invoice.contact', 'invoice.case'])
            ->orderBy('number')
            ->get();

        $rows = [];

        foreach ($invoices->concat($notes) as $document) {
            try {
                $rows[] = $document instanceof Invoice ? $this->row($document) : $this->creditRow($document);
            } catch (Throwable $e) {
                report($e);

                return redirect()->back(fallback: '/rechnungen')->withErrors([
                    'export' => __('payments.exportFailed', ['number' => $document->number]),
                ]);
            }
        }

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');

            fwrite($out, "\u{FEFF}");
            fputcsv($out, self::COLUMNS, ';');

            foreach ($rows as $row) {
                fputcsv($out, $row, ';');
            }

            fclose($out);
        }, "rechnungen-{$year}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return list<string> */
    private function row(Invoice $invoice): array
    {
        $figures = InvoiceFigures::forInvoice($invoice);
        $credited = $invoice->creditedAmount();

        return [
            StudioRecords::cell($invoice->number),
            $invoice->issued_at->format('d.m.Y'),
            StudioRecords::cell($invoice->contact?->name) ?? '',
            StudioRecords::cell($invoice->case?->name) ?? '',
            // A deducted § 19 payment is revenue of its own row already.
            StudioRecords::euro($figures->net - $figures->offset),
            $figures->rateLabel(),
            StudioRecords::euro($figures->vat),
            StudioRecords::euro($figures->gross),
            $invoice->settledOn()?->format('d.m.Y') ?? '',
            __("payments.invoiceStatus.{$invoice->status()}"),
            $credited === 0 ? '' : StudioRecords::euro($credited),
            $invoice->isImported() ? 'ja' : '',
            $this->note($invoice, $figures),
            $figures->offset === 0 ? '' : StudioRecords::euro($figures->offset),
            StudioRecords::euro($figures->gross),
        ];
    }

    /** @return list<string> */
    private function creditRow(CreditNote $note): array
    {
        $figures = InvoiceFigures::forCreditNote($note);
        $invoice = $note->invoice;

        return [
            StudioRecords::cell($note->number),
            $note->issued_at->format('d.m.Y'),
            StudioRecords::cell($invoice->contact?->name) ?? '',
            StudioRecords::cell($invoice->case?->name) ?? '',
            StudioRecords::euro(-$figures->net),
            $figures->rateLabel(),
            StudioRecords::euro(-$figures->vat),
            StudioRecords::euro(-$figures->gross),
            '',
            __('payments.creditNote'),
            '',
            $note->isImported() ? 'ja' : '',
            collect([__('payments.creditNoteFor', ['number' => $invoice->number]), $this->perRate($figures, -1)])->filter()->implode('; '),
            '',
            StudioRecords::euro(-$figures->gross),
        ];
    }

    private function note(Invoice $invoice, InvoiceFigures $figures): string
    {
        $ticks = collect([
            $invoice->installments->contains->isUndatedTick() ? __('payments.tickUndated') : null,
            $invoice->installments->contains(fn ($row) => ! $row->isUndatedTick() && $row->isAmountlessTick()) ? __('payments.tickAmountless') : null,
        ])->filter()->implode(', ');

        return collect([$ticks, $this->perRate($figures)])->filter()->implode('; ');
    }

    private function perRate(InvoiceFigures $figures, int $sign = 1): string
    {
        return count($figures->rates) > 1
            ? collect($figures->ratesAfterOffset())
                ->map(fn (array $line) => sprintf(
                    '%s %%: %s € netto / %s € USt',
                    TaxRates::percent($line['rate']),
                    number_format($sign * $line['net'] / 100, 2, ',', '.'),
                    number_format($sign * $line['vat'] / 100, 2, ',', '.'),
                ))
                ->implode('; ')
            : '';
    }
}

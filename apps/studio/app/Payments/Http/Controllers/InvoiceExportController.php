<?php

namespace App\Payments\Http\Controllers;

use App\Concerns\AuthorizesStaffSettings;
use App\Http\Controllers\Controller;
use App\Payments\Models\Invoice;
use App\Payments\Support\InvoiceFigures;
use App\Quotes\Support\VatLines;
use App\Settings\Support\StudioRecords;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * #416: the list the Steuerberater asks for. One row per issued invoice of
 * one year, in number order — Storno rows included, because an invoice that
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

        $rows = [];

        foreach ($invoices as $invoice) {
            try {
                $rows[] = $this->row($invoice);
            } catch (Throwable $e) {
                report($e);

                return redirect()->back(fallback: '/rechnungen')->withErrors([
                    'export' => __('payments.exportFailed', ['number' => $invoice->number]),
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
            StudioRecords::euro($figures->net),
            $figures->rateLabel(),
            StudioRecords::euro($figures->vat),
            StudioRecords::euro($figures->gross + $figures->offset),
            $invoice->settledOn()?->format('d.m.Y') ?? '',
            __("payments.invoiceStatus.{$invoice->status()}"),
            $credited === 0 ? '' : StudioRecords::euro($credited),
            $invoice->isImported() ? 'ja' : '',
            $this->note($invoice, $figures),
            $figures->offset === 0 ? '' : StudioRecords::euro($figures->offset),
            StudioRecords::euro($figures->gross),
        ];
    }

    private function note(Invoice $invoice, InvoiceFigures $figures): string
    {
        $ticks = collect([
            $invoice->installments->contains->isUndatedTick() ? __('payments.tickUndated') : null,
            $invoice->installments->contains(fn ($row) => ! $row->isUndatedTick() && $row->isAmountlessTick()) ? __('payments.tickAmountless') : null,
        ])->filter()->implode(', ');

        $tax = count($figures->rates) > 1
            ? collect($figures->rates)
                ->map(fn (array $line) => sprintf(
                    '%s %%: %s € netto / %s € USt',
                    VatLines::percent($line['rate']),
                    number_format($line['net'] / 100, 2, ',', '.'),
                    number_format($line['vat'] / 100, 2, ',', '.'),
                ))
                ->implode('; ')
            : '';

        return collect([$ticks, $tax])->filter()->implode('; ');
    }
}

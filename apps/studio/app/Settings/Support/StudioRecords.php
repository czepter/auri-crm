<?php

namespace App\Settings\Support;

use App\Crm\Actions\DeriveCasePosition;
use App\Crm\Data\CaseRowData;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Kontakte und Projekte als Tabellenzeilen: die CSV-Downloads unter
 * Einstellungen › Export und das Archiv „Daten“ lesen dieselben.
 *
 * Semicolons and a BOM, like the invoice list (InvoiceExportController):
 * Excel opens a comma-separated UTF-8 file as one column of mojibake.
 */
class StudioRecords
{
    public const CONTACT_COLUMNS = ['Name', 'E-Mail', 'Telefon', 'Straße', 'PLZ', 'Ort'];

    public const PROJECT_COLUMNS = ['Projekt', 'Haupttermin', 'Ort', 'Stand', 'Kontakt'];

    public function __construct(private readonly DeriveCasePosition $position) {}

    /** Erased contacts are placeholders now; a spreadsheet of them is noise. */
    public function contactQuery(): Builder
    {
        return Contact::query()->whereNull('dsgvo_erased_at')->orderBy('name');
    }

    /** Booked only, as on /projekte: before the booking a project is an inquiry. */
    public function projectQuery(): Builder
    {
        return ClientCase::query()->booked()->orderBy('name');
    }

    /** @return Collection<int, array<int, string|null>> */
    public function contactRows(): Collection
    {
        return $this->contactQuery()->get()
            ->map(fn (Contact $contact) => [self::cell($contact->name), $contact->email, $contact->phone, $contact->street, $contact->postcode, $contact->city]);
    }

    /** @return Collection<int, array<int, string|null>> */
    public function projectRows(): Collection
    {
        return $this->projectQuery()
            ->with(['primaryShoot', 'lead', 'shoots', 'contacts', 'latestQuote'])
            ->get()
            ->map(fn (ClientCase $project) => CaseRowData::fromCase($project, $this->position))
            ->map(fn (CaseRowData $row) => [self::cell($row->name), $row->date, $row->venue, $row->position, self::cell($row->contact)]);
    }

    /**
     * @param  list<string>  $columns
     * @param  iterable<array<int, string|null>>  $rows
     */
    public static function csv(array $columns, iterable $rows): string
    {
        $out = fopen('php://temp', 'w+');

        fwrite($out, "\u{FEFF}");
        fputcsv($out, $columns, ';');

        foreach ($rows as $row) {
            fputcsv($out, $row, ';');
        }

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /** A cell Excel would read as a formula gets a leading apostrophe; imported numbers and names are foreign text. */
    public static function cell(?string $text): ?string
    {
        return $text !== null && preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'{$text}" : $text;
    }

    /** No thousands separator: a grouped number is a second thing for Excel to parse. */
    public static function euro(int $minorUnits): string
    {
        return number_format($minorUnits / 100, 2, ',', '');
    }
}

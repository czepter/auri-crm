<?php

namespace App\Documents\Support;

use App\Models\StudioSettings;
use Carbon\Carbon;
use Illuminate\Support\Arr;

/**
 * Every merge-field path this app resolves, named once — the single source
 * both docs/documents.md and DocumentTemplateController::preview() read
 * from, so the vocabulary a template author sees and the one a preview
 * renders against can never drift apart. Keep this list and
 * DocumentMergeData::forCase()'s array shape in sync: a path
 * here with nothing on that side resolves to an empty string forever, and a
 * path on that side with nothing here is undocumented.
 *
 * One exception, #412's `invoice.vatLines`: a list, not a string, because
 * § 14 Abs. 4 Nr. 7 UStG wants a row per tax rate and a template body cannot
 * loop. It is read by App\Payments\Support\InvoiceDocument and never by a
 * `{{ }}` placeholder, so it stays out of the map below — see
 * docs/documents.md.
 */
class MergeFieldVocabulary
{
    /** @var array<string, string> dot-path => a realistic sample value */
    private const SAMPLE = [
        'project.name' => 'Hochzeit Meier & Kowalski',
        'project.type' => 'Hochzeit',
        'project.bookedAt' => '14.06.2026',
        'contact.name' => 'Lena Meier',
        'contact.email' => 'lena@example.test',
        // §14 UStG wants the recipient's full name *and* address, so the
        // three billing-address columns M-06 added to contacts are part of
        // the vocabulary rather than something an invoice template has to
        // ask the studio to retype.
        'contact.street' => 'Gartenweg 4',
        'contact.postcode' => '22765',
        'contact.city' => 'Hamburg',
        // T-17's starters need the occasion's own date and the two figures a
        // quote states about itself. Resolved from the project's primary
        // shoot and its latest sent quote — see CaseMergeData and QuoteMergeData.
        'shoot.date' => '14.06.2026',
        'shoot.list' => '14.06.2026 (Gut Basthorst); 15.06.2026',
        'payment.depositDue' => '01.03.2026',
        'payment.plan' => 'Anzahlung 1.000,00 € bis 01.03.2026; Restzahlung 1.500,00 € bis 07.06.2026',
        'quote.number' => 'AN-2026-12',
        'quote.sentOn' => '04.09.2026',
        'quote.validUntil' => '30.09.2026',
        'quote.vatNote' => 'Alle Preise verstehen sich zzgl. 19 % Umsatzsteuer.',
        // C-17 (#253): the "Galerie online" letter carries link, password and
        // code, so the client does not hunt through three messages. Whoever
        // forwards that mail hands on the access — for a gallery that is
        // shared by messenger anyway, that is the normal case and not a new
        // hole.
        'gallery.title' => 'Meier & Kowalski — Hochzeitstag',
        'gallery.link' => 'https://bilder.nordlicht.example/hochzeit-meier-kowalski/afterwedding',
        'gallery.password' => 'basthorst2026',
        'gallery.downloadPin' => '4821',
        'gallery.expiresOn' => '28.08.2026',
        'studio.name' => 'Atelier Nordlicht Fotografie GmbH',
        'studio.legalForm' => 'GmbH',
        'studio.street' => 'Beispielstraße 12',
        'studio.postcode' => '20095',
        'studio.city' => 'Hamburg',
        'studio.country' => 'Deutschland',
        'studio.taxNumber' => '22/123/45678',
        'studio.vatId' => 'DE123456789',
        'studio.registerNumber' => 'HRB 12345',
        'studio.registerCourt' => 'Amtsgericht Hamburg',
        'studio.representative' => 'Alex Nordlicht',
        'studio.website' => 'https://nordlicht.example',
        'studio.email' => 'hallo@nordlicht.example',
        'studio.logoPath' => 'branding/sample/logo.png',
        'studio.bankHolder' => 'Atelier Nordlicht Fotografie GmbH',
        'studio.bankIban' => 'DE02 1203 0000 0000 2020 51',
        'studio.bankBic' => 'BYLADEM1001',
        // M-06 / T-15: the §14 UStG particulars an invoice carries and no
        // other document does. Every one of these resolves off the issued
        // installment; on any other document type they resolve to empty,
        // which is why an invoice template is the only place they belong.
        'invoice.number' => 'RE-2026-17',
        'invoice.date' => '15.08.2026',
        'invoice.servicePeriod' => '14.06.2026',
        'invoice.description' => 'Hochzeitsreportage — 1. Rate',
        'invoice.net' => '1.260,50 €',
        'invoice.vatRate' => '19 %',
        'invoice.vat' => '239,50 €',
        'invoice.gross' => '1.500,00 €',
        // Prints only under the small-business rule; the sample carries the
        // §19 sentence so a preview shows what that case looks like rather
        // than an empty line nobody can judge.
        'invoice.vatNote' => 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.',
        'invoice.dueOn' => '29.08.2026',
        'invoice.paymentTerm' => 'Zahlbar bis 29.08.2026 ohne Abzug.',
        // #409: the same figures with the sign reversed, plus the reference
        // § 31 Abs. 5 UStDV asks for — a Gutschrift must point "spezifisch
        // und eindeutig" at the invoice it corrects. No dueOn and no
        // paymentTerm: nothing is owed on a credit note, it is paid out.
        'reminder.amount' => '1.500,00 €',
        'reminder.dueOn' => '29.08.2026',
        'reminder.invoiceNumber' => 'RE-2026-17',
        'creditNote.number' => 'GS-2026-3',
        'creditNote.date' => '20.08.2026',
        'creditNote.servicePeriod' => '14.06.2026',
        'creditNote.description' => 'Hochzeitsreportage — 1. Rate',
        'creditNote.reason' => 'Zweite Kamera nicht erbracht',
        'creditNote.net' => '420,17 €',
        'creditNote.vatRate' => '19 %',
        'creditNote.vat' => '79,83 €',
        'creditNote.gross' => '500,00 €',
        'creditNote.refundAmount' => '500,00 €',
        'creditNote.vatNote' => 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.',
        'creditNote.invoiceNumber' => 'RE-2026-17',
        'creditNote.invoiceDate' => '15.08.2026',
    ];

    /** Only the inquiry automation fills these; no document offers them. */
    public const INQUIRY = [
        'inquiry.availability' => 'Ihr Wunschtermin am 14.06.2026 ist bei uns noch frei.',
        'inquiry.package' => 'Dazu passt unser Paket „Hochzeit Basis“, 1.500,00 €.',
    ];

    /** @return list<string> Every documented dot-path, e.g. "project.name". */
    public static function paths(): array
    {
        return array_keys(self::SAMPLE);
    }

    /**
     * Every `{{ path }}` in $body that this vocabulary does not know — E-10's
     * "an unresolved placeholder blocks sending, and names the field".
     *
     * MergeFieldResolver replaces an unknown path with an empty string, which
     * is the right behaviour at render time and the wrong one to discover at
     * read time: a typo'd field does not shout, it silently deletes a
     * sentence. This is how a caller finds out before that happens.
     *
     * @param  list<string>|null  $known  Narrower than paths() where a screen offers fewer fields.
     * @return list<string>
     */
    public static function unknownPathsIn(string $body, ?array $known = null): array
    {
        return array_values(array_diff(self::pathsIn($body), $known ?? self::paths()));
    }

    /** @return list<string> Every distinct `{{ path }}` in $body, known or not. */
    public static function pathsIn(string $body): array
    {
        preg_match_all('/\{\{\s*([a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+)*)\s*\}\}/', $body, $matches);

        return array_values(array_unique($matches[1] ?? []));
    }

    /**
     * The flat path => sample map behind sample(). The editor shows these values
     * in its merge-field chips so a paragraph reads as prose rather than as
     * braces, and paints them into its instant preview.
     *
     * @return array<string, string>
     */
    public static function samples(): array
    {
        $studio = [];

        foreach (app(DocumentMergeData::class)->forStudio()['studio'] as $key => $value) {
            if ($value !== '' && ! in_array($key, ['logoPath'], true)) {
                $studio['studio.'.$key] = $value;
            }
        }

        return [...self::SAMPLE, ...self::terms(), ...$studio];
    }

    /**
     * A complete, dot-addressable sample dataset — every path in the
     * vocabulary resolves against this with nothing left over, which is
     * what makes a preview built from it prove "no unresolved placeholder"
     * rather than merely exercise a few fields.
     *
     * @return array<string, mixed>
     */
    public static function sample(): array
    {
        $data = [];

        foreach ([...self::SAMPLE, ...self::terms()] as $path => $value) {
            Arr::set($data, $path, $value);
        }

        return $data;
    }

    /**
     * The dates a studio sets by days, reckoned from the studio's own
     * settings so a preview never shows 30 days next to a Zahlungsziel of 14.
     *
     * @return array<string, string>
     */
    private static function terms(): array
    {
        $settings = StudioSettings::current();
        $due = Carbon::createFromFormat('d.m.Y', self::SAMPLE['invoice.date'])->addDays($settings->payment_term_days)->format('d.m.Y');

        return [
            'quote.validUntil' => now()->addDays($settings->quote_validity_days)->format('d.m.Y'),
            'invoice.dueOn' => $due,
            'invoice.paymentTerm' => "Zahlbar bis {$due} ohne Abzug.",
        ];
    }
}

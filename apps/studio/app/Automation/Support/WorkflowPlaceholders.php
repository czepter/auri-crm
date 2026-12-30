<?php

namespace App\Automation\Support;

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Support\DocumentMergeData;
use App\Gallery\Support\GalleryMailImage;
use App\Models\StudioSettings;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\PaymentInstallment;
use Illuminate\Support\Arr;

/** Fills the {Name} placeholders of the graph registry from a case. */
class WorkflowPlaceholders
{
    public function __construct(private readonly DocumentMergeData $merge) {}

    /**
     * Placeholders without a value stay as {Name} in the text.
     *
     * @return array{0: string, 1: list<string>} the filled text and the names left unfilled
     */
    public function fill(string $text, ClientCase $case, ?Contact $contact): array
    {
        $missing = [];

        $filled = preg_replace_callback('/\{([^{}]+)\}/', function (array $match) use ($case, $contact, &$missing) {
            // Filled per recipient when the mail is written (AutomationReminder), so each reader gets their own link.
            if ($match[1] === 'Abmelde-Link') {
                return $match[0];
            }

            $value = $this->value($match[1], $case, $contact);

            if ($value === null || $value === '') {
                $missing[] = $match[1];

                return $match[0];
            }

            return $value;
        }, $text);

        return [$filled, array_values(array_unique($missing))];
    }

    private function value(string $name, ClientCase $case, ?Contact $contact): ?string
    {
        return match ($name) {
            'Vorname' => $contact === null ? null : explode(' ', trim($contact->name), 2)[0],
            'Nachname' => $contact === null ? null : (explode(' ', trim($contact->name), 2)[1] ?? null),
            'Projekttyp' => $case->type?->name,
            'Wunschtermin', 'Shooting-Datum' => $case->primaryShoot?->date?->format('d.m.Y'),
            'Betrag' => ($installment = $this->nextInstallment($case)) === null ? null : DocumentMergeData::money($installment->openAmountAfterCredits()),
            'Fälligkeit' => $this->nextInstallment($case)?->payableOn()->format('d.m.Y'),
            'Galerie-Link' => $case->galleries()->whereNull('unpublished_at')->whereHas('versions')->latest()->first()?->publicUrl(),
            'Galerie-Bild' => GalleryMailImage::for($case),
            'Gutschein-Code' => $case->voucher?->code,
            'Gutschein-Wert' => $case->voucher === null ? null : DocumentMergeData::money($case->voucher->value_cents),
            'Gutschein läuft ab' => $case->voucher?->expires_on->format('d.m.Y'),
            'Projekt' => $case->name,
            'Angebot gültig bis' => $this->merged($case, 'quote.validUntil'),
            'Galerie' => $this->merged($case, 'gallery.title'),
            'Galerie läuft ab' => $this->merged($case, 'gallery.expiresOn'),
            'Kontoinhaber' => $this->merged($case, 'studio.bankHolder'),
            'IBAN' => $this->merged($case, 'studio.bankIban'),
            'Studio' => StudioSettings::current()->display_name,
            // The mail layout's footer already carries mail_signature; here it stands for the closing line.
            'Signatur' => self::closing(),
            'Fall-Link' => url('/auftraege/'.$case->public_id),
            'Widerspruchshinweis' => StudioSettings::current()->careMailNotice(),
            // The per-contact tokens behind these links do not exist for workflows yet.
            default => null,
        };
    }

    private function merged(ClientCase $case, string $path): ?string
    {
        return Arr::get($this->merge->forCase($case), $path);
    }

    public static function closing(): string
    {
        return StudioSettings::current()->client_register === 'formal' ? 'Freundliche Grüße' : 'Viele Grüße';
    }

    private function nextInstallment(ClientCase $case): ?PaymentInstallment
    {
        // The rate the installment_due anchor waits for; before any invoice, the next one in the plan.
        return $case->paymentPlan?->owedRate() ?? $case->paymentPlan?->installments()
            ->whereNull('cancelled_at')
            ->whereIn('status', [PaymentInstallmentStatus::Scheduled, PaymentInstallmentStatus::Partial])
            ->reorder('due_on')
            ->with(['plan.case', 'quote', 'invoice.items', 'invoice.creditNotes', 'invoice.installments'])
            ->get()
            ->first(fn (PaymentInstallment $row) => ! $row->isCoveredByFreeInvoices() && $row->openAmountAfterCredits() > 0);
    }
}

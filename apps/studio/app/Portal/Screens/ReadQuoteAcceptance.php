<?php

namespace App\Portal\Screens;

use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use App\Payments\Data\PortalPaymentPlanData;
use App\Portal\Support\PortalSettings;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;

/**
 * The confirmation block above an accepted quote, read from the stored
 * acceptance. `justAccepted` and `mailed` come from the flash the accept
 * request left, so they exist only on the answer to the client's own click.
 * With no $contact (the share link) the block knows nothing about invoices:
 * nothing beyond the quote is shown to someone without a sign-in.
 */
class ReadQuoteAcceptance
{
    /** The flash key the accept routes write. */
    public const FLASH = 'quote_accepted';

    public function __construct(private readonly PortalSettings $settings) {}

    /** @return ?array{on: string, address: string, installments: bool, openInvoices: ?int, paymentsHref: ?string, justAccepted: bool, mailed: bool} */
    public function __invoke(Quote $quote, ?Contact $contact): ?array
    {
        if ($quote->status !== QuoteStatus::Accepted) {
            return null;
        }

        $case = $quote->case;
        $flash = session(self::FLASH);
        $fresh = is_array($flash) && $flash['quote'] === $quote->public_id;
        $openInvoices = null;
        $installments = $quote->paymentStages->count() > 1;

        if ($contact !== null) {
            $plan = PortalPaymentPlanData::forCase($case);
            $owed = collect($plan?->installments ?? [])->whereIn('portalState', ['open', 'overdue']);
            $openInvoices = $owed->pluck('invoiceId')->unique()->count();
            $installments = $installments || collect($plan?->installments ?? [])->where('portalState', '!=', 'cancelled')->count() > 1;
        }

        return [
            'on' => $quote->acceptedOn(),
            'address' => StudioSettings::current()->clientAddress($case->contacts()->count()),
            'installments' => $installments,
            'openInvoices' => $openInvoices,
            'paymentsHref' => $openInvoices && $this->settings->paymentStatusEnabled($contact) ? "/projekte/{$case->public_id}/zahlungen" : null,
            'justAccepted' => $fresh,
            'mailed' => $fresh && $flash['mailed'],
        ];
    }
}

<?php

namespace App\Portal\Http\Controllers;

use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Documents\Actions\RecordDocumentView;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Payments\Actions\ConfirmInstallmentCheckoutSession;
use App\Payments\Data\PortalPaymentPlanData;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Support\InvoiceDocument;
use App\Payments\Support\InvoiceMergeData;
use App\Payments\Support\InvoicePaymentRule;
use App\Payments\Support\MergeDataSnapshot;
use App\Payments\Support\PaymentSettings;
use App\Payments\Support\PdfFilename;
use App\Payments\Support\StoredPdf;
use App\Portal\Support\LinkedCase;
use App\Portal\Support\ReturnTo;
use App\Quotes\Enums\QuoteStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * T-07's portal payment screen — no mockup was drawn for this one ("Mockup —"
 * in the issue header), so this matches the closest existing portal screen
 * instead: App\Portal\Http\Controllers\ContractController's own shape
 * (contact/showSwitcher/project header, a 404 for a project the contact
 * cannot see, never a 403).
 *
 * "Überweisen" always renders — the studio's bank details (T-02) and the
 * plan's own reference (T-04's numbering, PaymentPlanData::$reference) —
 * regardless of whether Stripe is on. "Jetzt zahlen" is gated on
 * StudioSettings' payments_stripe_enabled alone. Nothing here ever CREATES a
 * Stripe object — that is App\Payments\Actions\CreateInstallmentCheckoutSession's
 * job, called only from the client's own click on PaymentCheckoutController.
 *
 * M-04: this is also where the client lands back from Stripe's hosted
 * Checkout page. A `session_id` query param (Stripe's own {CHECKOUT_SESSION_ID}
 * substitution, see PaymentCheckoutController) is what triggers the
 * provisional confirm step — see App\Payments\Actions\
 * ConfirmInstallmentCheckoutSession for what is provisional about it and what
 * M-05's webhook is expected to own instead. An ordinary visit with no
 * `session_id` never touches Stripe at all.
 */
class PaymentController extends Controller
{
    public function __invoke(
        Request $request,
        string $case,
        ConfirmInstallmentCheckoutSession $confirm,
    ): Response|RedirectResponse {
        $contact = auth('portal')->user();

        $found = $contact->visibleProjects()
            ->where('cases.public_id', $case)
            ->with('paymentPlan.installments.invoice.creditNotes', 'latestQuote')
            ->firstOrFail();

        $plan = $found->paymentPlan;

        if ($plan === null) {
            return Inertia::render('Projects/Missing', [
                'showSwitcher' => $contact->visibleProjects()->count() > 1,
                'project' => ['id' => $found->public_id, 'name' => $found->name],
                'kind' => 'payments',
                'quote' => $found->latestQuote === null ? null : ['accepted' => $found->latestQuote->status === QuoteStatus::Accepted],
            ]);
        }

        $paymentStatus = $this->checkoutReturn($request, $plan->installments, $confirm);
        if ($paymentStatus !== null) {
            $plan = $plan->fresh();
        }

        $bank = StudioSettings::current()->profile();
        $data = PortalPaymentPlanData::forCase($found);

        return Inertia::render('Payments/Show', [
            'contact' => ['name' => $contact->name],
            'showSwitcher' => $contact->visibleProjects()->count() > 1,
            'project' => ['id' => $found->public_id, 'name' => $found->name],
            'plan' => $data,
            'payableIds' => collect($data?->installments)->filter(PaymentSettings::payableNow(...))->pluck('id')->values()->all(),
            'quote' => $found->latestQuote === null ? null : ['number' => $found->latestQuote->number],
            'stripeEnabled' => (bool) StudioSettings::current()->payments_stripe_enabled,
            'paymentStatus' => $paymentStatus,
            'bankDetails' => [
                'accountHolder' => $bank['bank_account_holder'],
                'iban' => $bank['bank_iban'],
                'bic' => $bank['bank_bic'],
            ],
        ]);
    }

    /**
     * #419: the invoice as a page rather than only as a PDF — built like
     * App\Portal\Http\Controllers\QuoteController's own Show, and rendering
     * the same InvoiceDocument the five PDF layouts render, so the screen and
     * the file cannot disagree about a figure.
     */
    public function show(
        Request $request,
        RecordDocumentView $record,
        string $case,
        string $invoice,
        InvoiceMergeData $mergeData,
        ConfirmInstallmentCheckoutSession $confirm,
    ): Response {
        [$found, $row] = $this->find($case, $invoice);

        $paymentStatus = $this->checkoutReturn($request, $row->installments, $confirm);
        if ($paymentStatus !== null) {
            [$found, $row] = $this->find($case, $invoice);
        }

        $record($request, $row, 'portal');
        $open = $row->installments->first(fn (PaymentInstallment $one) => in_array($one->status, PaymentInstallmentStatus::open(), true) && ! $one->isCancelled() && $one->remaining() > 0);

        return $this->page($found, $row, $mergeData, [
            'showSwitcher' => ! $this->fromMailLink($row) && auth('portal')->user()->visibleProjects()->count() > 1,
            'paymentStatus' => $paymentStatus,
            // #408 / AURIC-810: Stripe only for full unpaid single-rate invoices.
            'payInstallmentId' => (bool) StudioSettings::current()->payments_stripe_enabled
                && $open !== null
                && InvoicePaymentRule::allowsStripeCheckout($open)
                ? $open->public_id
                : null,
        ]);
    }

    public function showLinked(Request $request, RecordDocumentView $record, ClientDeepLink $link, InvoiceMergeData $mergeData): Response
    {
        $row = $this->linked($link);

        $record($request, $row, 'portal');

        return $this->page(null, $row, $mergeData, [
            'showSwitcher' => false,
            'payInstallmentId' => null,
            'linkedBase' => "/link/{$link->public_id}/rechnung",
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function page(?ClientCase $found, Invoice $row, InvoiceMergeData $mergeData, array $extra): Response
    {
        $document = $this->document($row, $mergeData);
        $open = $row->installments->first(fn (PaymentInstallment $one) => in_array($one->status, PaymentInstallmentStatus::open(), true) && ! $one->isCancelled() && $one->remaining() > 0);

        return Inertia::render('Payments/Invoice', [
            'contact' => ['name' => auth('portal')->user()->name],
            'project' => $found === null ? null : ['id' => $found->public_id, 'name' => $found->name],
            'invoice' => [
                'id' => $row->public_id,
                'number' => $row->number,
                'status' => $row->status(),
                'statusLabel' => __("payments.invoiceStatus.{$row->status()}"),
                'hasDocument' => $row->pdf_path !== null,
                ...$document->page(),
                ...($this->fromMailLink($row) ? ['deposits' => $document->depositsInOne()] : []),
                'creditNotes' => $row->creditNotes
                    ->map(fn ($note) => [
                        'id' => $note->public_id,
                        'number' => $note->number,
                        'amount' => (int) $note->amount,
                        'refundAmount' => $note->effectiveRefundAmount(),
                        'issuedOn' => $note->issued_at->format('Y-m-d'),
                        'hasDocument' => ! $note->isImported() || $note->pdf_path !== null,
                    ])
                    ->values()
                    ->all(),
            ],
            'paymentProcessing' => $open !== null && InvoicePaymentRule::hasPendingStripePayment($open),
            ...$extra,
        ]);
    }

    public function invoiceLinked(Request $request, ClientDeepLink $link, InvoiceMergeData $mergeData): StreamedResponse|RedirectResponse
    {
        return $this->invoicePdf($request, $this->linked($link), $mergeData);
    }

    public function creditNoteLinked(ClientDeepLink $link, string $creditNote): StreamedResponse
    {
        return $this->creditNotePdf($this->linked($link), $creditNote);
    }

    /**
     * M-06's client-side half. Scoped through visibleProjects() and the
     * project, never by invoice alone: a public_id from another client's
     * project must 404 here exactly as the screen itself does, rather than
     * 403 and confirm the row exists.
     */
    public function invoice(Request $request, string $case, string $invoice, InvoiceMergeData $mergeData): StreamedResponse|RedirectResponse
    {
        [, $row] = $this->find($case, $invoice);

        return $this->invoicePdf($request, $row, $mergeData);
    }

    /** #409, scoped exactly as invoice() is — through the project, never by id alone. */
    public function creditNote(string $case, string $invoice, string $creditNote): StreamedResponse
    {
        [, $row] = $this->find($case, $invoice);

        return $this->creditNotePdf($row, $creditNote);
    }

    /** A Schlussrechnung's PDF names its deposit invoices, so a mail link alone does not open it. */
    private function invoicePdf(Request $request, Invoice $row, InvoiceMergeData $mergeData): StreamedResponse|RedirectResponse
    {
        if ($this->fromMailLink($row) && $this->document($row, $mergeData)->deposits !== []) {
            auth('portal')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/anmelden'.ReturnTo::query($request->getRequestUri()));
        }

        return StoredPdf::response($row, PdfFilename::for($row));
    }

    private function fromMailLink(Invoice $row): bool
    {
        return session('portal_scope_invoice') !== null || isset(session('portal_narrow_links', [])["invoice:{$row->public_id}"]);
    }

    /** The figures the client's PDF was rendered from; status, credit notes and the button stay live. */
    private function document(Invoice $row, InvoiceMergeData $mergeData): InvoiceDocument
    {
        $frozen = $row->pdf_path === null ? null : MergeDataSnapshot::stored($row->pdf_path);

        return InvoiceDocument::forInvoice($row, $frozen === null ? $mergeData->forInvoice($row) : InvoiceMergeData::forScreen($frozen, $row));
    }

    /**
     * M-04: confirms the Stripe session the client comes back with.
     *
     * @param  Collection<int, PaymentInstallment>  $installments
     */
    private function checkoutReturn(Request $request, Collection $installments, ConfirmInstallmentCheckoutSession $confirm): ?string
    {
        $sessionId = $request->query('session_id');
        $confirmed = null;

        if (is_string($sessionId) && (bool) StudioSettings::current()->payments_stripe_enabled) {
            $installment = $installments->first(fn (PaymentInstallment $row) => $row->ownsCheckoutSession($sessionId));
            $confirmed = $installment === null ? null : $confirm($installment, $sessionId);
        }

        $status = $request->query('status');

        return match (true) {
            $status === 'success' && $confirmed !== null && InvoicePaymentRule::hasPendingStripePayment($confirmed->fresh()) => 'processing',
            in_array($status, ['success', 'cancelled'], true) => $status,
            default => null,
        };
    }

    private function creditNotePdf(Invoice $row, string $creditNote): StreamedResponse
    {
        $note = $row->creditNotes->firstWhere('public_id', $creditNote);

        abort_if($note === null, 404);

        return StoredPdf::response($note, PdfFilename::for($note));
    }

    /** A mail-link session reads only the invoice whose link it opened; a real sign-in reads any linked one. */
    private function linked(ClientDeepLink $link): Invoice
    {
        $invoice = session('portal_scope_invoice');

        abort_if(
            session('portal_scope_case') !== null
            && $invoice !== $link->target_id
            && ! isset(session('portal_narrow_links', [])["invoice:{$link->target_id}"]),
            404,
        );

        return Invoice::query()->own()
            ->where('case_id', LinkedCase::for($link, DeepLinkTarget::Invoice)->id)
            ->where('public_id', $link->target_id)
            ->with(['installments.stripeCheckoutSessions', 'installments.stripeCheckoutSettlements', 'creditNotes', 'contact', 'case', 'items'])
            ->firstOrFail();
    }

    /** @return array{0: ClientCase, 1: Invoice} */
    private function find(string $case, string $invoice): array
    {
        $found = auth('portal')->user()->visibleProjects()
            ->where('cases.public_id', $case)
            ->firstOrFail();

        $row = Invoice::query()
            ->own()
            ->where('case_id', $found->id)
            ->where('public_id', $invoice)
            ->with(['installments.stripeCheckoutSessions', 'installments.stripeCheckoutSettlements', 'creditNotes', 'contact', 'case', 'items'])
            ->firstOrFail();

        return [$found, $row];
    }
}

<?php

namespace App\Portal\Http\Controllers;

use App\Documents\Actions\RecordDocumentView;
use App\Http\Controllers\Controller;
use App\Models\StudioSettings;
use App\Payments\Actions\ConfirmInstallmentCheckoutSession;
use App\Payments\Actions\CreateInstallmentCheckoutSession;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceAccessLink;
use App\Payments\Support\InvoiceMergeData;
use App\Payments\Support\PaymentSettings;
use App\Payments\Support\PdfFilename;
use App\Payments\Support\StoredPdf;
use App\Portal\Support\PortalSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The invoice mail's own link: the token opens this one invoice, its PDF and
 * its payment, and starts no portal session. Once it is older than
 * the studio's portal_invoice_link_days it sends the client through the sign-in instead.
 */
class InvoiceLinkController extends Controller
{
    public function show(
        Request $request,
        string $token,
        ConfirmInstallmentCheckoutSession $confirm,
        RecordDocumentView $record,
        InvoiceMergeData $mergeData,
    ): Response|RedirectResponse {
        $link = InvoiceAccessLink::query()->where('token_hash', InvoiceAccessLink::hash($token))->firstOrFail();
        $invoice = $this->invoice($link);

        if (! $link->isFresh()) {
            return redirect("/projekte/{$invoice->case->public_id}/zahlungen/{$invoice->public_id}");
        }

        $sessionId = $request->query('session_id');
        $installment = is_string($sessionId) && (bool) StudioSettings::current()->payments_stripe_enabled
            ? $invoice->installments->firstWhere('stripe_checkout_session_id', $sessionId)
            : null;

        if ($installment !== null) {
            $confirm($installment, $sessionId);
            $invoice = $this->invoice($link);
        }

        $record($request, $invoice, 'link');

        return Inertia::render('Payments/Invoice', [
            'contact' => ['name' => ''],
            'showSwitcher' => false,
            'project' => ['id' => $invoice->case->public_id, 'name' => $invoice->case->name],
            'urlBase' => "/rechnung/{$token}",
            ...PaymentController::invoiceProps($invoice, $mergeData),
        ]);
    }

    public function pay(string $token, string $installment, CreateInstallmentCheckoutSession $createSession): BaseResponse
    {
        abort_unless((bool) StudioSettings::current()->payments_stripe_enabled && PaymentSettings::activeStripeSecretKey() !== null, 404);

        $invoice = $this->freshInvoice($token);
        $rate = $invoice->installments->firstWhere('public_id', $installment);

        abort_if($rate === null, 404);
        abort_if(in_array($rate->status, [PaymentInstallmentStatus::Paid, PaymentInstallmentStatus::Cancelled], true), 404);
        abort_if($rate->plan?->isSettled(), 404);

        $returnUrl = url("/rechnung/{$token}");

        return Inertia::location($createSession(
            $rate,
            $returnUrl.'?status=success&session_id={CHECKOUT_SESSION_ID}',
            $returnUrl.'?status=cancelled',
        ));
    }

    public function pdf(string $token): StreamedResponse
    {
        $invoice = $this->freshInvoice($token);

        return StoredPdf::response($invoice, PdfFilename::for($invoice));
    }

    public function creditNote(string $token, string $creditNote): StreamedResponse
    {
        $note = $this->freshInvoice($token)->creditNotes->firstWhere('public_id', $creditNote);

        abort_if($note === null, 404);

        return StoredPdf::response($note, PdfFilename::for($note));
    }

    private function freshInvoice(string $token): Invoice
    {
        $link = InvoiceAccessLink::query()->where('token_hash', InvoiceAccessLink::hash($token))->firstOrFail();

        abort_unless($link->isFresh(), 404);

        return $this->invoice($link);
    }

    /** The invoice behind a link, 404 wherever the client could not reach it signed in. */
    private function invoice(InvoiceAccessLink $link): Invoice
    {
        $invoice = Invoice::query()
            ->own()
            ->with(['installments.plan', 'creditNotes', 'contact', 'case', 'items'])
            ->findOrFail($link->invoice_id);

        abort_unless($invoice->case?->portal_visible && app(PortalSettings::class)->paymentStatusEnabled($invoice->contact), 404);

        return $invoice;
    }
}

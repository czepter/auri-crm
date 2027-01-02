<?php

namespace App\Crm\Http\Controllers;

use App\Automation\Actions\DraftCompetingInquiryDeclines;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowRunLog;
use App\Crm\Actions\AdvanceLeadStage;
use App\Crm\Actions\BookCase;
use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Enums\BookedVia;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Enums\StageAnchor;
use App\Crm\Models\ClientCase;
use App\Crm\Notifications\BookingConfirmed;
use App\Crm\Screens\ReadBookingPreview;
use App\Crm\Support\MailRecipient;
use App\Documents\Actions\SeedStarterTemplates;
use App\Documents\Support\StarterTemplateCatalog;
use App\Enums\Capability;
use App\Enums\ContractMode;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\User;
use App\Notifications\NotificationService;
use App\Payments\Actions\CreatePaymentPlanFromQuote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Notifications\InvoiceSent;
use App\Payments\Support\QuoteLines;
use App\Payments\Support\StoredPdf;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Support\StudioReadiness;
use App\Support\AuditLogger;
use App\Support\LiveUpdate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class LeadBookingController extends Controller
{
    public function __construct(
        private readonly BookCase $book,
        private readonly AdvanceLeadStage $advanceLead,
        private readonly CreatePaymentPlanFromQuote $createPlanFromQuote,
        private readonly IssueInvoice $issueInvoice,
        private readonly SeedStarterTemplates $seedTemplates,
        private readonly StudioReadiness $readiness,
        private readonly NotificationService $notifications,
        private readonly IssueClientDeepLink $issueLink,
        private readonly DraftCompetingInquiryDeclines $draftDeclines,
    ) {}

    /** @return array<string, mixed>|null */
    public static function pendingResultFor(?User $user, ClientCase $case): ?array
    {
        if ($user === null) {
            return null;
        }

        $stored = Cache::get(self::resultCacheKey($user, $case));

        return is_array($stored) ? $stored : null;
    }

    public function preview(Request $request, ClientCase $case, ReadBookingPreview $readPreview): JsonResponse
    {
        $this->authorize('book', $case);
        abort_if($case->isBooked(), 404);

        $booking = $readPreview($case);
        abort_if($booking === null, 404);

        $viewer = $request->user('staff');

        return response()->json([
            'leadId' => $case->public_id,
            'leadName' => $case->name,
            'canBook' => $viewer->can('book', $case),
            'canManageSettings' => $viewer->can(Capability::ManageSettings->value),
            'booking' => $booking,
        ]);
    }

    public function store(Request $request, ClientCase $case): JsonResponse|RedirectResponse
    {
        $this->authorize('book', $case);

        $validated = $request->validate([
            'quote_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'create_deposit' => ['sometimes', 'boolean'],
            'send_confirmation' => ['sometimes', 'boolean'],
            'create_decline_drafts' => ['sometimes', 'boolean'],
        ]);

        $actor = $request->user('staff');
        $requestedQuoteId = $validated['quote_id'] ?? null;
        $createDeposit = (bool) ($validated['create_deposit'] ?? true);
        $sendConfirmation = (bool) ($validated['send_confirmation'] ?? true);
        $createDeclineDrafts = (bool) ($validated['create_decline_drafts'] ?? true);

        $result = Cache::lock("case-booking:{$case->id}", 30)->block(15, function () use (
            $case,
            $actor,
            $requestedQuoteId,
            $createDeposit,
            $sendConfirmation,
            $createDeclineDrafts,
        ): array {
            $acceptedQuote = $case->quotes()
                ->own()
                ->where('status', QuoteStatus::Accepted)
                ->with(['items', 'paymentStages'])
                ->latest('accepted_at')
                ->latest('id')
                ->first();

            if ($acceptedQuote === null) {
                throw ValidationException::withMessages(['quote_id' => __('crm.bookingQuoteRequired')]);
            }

            if (filled($requestedQuoteId) && $acceptedQuote->public_id !== $requestedQuoteId) {
                throw ValidationException::withMessages(['quote_id' => __('crm.bookingQuoteMismatch')]);
            }

            $calendar = $this->runCalendarStep($case, $actor);
            $fresh = $case->fresh(['lead', 'shoots', 'primaryShoot', 'contacts', 'paymentPlan.installments']);

            [$depositStep, $depositInvoice] = $this->runDepositStep(
                $fresh,
                $acceptedQuote,
                $actor,
                $createDeposit,
                deferRender: $sendConfirmation,
            );
            $confirmationStep = $this->runConfirmationStep(
                $fresh->fresh(['primaryShoot', 'contacts']),
                $actor,
                $sendConfirmation,
                $createDeposit,
                $depositStep,
                $depositInvoice,
            );
            $declineStep = $this->runDeclineDraftsStep($fresh, $createDeclineDrafts);

            $contractRequired = StudioSettings::current()->contractMode() === ContractMode::Always
                && ! $fresh->contracts()->whereHas('signature')->exists();

            return [
                'caseId' => $fresh->public_id,
                'projectHref' => "/auftraege/{$fresh->public_id}",
                'booked' => $fresh->isBooked(),
                'contractRequired' => $contractRequired,
                'contractHref' => "/auftraege/{$fresh->public_id}/vertrag",
                'options' => [
                    'quote_id' => $acceptedQuote->public_id,
                    'create_deposit' => $createDeposit,
                    'send_confirmation' => $sendConfirmation,
                    'create_decline_drafts' => $createDeclineDrafts,
                ],
                'steps' => [
                    'calendar' => $calendar,
                    'deposit' => $depositStep,
                    'confirmation' => $confirmationStep,
                    'declineDrafts' => $declineStep,
                ],
            ];
        });

        $this->persistPendingResult($actor, $case, $result);

        LiveUpdate::publish();

        if ($request->expectsJson()) {
            if (! ($result['steps']['calendar']['alreadyDone'] ?? false)) {
                $request->session()->flash('bookingResult', $result);
            }

            return response()->json($result);
        }

        return redirect("/auftraege/{$case->public_id}")->with('bookingResult', $result);
    }

    /** @param  array<string, mixed>  $result */
    private function persistPendingResult(User $actor, ClientCase $case, array $result): void
    {
        $hasIssue = collect($result['steps'])->contains(
            fn (array $step) => in_array($step['status'] ?? null, ['failed', 'blocked'], true),
        );

        if ($hasIssue) {
            Cache::put(self::resultCacheKey($actor, $case), $result, now()->addMinutes(30));

            return;
        }

        Cache::forget(self::resultCacheKey($actor, $case));
    }

    private static function resultCacheKey(User $user, ClientCase $case): string
    {
        return "booking-result:{$user->id}:{$case->id}";
    }

    /** @return array{status: string, alreadyDone: bool, date: ?string} */
    private function runCalendarStep(ClientCase $case, User $actor): array
    {
        $fresh = $case->fresh(['lead', 'primaryShoot']);
        $wasBooked = $fresh->isBooked();

        if (! $wasBooked) {
            ($this->book)($fresh, $actor, BookedVia::Manual, suppressWorkflowConfirmation: true);

            if ($fresh->lead !== null && ! $fresh->lead->isLost()) {
                $this->advanceLead->reach($fresh->lead->fresh(), StageAnchor::Won, $actor);
            }
        }

        return [
            'status' => 'done',
            'alreadyDone' => $wasBooked,
            'date' => $fresh->primaryShoot?->date?->format('Y-m-d'),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: ?Invoice} */
    private function runDepositStep(
        ClientCase $case,
        Quote $quote,
        User $actor,
        bool $createDeposit,
        bool $deferRender,
    ): array {
        if (! $createDeposit) {
            return [[
                'status' => 'skipped',
                'alreadyDone' => false,
                'reason' => 'deselected',
                'message' => null,
                'retryable' => false,
                'missingFields' => [],
                'invoiceId' => null,
                'invoiceNumber' => null,
                'amount' => null,
                'installments' => [],
            ], null];
        }

        $plan = $case->paymentPlan()->with('installments')->first();
        $first = $plan?->installments
            ->reject(fn (PaymentInstallment $row) => $row->isCancelled())
            ->sortBy('sort_order')
            ->first();

        if ($first !== null && $first->invoice_id !== null) {
            $existing = Invoice::findOrFail($first->invoice_id);

            return [[
                'status' => 'done',
                'alreadyDone' => true,
                'reason' => null,
                'message' => null,
                'retryable' => false,
                'missingFields' => [],
                'invoiceId' => $existing->public_id,
                'invoiceNumber' => $existing->number,
                'amount' => $existing->amount(),
                'installments' => $this->serializeInstallments($plan->installments),
            ], $existing];
        }

        $primary = $case->primaryContact();

        if ($primary === null) {
            return [[
                'status' => 'blocked',
                'alreadyDone' => false,
                'reason' => 'no_primary_contact',
                'message' => __('payments.invoiceNoPrimaryContact'),
                'retryable' => false,
                'missingFields' => [],
                'invoiceId' => null,
                'invoiceNumber' => null,
                'amount' => null,
                'installments' => [],
            ], null];
        }

        if ($primary->isDsgvoErased()) {
            return [[
                'status' => 'blocked',
                'alreadyDone' => false,
                'reason' => 'recipient_erased',
                'message' => __('payments.invoicePrimaryContactErased'),
                'retryable' => false,
                'missingFields' => [],
                'invoiceId' => null,
                'invoiceNumber' => null,
                'amount' => null,
                'installments' => [],
            ], null];
        }

        $missing = $this->readiness->missingForInvoice();

        if ($missing !== []) {
            return [[
                'status' => 'blocked',
                'alreadyDone' => false,
                'reason' => 'missing_invoice_data',
                'message' => null,
                'retryable' => false,
                'missingFields' => $missing,
                'invoiceId' => null,
                'invoiceNumber' => null,
                'amount' => null,
                'installments' => [],
            ], null];
        }

        $open = QuoteLines::openGross($quote);

        if (($quote->gross() > 0 && $open <= 0) || ($first !== null && $first->isCoveredByFreeInvoices())) {
            return [[
                'status' => 'skipped',
                'alreadyDone' => false,
                'reason' => 'already_billed',
                'message' => __('payments.quoteNothingOpen'),
                'retryable' => false,
                'missingFields' => [],
                'invoiceId' => null,
                'invoiceNumber' => null,
                'amount' => null,
                'installments' => [],
            ], null];
        }

        if ($plan === null) {
            $plan = ($this->createPlanFromQuote)($case, onBooking: true, allowStudioDeposit: true);

            if ($plan === null) {
                return [[
                    'status' => 'skipped',
                    'alreadyDone' => false,
                    'reason' => 'no_deposit_rule',
                    'message' => null,
                    'retryable' => false,
                    'missingFields' => [],
                    'invoiceId' => null,
                    'invoiceNumber' => null,
                    'amount' => null,
                    'installments' => [],
                ], null];
            }

            $plan->load('installments');
            $first = $plan->installments
                ->reject(fn (PaymentInstallment $row) => $row->isCancelled())
                ->sortBy('sort_order')
                ->first();
        }

        if ($first === null) {
            return [[
                'status' => 'skipped',
                'alreadyDone' => false,
                'reason' => 'no_deposit_rule',
                'message' => null,
                'retryable' => false,
                'missingFields' => [],
                'invoiceId' => null,
                'invoiceNumber' => null,
                'amount' => null,
                'installments' => [],
            ], null];
        }

        ($this->seedTemplates)(
            StarterTemplateCatalog::invoiceDefaults(StudioSettings::current()->vat_mode),
            $actor,
            StudioSettings::current()->client_register,
        );

        try {
            $invoice = ($this->issueInvoice)($first, $actor, dispatchRender: ! $deferRender);
        } catch (ValidationException $e) {
            return [[
                'status' => 'failed',
                'alreadyDone' => false,
                'reason' => 'error',
                'message' => collect($e->errors())->flatten()->first(),
                'retryable' => true,
                'missingFields' => [],
                'invoiceId' => null,
                'invoiceNumber' => null,
                'amount' => null,
                'installments' => $this->serializeInstallments($plan->installments),
            ], null];
        } catch (Throwable $e) {
            $first->refresh();
            report($e);

            if ($first->invoice_id === null) {
                return [[
                    'status' => 'failed',
                    'alreadyDone' => false,
                    'reason' => 'error',
                    'message' => $e->getMessage(),
                    'retryable' => true,
                    'missingFields' => [],
                    'invoiceId' => null,
                    'invoiceNumber' => null,
                    'amount' => null,
                    'installments' => $this->serializeInstallments($plan->installments),
                ], null];
            }

            $invoice = Invoice::findOrFail($first->invoice_id);
        }

        $plan->load('installments');

        return [[
            'status' => 'done',
            'alreadyDone' => false,
            'reason' => null,
            'message' => null,
            'retryable' => false,
            'missingFields' => [],
            'invoiceId' => $invoice->public_id,
            'invoiceNumber' => $invoice->number,
            'amount' => $invoice->amount(),
            'installments' => $this->serializeInstallments($plan->installments),
        ], $invoice];
    }

    /**
     * @param  array<string, mixed>  $depositStep
     * @return array{status: string, alreadyDone: bool, reason: ?string, message: ?string, retryable: bool}
     */
    private function runConfirmationStep(
        ClientCase $case,
        User $actor,
        bool $sendConfirmation,
        bool $createDeposit,
        array $depositStep,
        ?Invoice $invoice,
    ): array {
        if (! $sendConfirmation) {
            return [
                'status' => 'skipped',
                'alreadyDone' => false,
                'reason' => 'deselected',
                'message' => null,
                'retryable' => false,
            ];
        }

        // Never fall back to BookingConfirmed when the requested deposit invoice failed or was blocked:
        // sending BookingConfirmed would write project.booking_confirmation_sent and suppress InvoiceSent on retry.
        if ($createDeposit && in_array($depositStep['status'], ['failed', 'blocked'], true)) {
            return [
                'status' => 'blocked',
                'alreadyDone' => false,
                'reason' => $depositStep['status'] === 'failed' ? 'deposit_failed' : 'deposit_blocked',
                'message' => __('crm.bookingConfirmationWaitingForDeposit'),
                'retryable' => false,
            ];
        }

        $alreadyConfirmed = AuditLog::query()
            ->where('case_id', $case->id)
            ->where('event', 'project.booking_confirmation_sent')
            ->exists();

        if ($alreadyConfirmed || ($invoice !== null && $invoice->fresh()->sent_at !== null)) {
            return [
                'status' => 'done',
                'alreadyDone' => true,
                'reason' => null,
                'message' => null,
                'retryable' => false,
            ];
        }

        if ($invoice === null && $this->workflowAlreadySentDanke($case)) {
            return [
                'status' => 'skipped',
                'alreadyDone' => true,
                'reason' => 'workflow_already_sent',
                'message' => null,
                'retryable' => false,
            ];
        }

        $notificationClass = $invoice !== null ? InvoiceSent::class : BookingConfirmed::class;
        $recipient = MailRecipient::primaryOf($case, $notificationClass);

        if ($recipient->blocker !== null || $recipient->contact === null) {
            if ($invoice !== null && $invoice->fresh()->pdf_path === null && $invoice->template_id !== null) {
                RenderInvoiceJob::dispatch($invoice);
            }

            return [
                'status' => 'failed',
                'alreadyDone' => false,
                'reason' => 'no_recipient',
                'message' => $recipient->blocker ?? __('crm.noRecipient'),
                'retryable' => false,
            ];
        }

        $contact = $recipient->contact;

        if ($invoice !== null) {
            $pdf = StoredPdf::contents($invoice->fresh());
            $invoice = $invoice->fresh();

            if ($pdf === null || $invoice->pdf_path === null || ! Storage::disk('documents')->exists($invoice->pdf_path)) {
                return [
                    'status' => 'failed',
                    'alreadyDone' => false,
                    'reason' => 'pdf_unavailable',
                    'message' => __('payments.pdfUnavailable'),
                    'retryable' => true,
                ];
            }

            $claimed = DB::transaction(function () use ($invoice): bool {
                $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

                if ($locked->sent_at !== null) {
                    return false;
                }

                $locked->update(['sent_at' => now()]);

                return true;
            });

            if (! $claimed) {
                return [
                    'status' => 'done',
                    'alreadyDone' => true,
                    'reason' => null,
                    'message' => null,
                    'retryable' => false,
                ];
            }

            try {
                $link = ($this->issueLink)($contact, $case, DeepLinkTarget::Invoice, $invoice->public_id);
                $this->notifications->sendNow(
                    $contact,
                    new InvoiceSent(
                        $invoice->fresh(),
                        InvoiceSent::defaultSubject($invoice, $contact),
                        InvoiceSent::defaultMessage($invoice, $contact),
                        $link,
                    ),
                );
            } catch (Throwable $e) {
                Invoice::query()->whereKey($invoice->id)->update(['sent_at' => null]);
                report($e);

                return [
                    'status' => 'failed',
                    'alreadyDone' => false,
                    'reason' => 'delivery_failed',
                    'message' => __('crm.bookingConfirmationFailed'),
                    'retryable' => true,
                ];
            }

            AuditLogger::record(
                event: 'payments.invoice.sent',
                actor: $actor,
                context: ['number' => $invoice->number],
                subject: $invoice->public_id,
                projectId: $invoice->case_id,
            );
            AuditLogger::record(
                event: 'project.booking_confirmation_sent',
                actor: $actor,
                context: ['invoice' => $invoice->public_id],
                subject: $case->public_id,
                projectId: $case->id,
            );

            return [
                'status' => 'done',
                'alreadyDone' => false,
                'reason' => null,
                'message' => null,
                'retryable' => false,
            ];
        }

        try {
            $this->notifications->sendNow($contact, new BookingConfirmed($case, $contact));
        } catch (Throwable $e) {
            report($e);

            return [
                'status' => 'failed',
                'alreadyDone' => false,
                'reason' => 'delivery_failed',
                'message' => __('crm.bookingConfirmationFailed'),
                'retryable' => true,
            ];
        }

        AuditLogger::record(
            event: 'project.booking_confirmation_sent',
            actor: $actor,
            context: ['invoice' => null],
            subject: $case->public_id,
            projectId: $case->id,
        );

        return [
            'status' => 'done',
            'alreadyDone' => false,
            'reason' => null,
            'message' => null,
            'retryable' => false,
        ];
    }

    /** @return array{status: string, alreadyDone: bool, reason: ?string, message: ?string, retryable: bool, created: int, existing: int, drafts: list<array{id: string, caseId: string, caseName: string, href: string}>} */
    private function runDeclineDraftsStep(ClientCase $case, bool $createDeclineDrafts): array
    {
        if (! $createDeclineDrafts) {
            return [
                'status' => 'skipped',
                'alreadyDone' => false,
                'reason' => 'deselected',
                'message' => null,
                'retryable' => false,
                'created' => 0,
                'existing' => 0,
                'drafts' => [],
            ];
        }

        try {
            $summary = ($this->draftDeclines)($case);
        } catch (Throwable $e) {
            report($e);

            return [
                'status' => 'failed',
                'alreadyDone' => false,
                'reason' => 'error',
                'message' => __('crm.bookingDeclineDraftsFailed'),
                'retryable' => true,
                'created' => 0,
                'existing' => 0,
                'drafts' => [],
            ];
        }

        if ($summary['created'] === 0 && $summary['existing'] === 0) {
            return [
                'status' => 'skipped',
                'alreadyDone' => false,
                'reason' => 'none',
                'message' => null,
                'retryable' => false,
                'created' => 0,
                'existing' => 0,
                'drafts' => [],
            ];
        }

        return [
            'status' => 'done',
            'alreadyDone' => $summary['created'] === 0 && $summary['existing'] > 0,
            'reason' => null,
            'message' => null,
            'retryable' => false,
            'created' => $summary['created'],
            'existing' => $summary['existing'],
            'drafts' => $summary['drafts'],
        ];
    }

    private function workflowAlreadySentDanke(ClientCase $case): bool
    {
        return WorkflowRunLog::query()
            ->where('node_id', 'danke')
            ->where('result', WorkflowStepResult::Sent->value)
            ->whereIn('workflow_run_id', WorkflowRun::query()->where('case_id', $case->id)->select('id'))
            ->exists();
    }

    /**
     * @param  iterable<PaymentInstallment>  $installments
     * @return list<array{label: ?string, amount: int, dueOn: string}>
     */
    private function serializeInstallments(iterable $installments): array
    {
        return collect($installments)
            ->reject(fn (PaymentInstallment $row) => $row->isCancelled())
            ->sortBy('sort_order')
            ->map(fn (PaymentInstallment $row) => [
                'label' => $row->title,
                'amount' => (int) $row->amount,
                'dueOn' => $row->due_on->toDateString(),
            ])
            ->values()
            ->all();
    }
}

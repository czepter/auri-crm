<?php

use App\Automation\Actions\DraftPaymentReminders;
use App\Automation\Actions\SendFirstPaymentReminder;
use App\Automation\Enums\AutomationCondition;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Notifications\PaymentReminderMail;
use App\Automation\Support\AutomationConditions;
use App\Automation\Support\WorkflowPlaceholders;
use App\Crm\Actions\ReadNextAction;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Crm\Models\Shoot;
use App\Documents\Support\DocumentMergeData;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Gallery\Support\GalleryDownloadGate;
use App\Integration\Models\ApiToken;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\DeleteImportedCreditNote;
use App\Payments\Actions\ImportCreditNote;
use App\Payments\Actions\ImportInvoice;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\ReadPaymentColumn;
use App\Payments\Actions\RecordInvoicePayment;
use App\Payments\Actions\SettlePaymentPlan;
use App\Payments\Actions\UndoInstallmentPayment;
use App\Payments\Actions\UpdateImportedCreditNote;
use App\Payments\Data\InvoiceRowData;
use App\Payments\Data\PaymentPlanData;
use App\Payments\Data\PortalPaymentPlanData;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Events\InstallmentPaid;
use App\Payments\Jobs\RenderCreditNoteJob;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Notifications\PaymentReminder;
use App\Payments\Notifications\PaymentThankYouMail;
use App\Payments\Support\InvoiceMergeData;
use App\Portal\Screens\ReadClientNextStep;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Reporting\Support\CashFlowForecast;
use App\Staff\Screens\ReadStartOfDay;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('documents');
    Bus::fake([RenderInvoiceJob::class, RenderCreditNoteJob::class]);
    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update([
        'tax_number' => '22/123/45678',
        'timezone' => 'Europe/Berlin',
        'mail_clients_enabled' => true,
        'payments_reminders_enabled' => true,
        'portal_maintenance_enabled' => false,
        'portal_payment_status_enabled' => true,
        'bank_iban' => 'DE89370400440532013000',
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    StudioSettings::forgetCurrent();
});

/**
 * Single-VAT #480 combi invoice: 1 paid plan rate (500 €) + 2 unpaid free positions (119 € each = 238 €).
 *
 * @return array{0: ClientCase, 1: Contact, 2: Invoice, 3: PaymentInstallment, 4: PaymentInstallment, 5: User}
 */
function setupCombiFreeInvoice(bool $settlePlan = true): array
{
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    $contact = $project->primaryContact();
    $contact->update(['email' => 'kunde.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $project->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);

    $plan = app(CreatePaymentPlan::class)($project, 100_000, [
        today()->subDays(20)->toDateString(),
        today()->addDays(60)->toDateString(),
    ]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 50_000]);
    $rates[1]->update(['amount' => 50_000]);
    $rate = $rates[0];

    $invoice = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        [
            ['title' => 'Anzahlung', 'installment' => $rate],
            ['title' => 'Fotoalbum Standard', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Abzüge Set', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        dueOn: today()->subDays(10)->toDateString(),
        attributes: ['issued_on' => today()->subDays(25)->toDateString()],
        actor: $admin,
    );

    $invoice->forceFill(['sent_at' => now()->subDays(20)])->save();
    $invoice->load(['items', 'installments']);

    app(MarkInstallmentPaid::class)(
        $rate->fresh(),
        SettledVia::Transfer,
        today()->subDays(15)->toDateString(),
        'BANK-1',
        $admin,
    );

    if ($settlePlan) {
        app(SettlePaymentPlan::class)($plan->fresh(), [$rate->id => ['action' => 'keep']], $admin);
    }

    $freeInstallment = $invoice->installments()->whereNull('payment_plan_id')->sole();

    return [$project->fresh(), $contact->fresh(), $invoice->fresh(['items', 'installments', 'creditNotes']), $rate->fresh(), $freeInstallment->fresh(), $admin];
}

it('shows the same reduced open amount in 1st reminder, 2nd reminder, preview, and portal after a partial credit note on a free position (settled plan)', function () {
    Notification::fake();
    [$project, $contact, $invoice, , $freeInstallment, $admin] = setupCombiFreeInvoice(settlePlan: true);

    $freeItems = $invoice->items->whereNull('payment_installment_id')->values();
    $free1 = $freeItems[0];
    $expectedRemaining = 11_900;

    expect((int) $freeInstallment->amount)->toBe(23_800);

    $creditNote = app(IssueCreditNote::class)(
        $invoice,
        null,
        'Fotoalbum storniert',
        $admin,
        itemIds: [$free1->id],
    );

    expect($creditNote->amount)->toBe(11_900)
        ->and($creditNote->credited_item_ids)->toBe([$free1->id]);

    // Issued invoice document remains unchanged (GoBD)
    $merge = app(InvoiceMergeData::class)->forInvoice($invoice->fresh(['items', 'installments', 'creditNotes']));
    expect($merge['invoice']['gross'])->toBe(DocumentMergeData::money(73_800));

    // 1st reminder preview & draft text name 119,00 € (not 238,00 €)
    $preview = $this->actingAs($admin, 'staff')
        ->getJson("/rechnungen/{$invoice->public_id}/erinnerung")
        ->assertOk()
        ->json();

    expect($preview['installmentId'])->toBe($freeInstallment->public_id)
        ->and($preview['installmentRemaining'])->toBe($expectedRemaining)
        ->and($preview['openAmount'])->toBe($expectedRemaining)
        ->and($preview['message'])->toContain('119,00')
        ->and($preview['message'])->not->toContain('238,00');

    // Portal (shared calculation) names the exact same 119,00 €
    $portalPlan = PortalPaymentPlanData::forCase($project->fresh());
    $portalFree = collect($portalPlan->installments)->firstWhere('id', $freeInstallment->public_id);

    expect($portalPlan->openTotal)->toBe($expectedRemaining)
        ->and($portalFree->remaining)->toBe($expectedRemaining)
        ->and($portalFree->portalState)->toBe('overdue');

    $steps = app(ReadClientNextStep::class)($project->fresh(), $contact, $portalPlan, []);
    $paymentStep = collect($steps)->firstWhere('kind', 'installment');
    expect($paymentStep['amount'])->toBe($expectedRemaining);

    // Send 1st reminder, then run 2nd automatic reminder 7 days later -> must also name 119,00 €
    Notification::fake();
    app(SendFirstPaymentReminder::class)(
        $invoice->fresh(),
        $admin,
        $preview['subject'],
        $preview['message'],
        $freeInstallment->public_id,
    );

    $freeInstallment->forceFill([
        'first_reminder_sent_at' => now()->subDays(8),
        'last_reminded_at' => now()->subDays(8),
    ])->save();

    Notification::fake();
    app(DraftPaymentReminders::class)();

    Notification::assertSentTo($contact, PaymentReminderMail::class, function (PaymentReminderMail $mail) {
        return str_contains($mail->body(), '119,00') && ! str_contains($mail->body(), '238,00');
    });
});

it('blocks 1st reminder, 2nd automatic reminder, escalation, and draft approval when a free position is fully credited to 0 open, and shows 0 in portal', function () {
    Notification::fake();
    [$project, $contact, $invoice, , $freeInstallment, $admin] = setupCombiFreeInvoice(settlePlan: true);

    $freeItemIds = $invoice->items->whereNull('payment_installment_id')->pluck('id')->all();

    app(IssueCreditNote::class)(
        $invoice,
        null,
        'Beide Zusatzpositionen entfallen',
        $admin,
        itemIds: $freeItemIds,
    );

    // 1. First reminder refused with 422
    Notification::fake();
    expect(fn () => app(SendFirstPaymentReminder::class)(
        $invoice->fresh(),
        $admin,
        'Erinnerung',
        'Bitte zahlen',
        $freeInstallment->public_id,
    ))->toThrow(ValidationException::class);

    Notification::assertNothingSent();

    // 2. Simulate an earlier 1st reminder + pre-existing awaiting_approval 2nd reminder draft
    $freeInstallment->forceFill([
        'first_reminder_sent_at' => now()->subDays(15),
        'last_reminded_at' => now()->subDays(15),
    ])->save();

    $draft = AutomationRun::create([
        'idempotency_key' => DraftPaymentReminders::secondReminderDraftKey($freeInstallment),
        'anchorable_type' => $freeInstallment->getMorphClass(),
        'anchorable_id' => $freeInstallment->id,
        'fired_at' => now()->subDays(8),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Zweite Erinnerung',
        'body' => 'Noch 200,00 € offen',
        'contact_ids' => [$contact->id],
    ]);

    // Draft is no longer open for staff
    expect($draft->fresh('anchorable')->paymentDraftOpenFor($admin, $project))->toBeFalse();

    // Draft compose and send are both blocked (403 via draftOpenFor) and send nothing
    $this->actingAs($admin, 'staff')
        ->get("/posteingang/entwuerfe/{$draft->public_id}/senden")
        ->assertForbidden();

    $this->actingAs($admin, 'staff')
        ->post("/posteingang/entwuerfe/{$draft->public_id}/versenden", [
            'subject' => 'Zweite Erinnerung',
            'message' => 'Noch 238,00 € offen',
        ])
        ->assertForbidden();

    Notification::assertNothingSent();
    expect($draft->fresh()->status)->toBe(AutomationRunStatus::AwaitingApproval);

    // 3. Automatic 2nd reminder and escalation do NOT fire or escalate
    $draft->delete();
    app(DraftPaymentReminders::class)();

    Notification::assertNothingSent();
    expect($freeInstallment->fresh()->second_reminder_sent_at)->toBeNull()
        ->and($freeInstallment->fresh()->reminder_escalated_at)->toBeNull();

    // 4. Portal shows 0 open, no payableIds, no next step
    $portalPlan = PortalPaymentPlanData::forCase($project->fresh());
    $portalFree = collect($portalPlan->installments)->firstWhere('id', $freeInstallment->public_id);

    expect($portalPlan->openTotal)->toBe(0)
        ->and($portalFree->remaining)->toBe(0)
        ->and($portalFree->portalState)->toBe('paid')
        ->and($portalFree->statusLabel)->toBe('Gutgeschrieben');

    useSurface(Surface::PORTAL);
    $props = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['plan']['openTotal'])->toBe(0)
        ->and($props['payableIds'])->toBe([]);

    $steps = app(ReadClientNextStep::class)($project->fresh(), $contact, $portalPlan, []);
    expect(collect($steps)->pluck('kind')->all())->not->toContain('installment');

    // 5. Studio InvoiceRowData reports 0 open and 0 overdue
    $row = InvoiceRowData::fromModel($invoice->fresh(['items', 'installments', 'creditNotes', 'views', 'contact', 'case']));
    expect($row->openAmount)->toBe(0)
        ->and($row->overdueAmount)->toBe(0)
        ->and($row->status)->not->toBe('overdue');
});

it('does not reduce the free position when a credit note belongs to the plan rate or is unallocated on a multi-installment invoice', function () {
    Notification::fake();
    [$project, $contact, $invoice, $rate, $freeInstallment, $admin] = setupCombiFreeInvoice(settlePlan: false);

    $rateItem = $invoice->items->firstWhere('payment_installment_id', $rate->id);

    // 1. Settlement credit note on plan rate r1 (300 €) must leave free position at 238 €
    app(SettlePaymentPlan::class)(
        $project->paymentPlan->fresh(),
        [$rate->id => ['action' => 'refund', 'amount' => 30_000]],
        $admin,
    );

    $afterSettleDraft = (new PaymentReminder($freeInstallment->fresh(['invoice.items', 'invoice.creditNotes', 'invoice.installments'])))->draft($contact);
    expect($afterSettleDraft['body'])->toContain('238,00')
        ->and(PortalPaymentPlanData::forCase($project->fresh())->openTotal)->toBe(23_800);

    // 2. Unallocated scalar credit note (credited_item_ids = null) on multi-installment invoice must NOT be guessed onto free position
    app(IssueCreditNote::class)(
        $invoice->fresh(),
        10_000,
        'Unzugeordneter Nachlass',
        $admin,
    );

    $freshFree = $freeInstallment->fresh(['invoice.items', 'invoice.creditNotes', 'invoice.installments']);
    $draft = (new PaymentReminder($freshFree))->draft($contact);
    $portalPlan = PortalPaymentPlanData::forCase($project->fresh());

    expect($draft['body'])->toContain('238,00')
        ->and($portalPlan->openTotal)->toBe(23_800);
});

it('attributes the exact free-item share of a mixed credit note covering both plan rate and free item', function () {
    Notification::fake();
    [$project, $contact, $invoice, $rate, $freeInstallment, $admin] = setupCombiFreeInvoice(settlePlan: false);

    $rateItem = $invoice->items->firstWhere('payment_installment_id', $rate->id);
    $free1 = $invoice->items->whereNull('payment_installment_id')->values()[0];

    // Record partial payment on free installment so paidAmount covers rate (500 €) + free1 (119 €) = 619 €
    app(RecordInvoicePayment::class)(
        $invoice->fresh(),
        SettledVia::Transfer,
        today()->subDays(5)->toDateString(),
        'BANK-2',
        $admin,
        amount: 11_900,
    );

    // Issue one credit note naming BOTH rateItem (500 €) and free1 (119 €) = 619 €
    app(IssueCreditNote::class)(
        $invoice->fresh(),
        null,
        'Rate und Album gutgeschrieben',
        $admin,
        itemIds: [$rateItem->id, $free1->id],
    );

    // Free installment was 238 €, 119 € paid + 119 € credited -> 0 € open
    $freshFree = $freeInstallment->fresh(['invoice.items', 'invoice.creditNotes', 'invoice.installments']);
    $portalPlan = PortalPaymentPlanData::forCase($project->fresh());
    $portalFree = collect($portalPlan->installments)->firstWhere('id', $freeInstallment->public_id);

    expect($portalPlan->openTotal)->toBe(0)
        ->and($portalFree->remaining)->toBe(0)
        ->and($portalFree->portalState)->toBe('paid');

    expect(fn () => app(SendFirstPaymentReminder::class)(
        $invoice->fresh(),
        $admin,
        'Erinnerung',
        'Bitte zahlen',
        $freshFree->public_id,
    ))->toThrow(ValidationException::class);
});

it('subtracts credit notes on standalone invoices without a payment plan across reminders, drafts, and portal', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    $contact = $project->primaryContact();
    $contact->update(['email' => 'standalone.'.uniqid().'@example.test']);

    // Standalone invoice without payment plan: 2 free items of 119 € each = 238 €
    $invoice = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        [
            ['title' => 'Abzüge A', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Abzüge B', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        dueOn: today()->subDays(10)->toDateString(),
        attributes: ['issued_on' => today()->subDays(20)->toDateString()],
        actor: $admin,
    );
    $invoice->forceFill(['sent_at' => now()->subDays(18)])->save();

    $installment = $invoice->installments()->sole();
    expect($installment->payment_plan_id)->toBeNull()
        ->and($installment->amount)->toBe(23_800);

    // Client pays 119 € (Partial)
    app(RecordInvoicePayment::class)(
        $invoice->fresh(),
        SettledVia::Transfer,
        today()->subDays(12)->toDateString(),
        'BANK-ST-1',
        $admin,
        amount: 11_900,
    );

    // Studio issues 59 € scalar credit note (unambiguous: sole installment on invoice) -> 60 € open
    app(IssueCreditNote::class)($invoice->fresh(), 5_900, 'Nachlass', $admin);

    $freshInstallment = $installment->fresh(['invoice.items', 'invoice.creditNotes', 'invoice.installments']);
    $draft = (new PaymentReminder($freshInstallment))->draft($contact);
    $secondDraft = (new PaymentReminder($freshInstallment))->secondDraft($contact);
    $portalPlan = PortalPaymentPlanData::forCase($project->fresh());

    expect($draft['body'])->toContain('60,00')
        ->and($draft['body'])->not->toContain('119,00')
        ->and($secondDraft['body'])->toContain('60,00')
        ->and($secondDraft['body'])->not->toContain('119,00')
        ->and($portalPlan->openTotal)->toBe(6_000)
        ->and($portalPlan->installments[0]->remaining)->toBe(6_000);

    // Studio issues another 60 € credit note -> 0 € open
    app(IssueCreditNote::class)($invoice->fresh(), 6_000, 'Rest erlassen', $admin);

    Notification::fake();
    expect(fn () => app(SendFirstPaymentReminder::class)(
        $invoice->fresh(),
        $admin,
        'Erinnerung',
        'Bitte zahlen',
        $installment->public_id,
    ))->toThrow(ValidationException::class);

    $installment->forceFill([
        'first_reminder_sent_at' => now()->subDays(10),
        'last_reminded_at' => now()->subDays(10),
    ])->save();

    app(DraftPaymentReminders::class)();
    Notification::assertNothingSent();

    $portalPlanZero = PortalPaymentPlanData::forCase($project->fresh());
    expect($portalPlanZero->openTotal)->toBe(0)
        ->and($portalPlanZero->installments[0]->remaining)->toBe(0)
        ->and($portalPlanZero->installments[0]->portalState)->toBe('paid');
});

it('uses the same open amount after credits in workflow mail placeholders and payment_open condition', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    $contact = $project->primaryContact();
    $contact->update(['email' => 'workflow.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $project->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);

    $plan = app(CreatePaymentPlan::class)($project, 20_000, [today()->subDays(5)->toDateString()]);
    $rate = $plan->installments()->sole();
    $invoice = app(IssueInvoice::class)($rate, $admin);
    $invoice->forceFill(['sent_at' => now()->subDays(10)])->save();

    // Partial payment 100 € + 50 € credit note (Nachlass) -> 50 € open
    app(MarkInstallmentPaid::class)(
        $rate->fresh(),
        SettledVia::Transfer,
        today()->subDays(3)->toDateString(),
        'BANK-WF-1',
        $admin,
        amount: 10_000,
    );
    CreditNote::create([
        'invoice_id' => $invoice->id,
        'number' => 'GS-WF-1',
        'issued_at' => now(),
        'amount' => 5_000,
        'refund_amount' => 0,
        'reason' => 'Nachlass',
    ]);

    [$filled] = app(WorkflowPlaceholders::class)->fill('Offen: {Betrag}', $project->fresh(), $contact);
    $portalPlan = PortalPaymentPlanData::forCase($project->fresh());

    expect($filled)->toBe('Offen: '.DocumentMergeData::money(5_000))
        ->and($portalPlan->openTotal)->toBe(5_000)
        ->and(app(AutomationConditions::class)->holds(AutomationCondition::PaymentOpen, $project->fresh()))->toBeTrue();

    // Another 50 € credit note -> 0 € open: payment_open becomes false and workflow has no owed rate
    CreditNote::create([
        'invoice_id' => $invoice->id,
        'number' => 'GS-WF-2',
        'issued_at' => now(),
        'amount' => 5_000,
        'refund_amount' => 0,
        'reason' => 'Rest erlassen',
    ]);

    expect(app(AutomationConditions::class)->holds(AutomationCondition::PaymentOpen, $project->fresh()))->toBeFalse()
        ->and($project->fresh()->paymentPlan->owedRate())->toBeNull()
        ->and(PortalPaymentPlanData::forCase($project->fresh())->openTotal)->toBe(0);
});

it('Z-01 (Diff-1, Bestand-1, PO-1): books the reduced open remainder in Studio and API after a partial credit note, refuses overpayment, and settles cleanly to Paid with 0 € thank-you mail', function () {
    Notification::fake();
    [$project, $contact, $invoice, , $freeInstallment, $admin] = setupCombiFreeInvoice(settlePlan: true);

    $free1 = $invoice->items->whereNull('payment_installment_id')->values()[0];
    app(IssueCreditNote::class)($invoice, null, 'Album entfällt', $admin, itemIds: [$free1->id]);

    $row = InvoiceRowData::fromModel($invoice->fresh(['items', 'installments', 'creditNotes', 'views', 'contact', 'case']));
    expect($row->openAmount)->toBe(11_900)
        ->and($row->openInstallments)->toHaveCount(1)
        ->and($row->openInstallments[0]['remaining'])->toBe(11_900);

    // Overpayment beyond reduced open remainder (119 €) must fail with 422
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'paid_on' => today()->toDateString(),
            'method' => SettledVia::Transfer->value,
            'amount' => 23_800,
            'expected_remaining' => 11_900,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');

    // Booking the exact reduced open remainder (119 €) with expected_remaining = 11_900 succeeds
    Notification::fake();
    Event::fake([InstallmentPaid::class]);

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/zahlung", [
            'paid_on' => today()->toDateString(),
            'method' => SettledVia::Transfer->value,
            'amount' => 11_900,
            'expected_remaining' => 11_900,
            'send_thanks' => true,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    Event::assertDispatched(InstallmentPaid::class);

    $freshFree = $freeInstallment->fresh(['invoice.items', 'invoice.creditNotes', 'invoice.installments']);
    $freshInvoice = $invoice->fresh(['items', 'installments', 'creditNotes']);

    expect($freshFree->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $freshFree->paid_amount)->toBe(11_900)
        ->and($freshFree->remaining())->toBe(0)
        ->and($freshInvoice->openAmount())->toBe(0)
        ->and($freshInvoice->status())->toBe('paid');

    Notification::assertSentTo($contact, PaymentThankYouMail::class, function (PaymentThankYouMail $mail) use ($contact) {
        $rendered = $mail->toMail($contact);

        return str_starts_with($rendered->subject, 'Zahlung erhalten')
            && str_contains(implode("\n", $rendered->introLines), 'vollständig beglichen')
            && ! str_contains(implode("\n", $rendered->introLines), 'Offen sind noch');
    });

    // API POST /api/payment-installments/{id}/paid (exactAmount: true) accepts reduced open remainder after credit note
    $projectApi = bookedContactProject();
    $contactApi = $projectApi->primaryContact();
    $contactApi->update(['email' => 'api-z01.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $projectApi->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $planApi = app(CreatePaymentPlan::class)($projectApi, 20_000, [today()->subDays(5)->toDateString()]);
    $rateApi = $planApi->installments()->sole();
    $invApi = app(IssueInvoice::class)($rateApi, $admin);
    app(MarkInstallmentPaid::class)($rateApi->fresh(), SettledVia::Transfer, today()->subDays(4)->toDateString(), 'B-API-1', $admin, amount: 10_000);
    CreditNote::create([
        'invoice_id' => $invApi->id,
        'number' => 'GS-Z01-API',
        'issued_at' => now(),
        'amount' => 5_000,
        'refund_amount' => 0,
        'reason' => 'Nachlass API',
    ]);

    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));
    useSurface(Surface::API);

    // Overpayment via API (100 € instead of 50 € open) -> 422
    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'z01-overpay')
        ->postJson("/api/payment-installments/{$rateApi->public_id}/paid", [
            'paid_on' => today()->toDateString(),
            'method' => SettledVia::Transfer->value,
            'amount' => 10_000,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');

    // Exact reduced remainder (50 €) -> 200 and status Paid
    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'z01-exact')
        ->postJson("/api/payment-installments/{$rateApi->public_id}/paid", [
            'paid_on' => today()->toDateString(),
            'method' => SettledVia::Transfer->value,
            'amount' => 5_000,
        ])
        ->assertSuccessful();

    expect($rateApi->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $rateApi->fresh()->paid_amount)->toBe(15_000)
        ->and($invApi->fresh(['items', 'installments', 'creditNotes'])->status())->toBe('paid');
});

it('Z-02 (Diff-2, PO-2): sets invoice status to paid, empties openInstallments, and hides transfer block on portal invoice page when free position is credited to 0 €', function () {
    Notification::fake();
    [$project, $contact, $invoice, , $freeInstallment, $admin] = setupCombiFreeInvoice(settlePlan: true);

    $freeItemIds = $invoice->items->whereNull('payment_installment_id')->pluck('id')->all();
    app(IssueCreditNote::class)($invoice, null, 'Komplett gutgeschrieben', $admin, itemIds: $freeItemIds);

    $freshInvoice = $invoice->fresh(['items', 'installments', 'creditNotes', 'views', 'contact', 'case']);
    $row = InvoiceRowData::fromModel($freshInvoice);

    expect($freshInvoice->isPaid())->toBeTrue()
        ->and($row->status)->toBe('paid')
        ->and($row->statusLabel)->toBe('Bezahlt')
        ->and($row->openAmount)->toBe(0)
        ->and($row->overdueAmount)->toBe(0)
        ->and($row->openInstallments)->toBe([])
        ->and($row->dueOn)->toBeNull();

    // Portal invoice detail page shows status 'paid' without transfer block or due date
    useSurface(Surface::PORTAL);
    $props = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$invoice->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['invoice']['status'])->toBe('paid')
        ->and($props['invoice']['paymentLines'])->toBe([]);
});

it('Z-03 (Diff-3): matches settlement_key using public_id on multi-rate invoices without credited_item_ids', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $project = bookedContactProject();
    $contact = $project->primaryContact();
    $contact->update(['email' => 'z03.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $project->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);

    $plan = app(CreatePaymentPlan::class)($project, 100_000, [
        today()->subDays(20)->toDateString(),
        today()->subDays(10)->toDateString(),
    ]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 50_000]);
    $rates[1]->update(['amount' => 50_000]);
    [$r1, $r2] = [$rates[0], $rates[1]];

    $invoice = app(IssueInvoice::class)([$r1, $r2], $admin);
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, today()->subDays(15)->toDateString(), 'B-1', $admin);
    app(MarkInstallmentPaid::class)($r2->fresh(), SettledVia::Transfer, today()->subDays(12)->toDateString(), 'B-2', $admin, amount: 30_000);

    // Legacy settlement credit note with settlement_key using public_id and credited_item_ids = null
    CreditNote::query()->create([
        'invoice_id' => $invoice->id,
        'number' => 'GS-LEGACY-Z03',
        'amount' => 20_000,
        'reason' => 'Abwicklung Altbestand',
        'issued_at' => now()->subDays(5),
        'credited_item_ids' => null,
        'settlement_key' => "settle:{$plan->public_id}:{$r2->public_id}",
    ]);

    $freshR2 = $r2->fresh(['plan', 'invoice.items', 'invoice.creditNotes', 'invoice.installments']);
    $freshInvoice = $invoice->fresh(['items', 'installments.plan', 'creditNotes']);

    expect($freshR2->attributedCreditedAmount())->toBe(20_000)
        ->and($freshR2->remaining())->toBe(0)
        ->and($freshInvoice->openAmount())->toBe(0)
        ->and($freshInvoice->isPaid())->toBeTrue();
});

it('Z-04 (Bestand-2, PO-3): keeps Studio plan, Dashboard KPIs, Anrufen column, and GalleryDownloadGate aligned with Portal and Mail after credit notes', function () {
    Notification::fake();
    [$project, $contact, $invoice, , $freeInstallment, $admin] = setupCombiFreeInvoice(settlePlan: true);

    $freeItems = $invoice->items->whereNull('payment_installment_id')->values();
    $gallery = Gallery::factory()->for($project, 'case')->create([
        'download_rule' => 'after_payment',
        'download_invoice_id' => $invoice->id,
    ]);

    // Escalate free installment so it appears in ReadPaymentColumn
    $freeInstallment->forceFill([
        'first_reminder_sent_at' => now()->subDays(16),
        'second_reminder_sent_at' => now()->subDays(9),
        'reminder_escalated_at' => now()->subDay(),
    ])->save();

    // 1. Partial credit on free1 (119 €) -> 119 € open everywhere
    app(IssueCreditNote::class)($invoice, null, 'Teilgutschrift', $admin, itemIds: [$freeItems[0]->id]);

    $dashboardPartial = app(ReadStartOfDay::class)($admin);
    $columnPartial = app(ReadPaymentColumn::class)($admin);
    $escalatedRow = $columnPartial->firstWhere('projectId', $project->public_id);

    expect($dashboardPartial['kpis']['open'])->toBe(11_900)
        ->and($dashboardPartial['kpis']['overdue'])->toBe(11_900)
        ->and($escalatedRow)->not->toBeNull()
        ->and($escalatedRow->whatTail)->toContain('119')
        ->and(GalleryDownloadGate::allows($gallery->fresh()))->toBeFalse()
        ->and(GalleryDownloadGate::openAmount($gallery->fresh()))->toBe(11_900);

    // 2. Credit remaining free2 (119 €) -> 0 € open everywhere, gallery unlocks, Anrufen row disappears
    app(IssueCreditNote::class)($invoice->fresh(), null, 'Restgutschrift', $admin, itemIds: [$freeItems[1]->id]);

    $dashboardZero = app(ReadStartOfDay::class)($admin);
    $columnZero = app(ReadPaymentColumn::class)($admin);

    expect($dashboardZero['kpis']['open'])->toBe(0)
        ->and($dashboardZero['kpis']['overdue'])->toBe(0)
        ->and($columnZero->firstWhere('projectId', $project->public_id))->toBeNull()
        ->and(GalleryDownloadGate::allows($gallery->fresh()))->toBeTrue()
        ->and(GalleryDownloadGate::openAmount($gallery->fresh()))->toBeNull();

    // 3. PaymentPlanData (Studio plan + API /cases/{case}/money) agrees after partial credit on plan rate
    $projectPlan = bookedContactProject();
    $contactPlan = $projectPlan->primaryContact();
    $contactPlan->update(['email' => 'plan-z04.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $projectPlan->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $plan = app(CreatePaymentPlan::class)($projectPlan, 20_000, [today()->subDays(5)->toDateString()]);
    $rate = $plan->installments()->sole();
    $invPlan = app(IssueInvoice::class)($rate, $admin);
    app(MarkInstallmentPaid::class)($rate->fresh(), SettledVia::Transfer, today()->subDays(4)->toDateString(), 'B-P1', $admin, amount: 10_000);
    CreditNote::create([
        'invoice_id' => $invPlan->id,
        'number' => 'GS-Z04-PLAN',
        'issued_at' => now(),
        'amount' => 5_000,
        'refund_amount' => 0,
        'reason' => 'Nachlass Plan',
    ]);

    $planData = PaymentPlanData::fromModel($plan->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']));
    expect($planData->openTotal)->toBe(5_000)
        ->and($planData->installments[0]->remaining)->toBe(5_000);
});

it('Z-05 (Bestand-3): hides 0 € projectless drafts from inbox, refreshes stale draft amounts after partial credit, and scopes portal credit notes per installment', function () {
    Notification::fake();
    [$project, $contact, $invoice, $rate, $freeInstallment, $admin] = setupCombiFreeInvoice(settlePlan: true);

    $free1 = $invoice->items->whereNull('payment_installment_id')->values()[0];

    // Pre-existing AwaitingApproval draft created BEFORE partial credit note (contains stale 238,00 €)
    $draft = AutomationRun::create([
        'idempotency_key' => DraftPaymentReminders::secondReminderDraftKey($freeInstallment),
        'anchorable_type' => $freeInstallment->getMorphClass(),
        'anchorable_id' => $freeInstallment->id,
        'fired_at' => now()->subDays(2),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Zweite Erinnerung',
        'body' => 'Zu Rechnung '.$invoice->number.' sind noch 238,00 € offen.',
        'contact_ids' => [$contact->id],
    ]);

    app(IssueCreditNote::class)($invoice, null, 'Album storniert', $admin, itemIds: [$free1->id]);

    // 3b: Both reminderPreview and AutomationDraftController::compose reflect updated 119,00 € (not stale 238,00 €)
    $preview = $this->actingAs($admin, 'staff')
        ->getJson("/rechnungen/{$invoice->public_id}/erinnerung")
        ->assertOk()
        ->json();
    expect($preview['message'])->toContain('119,00')
        ->and($preview['message'])->not->toContain('238,00');

    $composeProps = $this->actingAs($admin, 'staff')
        ->get("/posteingang/entwuerfe/{$draft->public_id}/senden")
        ->assertOk()
        ->viewData('page')['props'];
    expect($composeProps['body'])->toContain('119,00')
        ->and($composeProps['body'])->not->toContain('238,00');

    // 3c: Portal creditNotes on combi invoice shows free1 credit note ONLY under free installment, not under plan rate
    $portalPlan = PortalPaymentPlanData::forCase($project->fresh());
    $portalRate = collect($portalPlan->installments)->firstWhere('id', $rate->public_id);
    $portalFree = collect($portalPlan->installments)->firstWhere('id', $freeInstallment->public_id);

    expect($portalRate->creditNotes)->toBe([])
        ->and($portalFree->creditNotes)->toHaveCount(1)
        ->and($portalFree->creditNotes[0]['amount'])->toBe(11_900);

    // 3a: Projectless invoice (case_id = null) credited to 0 € hides its open draft in AutomationRun::awaitingFor()
    $soloContact = Contact::factory()->create(['name' => 'Solo Kunde', 'email' => 'solo.'.uniqid().'@example.test']);
    $soloInvoice = app(IssueInvoice::class)->positions(
        $soloContact,
        null,
        [
            ['title' => 'Print A', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
            ['title' => 'Print B', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        dueOn: today()->subDays(10)->toDateString(),
        attributes: ['issued_on' => today()->subDays(20)->toDateString()],
        actor: $admin,
    );
    $soloInvoice->forceFill(['sent_at' => now()->subDays(18)])->save();
    $soloInst = $soloInvoice->installments()->sole();
    app(RecordInvoicePayment::class)($soloInvoice->fresh(), SettledVia::Transfer, today()->subDays(12)->toDateString(), 'SOLO-1', $admin, amount: 11_900);

    $soloDraft = AutomationRun::create([
        'idempotency_key' => DraftPaymentReminders::secondReminderDraftKey($soloInst),
        'anchorable_type' => $soloInst->getMorphClass(),
        'anchorable_id' => $soloInst->id,
        'fired_at' => now()->subDay(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Zweite Erinnerung Solo',
        'body' => 'Noch 119,00 € offen.',
        'contact_ids' => [$soloContact->id],
    ]);

    expect(AutomationRun::awaitingFor($admin)->pluck('id')->all())->toContain($soloDraft->id);

    app(IssueCreditNote::class)($soloInvoice->fresh(), 11_900, 'Rest erlassen', $admin);

    expect(AutomationRun::awaitingFor($admin)->pluck('id')->all())->not->toContain($soloDraft->id);
});

it('AA-01 (D1): refreshes stored reminder drafts even when the new remaining amount is a numeric suffix of the old amount', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    $contact = $project->primaryContact();
    $contact->update(['email' => 'd1.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $project->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);

    $plan = app(CreatePaymentPlan::class)($project, 200_000, [
        today()->subDays(20)->toDateString(),
        today()->addDays(60)->toDateString(),
    ]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 100_000]);
    $rates[1]->update(['amount' => 100_000]);

    // 1.000,00 € paid plan rate + 1.000,00 € (84_034 net @ 19%) + 119,00 € (10_000 net @ 19%) free positions = 1.119,00 € open
    $invoice = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        [
            ['title' => 'Anzahlung', 'installment' => $rates[0]],
            ['title' => 'Zusatzpaket A', 'quantity' => 1, 'unit_price' => 84_034, 'vat_rate' => 1900],
            ['title' => 'Zusatzpaket B', 'quantity' => 1, 'unit_price' => 10_000, 'vat_rate' => 1900],
        ],
        dueOn: today()->subDays(10)->toDateString(),
        attributes: ['issued_on' => today()->subDays(25)->toDateString()],
        actor: $admin,
    );
    $invoice->forceFill(['sent_at' => now()->subDays(20)])->save();
    app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(15)->toDateString(), 'D1-BANK', $admin);

    $freeInstallment = $invoice->installments()->whereNull('payment_plan_id')->sole();
    $freeItems = $invoice->items()->whereNull('payment_installment_id')->orderBy('sort_order')->get()->values();

    expect((int) $freeInstallment->amount)->toBe(111_900);

    $draft = AutomationRun::create([
        'idempotency_key' => DraftPaymentReminders::secondReminderDraftKey($freeInstallment),
        'anchorable_type' => $freeInstallment->getMorphClass(),
        'anchorable_id' => $freeInstallment->id,
        'fired_at' => now()->subDays(2),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Zweite Erinnerung',
        'body' => 'Zu Rechnung '.$invoice->number.' sind noch 1.119,00 € offen.',
        'contact_ids' => [$contact->id],
    ]);

    // Credit 1.000,00 € position -> remaining is 119,00 € (a suffix of "1.119,00")
    app(IssueCreditNote::class)($invoice->fresh(), null, 'Zusatzpaket A entfällt', $admin, itemIds: [$freeItems[0]->id]);

    expect($freeInstallment->fresh(['invoice.items', 'invoice.creditNotes', 'invoice.installments'])->remaining())->toBe(11_900);

    $preview = $this->actingAs($admin, 'staff')
        ->getJson("/rechnungen/{$invoice->public_id}/erinnerung")
        ->assertOk()
        ->json();
    expect($preview['message'])->toContain('119,00')
        ->and($preview['message'])->not->toContain('1.119,00');

    $composeProps = $this->actingAs($admin, 'staff')
        ->get("/posteingang/entwuerfe/{$draft->public_id}/senden")
        ->assertOk()
        ->viewData('page')['props'];
    expect($composeProps['body'])->toContain('119,00')
        ->and($composeProps['body'])->not->toContain('1.119,00');
});

it('AA-02 (D2): preserves full credit note document amounts across multi-installment notes and full unallocated credit notes in PaymentPlanData and Portal', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    $contact = $project->primaryContact();
    $contact->update(['email' => 'd2.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $project->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);

    // Case 1: Multi-rate invoice (500 € + 300 € = 800 €), one credit note covering BOTH rates (800 €)
    $plan1 = app(CreatePaymentPlan::class)($project, 80_000, [
        today()->subDays(20)->toDateString(),
        today()->subDays(10)->toDateString(),
    ]);
    $rates1 = $plan1->installments()->orderBy('sort_order')->get()->values();
    $rates1[0]->update(['amount' => 50_000]);
    $rates1[1]->update(['amount' => 30_000]);
    $inv1 = app(IssueInvoice::class)([$rates1[0], $rates1[1]], $admin);
    app(MarkInstallmentPaid::class)($rates1[0]->fresh(), SettledVia::Transfer, today()->subDays(15)->toDateString(), 'D2-1', $admin);
    app(MarkInstallmentPaid::class)($rates1[1]->fresh(), SettledVia::Transfer, today()->subDays(14)->toDateString(), 'D2-2', $admin);

    $itemIds1 = $inv1->items()->orderBy('sort_order')->pluck('id')->all();
    $mixedNote = app(IssueCreditNote::class)($inv1->fresh(), null, 'Beide Raten', $admin, itemIds: $itemIds1);
    expect($mixedNote->amount)->toBe(80_000);

    $planData1 = PaymentPlanData::fromModel($plan1->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']));
    expect($planData1->installments[0]->creditNotes)->toHaveCount(1)
        ->and($planData1->installments[0]->creditNotes[0]['amount'])->toBe(80_000)
        ->and($planData1->installments[1]->creditNotes)->toHaveCount(1)
        ->and($planData1->installments[1]->creditNotes[0]['amount'])->toBe(80_000);

    // Case 2: Full unallocated credit note (1.000 €, credited_item_ids = null) on 2-rate invoice (500 € + 500 €)
    $project2 = bookedContactProject();
    $project2->update(['portal_visible' => true]);
    $contact2 = $project2->primaryContact();
    $contact2->update(['email' => 'd2b.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $project2->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $plan2 = app(CreatePaymentPlan::class)($project2, 100_000, [
        today()->subDays(20)->toDateString(),
        today()->subDays(10)->toDateString(),
    ]);
    $rates2 = $plan2->installments()->orderBy('sort_order')->get()->values();
    $rates2[0]->update(['amount' => 50_000]);
    $rates2[1]->update(['amount' => 50_000]);
    $inv2 = app(IssueInvoice::class)([$rates2[0], $rates2[1]], $admin);
    app(MarkInstallmentPaid::class)($rates2[0]->fresh(), SettledVia::Transfer, today()->subDays(15)->toDateString(), 'D2-3', $admin);
    app(MarkInstallmentPaid::class)($rates2[1]->fresh(), SettledVia::Transfer, today()->subDays(14)->toDateString(), 'D2-4', $admin);
    app(IssueCreditNote::class)($inv2->fresh(), 100_000, 'Vollgutschrift ohne Positionen', $admin);

    $portalPlan2 = PortalPaymentPlanData::forCase($project2->fresh());
    expect($portalPlan2->installments[0]->creditNotes)->toHaveCount(1)
        ->and($portalPlan2->installments[0]->creditNotes[0]['amount'])->toBe(100_000)
        ->and($portalPlan2->installments[1]->creditNotes)->toHaveCount(1)
        ->and($portalPlan2->installments[1]->creditNotes[0]['amount'])->toBe(100_000);
});

it('AA-03 (B1): deducts imported credit notes from partially paid imported invoices, blocks overpayment, and updates status and KPIs', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $project = bookedContactProject();
    $contact = $project->primaryContact();
    $contact->update(['email' => 'b1.'.uniqid().'@example.test']);

    // Imported invoice: 500 € total, 200 € historical payment (creates Paid 200 € + Invoiced 300 €)
    $imported = app(ImportInvoice::class)(
        [
            'number' => 'IMP-B1-500',
            'issued_on' => today()->subDays(30)->toDateString(),
            'due_on' => today()->subDays(10)->toDateString(),
            'total' => 50_000,
            'payments' => [
                ['amount' => 20_000, 'paid_on' => today()->subDays(20)->toDateString(), 'method' => 'transfer'],
            ],
            'tax_lines' => [
                ['rate' => 1900, 'net' => 42_017, 'vat' => 7_983],
            ],
        ],
        $contact,
        $project,
        null,
        $admin,
    );

    // 1. Partial imported credit note (100 €) -> 200 € open remaining
    app(ImportCreditNote::class)(
        $imported->fresh(),
        [
            'number' => 'GS-IMP-B1-1',
            'issued_on' => today()->subDays(5)->toDateString(),
            'amount' => 10_000,
            'reason' => 'Teilnachlass',
        ],
        null,
        $admin,
    );

    $freshPartial = $imported->fresh(['items', 'installments', 'creditNotes']);
    expect($freshPartial->openAmount())->toBe(20_000)
        ->and($freshPartial->isPaid())->toBeFalse()
        ->and(app(ReadStartOfDay::class)($admin)['kpis']['open'])->toBe(20_000);

    // Overpayment (250 € > 200 € open) must fail with 422
    expect(fn () => app(RecordInvoicePayment::class)(
        $freshPartial,
        SettledVia::Transfer,
        today()->toDateString(),
        'B1-OVER',
        $admin,
        amount: 25_000,
    ))->toThrow(ValidationException::class);

    // 2. Second imported credit note (200 €) -> 0 € open, status 'paid', KPIs 0, no further payment accepted
    app(ImportCreditNote::class)(
        $imported->fresh(),
        [
            'number' => 'GS-IMP-B1-2',
            'issued_on' => today()->subDays(2)->toDateString(),
            'amount' => 20_000,
            'reason' => 'Restgutschrift',
        ],
        null,
        $admin,
    );

    $freshZero = $imported->fresh(['items', 'installments', 'creditNotes']);
    $rowZero = InvoiceRowData::fromModel($freshZero->fresh(['items', 'installments', 'creditNotes', 'views', 'contact', 'case']));

    expect($freshZero->openAmount())->toBe(0)
        ->and($freshZero->isPaid())->toBeTrue()
        ->and($freshZero->status())->toBe('paid')
        ->and($rowZero->openInstallments)->toBe([])
        ->and(app(ReadStartOfDay::class)($admin)['kpis']['open'])->toBe(0);

    expect(fn () => app(RecordInvoicePayment::class)(
        $freshZero,
        SettledVia::Transfer,
        today()->toDateString(),
        'B1-EXTRA',
        $admin,
        amount: 10_000,
    ))->toThrow(ValidationException::class);
});

it('AA-04 (B2): includes Partial installments in PaymentPlan::owedRate and accounts for credit notes in ReadNextAction', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $this->actingAs($admin, 'staff');

    $project = bookedContactProject();
    $contact = $project->primaryContact();
    $contact->update(['email' => 'b2.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $project->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);

    // 2-rate plan: Rate 1 (200 €, overdue, 100 € paid + 50 € credit = 50 € open Partial), Rate 2 (500 €, due in 30 days Invoiced)
    $plan = app(CreatePaymentPlan::class)($project, 70_000, [
        today()->subDays(10)->toDateString(),
        today()->addDays(30)->toDateString(),
    ]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 20_000]);
    $rates[1]->update(['amount' => 50_000]);

    $inv1 = app(IssueInvoice::class)($rates[0], $admin);
    app(IssueInvoice::class)($rates[1], $admin);

    app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'B2-1', $admin, amount: 10_000);
    CreditNote::create([
        'invoice_id' => $inv1->id,
        'number' => 'GS-AA04-1',
        'issued_at' => now(),
        'amount' => 5_000,
        'refund_amount' => 0,
        'reason' => 'Nachlass Rate 1',
    ]);

    // owedRate() must pick Partial Rate 1 (50 €), NOT Rate 2 (500 €)
    expect($plan->fresh()->owedRate()?->id)->toBe($rates[0]->id);
    [$filled] = app(WorkflowPlaceholders::class)->fill('{Betrag}', $project->fresh(), $contact);
    expect($filled)->toBe(DocumentMergeData::money(5_000));

    // Now settle Rate 2 fully and credit remaining 50 € on Rate 1 -> 0 € open total
    app(MarkInstallmentPaid::class)($rates[1]->fresh(), SettledVia::Transfer, today()->subDays(2)->toDateString(), 'B2-2', $admin);
    CreditNote::create([
        'invoice_id' => $inv1->id,
        'number' => 'GS-AA04-2',
        'issued_at' => now(),
        'amount' => 5_000,
        'refund_amount' => 0,
        'reason' => 'Rest Rate 1',
    ]);

    // Satisfy earlier ReadNextAction steps (form, delivered shoot, gallery) so payment/complete step is reached
    FormInstance::factory()->for($project, 'case')->create();
    $shoot = Shoot::factory()->for($project, 'case')->create(['status' => 'delivered']);
    $project->shoots()->where('id', '!=', $shoot->id)->delete();
    Gallery::factory()->for($project, 'case')->create();

    $next = app(ReadNextAction::class)($project->fresh());
    expect($next['label'] ?? null)->toBe('project.completeMenu');
});

it('AA-05 (B3): CashFlowForecast deducts credit notes from overdue/due/projects and sums effectivePaidAmount in received', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $project = bookedContactProject();
    $contact = $project->primaryContact();
    $contact->update(['email' => 'b3.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $project->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);

    // Rate 1: overdue (2 months ago), 200 €, 100 € paid + 100 € credited -> 0 € open
    // Rate 2: due this month, 200 €, 50 € paid + 50 € credited -> 100 € due; then pay remaining 100 € -> Paid with paid_amount 150 € (not 200 €)
    $plan = app(CreatePaymentPlan::class)($project, 40_000, [
        now()->subMonths(2)->startOfMonth()->toDateString(),
        now()->startOfMonth()->addDays(10)->toDateString(),
    ]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 20_000]);
    $rates[1]->update(['amount' => 20_000]);

    $inv1 = app(IssueInvoice::class)($rates[0], $admin);
    $inv1->forceFill(['issued_at' => now()->subMonths(3), 'due_on' => now()->subMonths(2)->startOfMonth()->toDateString()])->save();
    $inv2 = app(IssueInvoice::class)($rates[1], $admin);
    $inv2->forceFill(['issued_at' => now()->startOfMonth(), 'due_on' => now()->startOfMonth()->addDays(10)->toDateString()])->save();

    app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, now()->subMonths(2)->toDateString(), 'B3-1', $admin, amount: 10_000);
    CreditNote::create([
        'invoice_id' => $inv1->id,
        'number' => 'GS-AA05-1',
        'issued_at' => now()->subMonths(2),
        'amount' => 10_000,
        'refund_amount' => 0,
        'reason' => 'Rest Rate 1 erlassen',
    ]);

    app(MarkInstallmentPaid::class)($rates[1]->fresh(), SettledVia::Transfer, now()->startOfMonth()->toDateString(), 'B3-2a', $admin, amount: 5_000);
    CreditNote::create([
        'invoice_id' => $inv2->id,
        'number' => 'GS-AA05-2',
        'issued_at' => now()->startOfMonth(),
        'amount' => 5_000,
        'refund_amount' => 0,
        'reason' => 'Nachlass Rate 2',
    ]);

    $forecastBeforeFinalPay = CashFlowForecast::build();
    expect($forecastBeforeFinalPay['overdue'])->toBe(0)
        ->and($forecastBeforeFinalPay['months'][0]['due'])->toBe(10_000);

    // Pay the remaining 100 € on Rate 2 -> status Paid, paid_amount = 150 € (NOT 200 €)
    app(MarkInstallmentPaid::class)($rates[1]->fresh(), SettledVia::Transfer, now()->startOfMonth()->addDay()->toDateString(), 'B3-2b', $admin, amount: 10_000);

    $forecastAfterPay = CashFlowForecast::build();
    $past = CashFlowForecast::past();
    $currentMonth = now()->format('Y-m');

    expect($forecastAfterPay['overdue'])->toBe(0)
        ->and($forecastAfterPay['projects'])->toBe(0)
        ->and($forecastAfterPay['months'][0]['due'])->toBe(0)
        ->and($forecastAfterPay['months'][0]['received'])->toBe(15_000)
        ->and(collect($past['months'])->firstWhere('month', $currentMonth)['received'])->toBe(15_000);
});

it('AA-06 (B4): marks a multi-rate invoice as paid after SettlePaymentPlan::dropOpen leaves 0 € open and exposes credited status in PaymentPlanData', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $project = bookedContactProject();
    $contact = $project->primaryContact();
    $contact->update(['email' => 'b4.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $project->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);

    $plan = app(CreatePaymentPlan::class)($project, 100_000, [
        today()->subDays(20)->toDateString(),
        today()->addDays(20)->toDateString(),
    ]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 50_000]);
    $rates[1]->update(['amount' => 50_000]);

    $invoice = app(IssueInvoice::class)([$rates[0], $rates[1]], $admin);
    app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(15)->toDateString(), 'B4-1', $admin);

    // Settle plan keeping r1; r2 is cancelled by dropOpen() -> 0 € open on invoice
    app(SettlePaymentPlan::class)($plan->fresh(), [$rates[0]->public_id => ['action' => 'keep']], $admin);

    $freshInvoice = $invoice->fresh(['items', 'installments', 'creditNotes']);
    expect($freshInvoice->openAmount())->toBe(0)
        ->and($freshInvoice->isPaid())->toBeTrue()
        ->and($freshInvoice->status())->toBe('paid');

    // Complementary check: Partial rate credited to 0 € shows status 'paid' / 'Gutgeschrieben' in PaymentPlanData (and API /money)
    $project2 = bookedContactProject();
    $contact2 = $project2->primaryContact();
    $contact2->update(['email' => 'b4b.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $project2->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $plan2 = app(CreatePaymentPlan::class)($project2, 20_000, [today()->subDays(5)->toDateString()]);
    $rate2 = $plan2->installments()->sole();
    $inv2 = app(IssueInvoice::class)($rate2, $admin);
    app(MarkInstallmentPaid::class)($rate2->fresh(), SettledVia::Transfer, today()->subDays(3)->toDateString(), 'B4-2', $admin, amount: 10_000);
    CreditNote::create([
        'invoice_id' => $inv2->id,
        'number' => 'GS-AA06-2',
        'issued_at' => now(),
        'amount' => 10_000,
        'refund_amount' => 0,
        'reason' => 'Rest gutgeschrieben',
    ]);

    $planData2 = PaymentPlanData::fromModel($plan2->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']));
    expect($planData2->installments[0]->remaining)->toBe(0)
        ->and($planData2->installments[0]->status)->toBe('credited')
        ->and($planData2->installments[0]->statusLabel)->toBe('Gutgeschrieben')
        ->and($planData2->installments[0]->invoiceStatus)->toBe('paid');
});

it('BB-01 (Fund 1): never double-deducts imported credit notes across 0, 1, and 2 historical partial payments after payment undo and subsequent booking', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $project = bookedContactProject();
    $contact = $project->primaryContact();
    $contact->update(['email' => 'bb01.'.uniqid().'@example.test']);

    // Case A: Import with 0 partial payments (500 € open) + 150 € credit -> 350 € open -> book 350 €
    $imp0 = app(ImportInvoice::class)([
        'number' => 'IMP-BB01-0',
        'issued_on' => today()->subDays(30)->toDateString(),
        'due_on' => today()->subDays(10)->toDateString(),
        'total' => 50_000,
        'tax_lines' => [['rate' => 1900, 'net' => 42_017, 'vat' => 7_983]],
    ], $contact, $project, null, $admin);

    app(ImportCreditNote::class)($imp0->fresh(), [
        'number' => 'GS-BB01-0',
        'issued_on' => today()->subDays(5)->toDateString(),
        'amount' => 15_000,
        'reason' => 'Nachlass',
    ], null, $admin);

    expect($imp0->fresh(['installments', 'creditNotes'])->openAmount())->toBe(35_000);
    app(RecordInvoicePayment::class)($imp0->fresh(), SettledVia::Transfer, today()->toDateString(), 'BB01-0', $admin, amount: 35_000);
    expect($imp0->fresh(['installments', 'creditNotes'])->openAmount())->toBe(0)
        ->and($imp0->fresh(['installments', 'creditNotes'])->isPaid())->toBeTrue();

    // Case B: Import with 1 partial payment (200 € Paid + 300 € Invoiced) -> undo 200 € -> 2x 150 € credit -> 200 € open (NOT 0 €!) -> book 200 €
    $imp1 = app(ImportInvoice::class)([
        'number' => 'IMP-BB01-1',
        'issued_on' => today()->subDays(45)->toDateString(),
        'due_on' => now()->subMonths(2)->startOfMonth()->toDateString(),
        'total' => 50_000,
        'payments' => [
            ['amount' => 20_000, 'paid_on' => today()->subDays(40)->toDateString(), 'method' => 'transfer'],
        ],
        'tax_lines' => [['rate' => 1900, 'net' => 42_017, 'vat' => 7_983]],
    ], $contact, $project, null, $admin);

    $row0 = $imp1->installments()->orderBy('sort_order')->first();
    app(UndoInstallmentPayment::class)($row0, $admin);

    app(ImportCreditNote::class)($imp1->fresh(), [
        'number' => 'GS-BB01-1a',
        'issued_on' => today()->subDays(5)->toDateString(),
        'amount' => 15_000,
        'reason' => 'Teilgutschrift 1',
    ], null, $admin);

    expect($imp1->fresh(['installments', 'creditNotes'])->openAmount())->toBe(35_000);

    app(ImportCreditNote::class)($imp1->fresh(), [
        'number' => 'GS-BB01-1b',
        'issued_on' => today()->subDays(4)->toDateString(),
        'amount' => 15_000,
        'reason' => 'Teilgutschrift 2',
    ], null, $admin);

    $freshImp1 = $imp1->fresh(['installments', 'creditNotes']);
    expect($freshImp1->openAmount())->toBe(20_000)
        ->and($freshImp1->isPaid())->toBeFalse()
        ->and(app(ReadStartOfDay::class)($admin)['kpis']['open'])->toBe(20_000)
        ->and(CashFlowForecast::build()['overdue'])->toBe(20_000);

    // Booking the real 200 € open remainder succeeds; overpayment (201 €) fails with 422
    expect(fn () => app(RecordInvoicePayment::class)($freshImp1, SettledVia::Transfer, today()->toDateString(), 'BB01-1-OVER', $admin, amount: 20_100))
        ->toThrow(ValidationException::class);

    app(RecordInvoicePayment::class)($freshImp1, SettledVia::Transfer, today()->toDateString(), 'BB01-1-OK', $admin, amount: 20_000);
    expect($imp1->fresh(['installments', 'creditNotes'])->openAmount())->toBe(0)
        ->and($imp1->fresh(['installments', 'creditNotes'])->isPaid())->toBeTrue();

    // Case C: Import with 2 partial payments (150 € + 150 € + 200 € open) -> undo BOTH -> 200 € credit -> 300 € open -> book 300 € across remaining rows
    $imp2 = app(ImportInvoice::class)([
        'number' => 'IMP-BB01-2',
        'issued_on' => today()->subDays(30)->toDateString(),
        'due_on' => today()->subDays(10)->toDateString(),
        'total' => 50_000,
        'payments' => [
            ['amount' => 15_000, 'paid_on' => today()->subDays(25)->toDateString(), 'method' => 'transfer'],
            ['amount' => 15_000, 'paid_on' => today()->subDays(20)->toDateString(), 'method' => 'transfer'],
        ],
        'tax_lines' => [['rate' => 1900, 'net' => 42_017, 'vat' => 7_983]],
    ], $contact, $project, null, $admin);

    $imp2Rows = $imp2->installments()->orderBy('sort_order')->get()->values();
    app(UndoInstallmentPayment::class)($imp2Rows[0], $admin);
    app(UndoInstallmentPayment::class)($imp2Rows[1], $admin);

    app(ImportCreditNote::class)($imp2->fresh(), [
        'number' => 'GS-BB01-2',
        'issued_on' => today()->subDays(5)->toDateString(),
        'amount' => 20_000,
        'reason' => 'Gutschrift',
    ], null, $admin);

    expect($imp2->fresh(['installments', 'creditNotes'])->openAmount())->toBe(30_000)
        ->and($imp2->fresh(['installments', 'creditNotes'])->isPaid())->toBeFalse();

    // Book full 300 € across Row 1 (100 €) and Row 2 (200 €) in one RecordInvoicePayment call without mid-loop credit shift
    app(RecordInvoicePayment::class)($imp2->fresh(), SettledVia::Transfer, today()->toDateString(), 'BB01-2-ALL', $admin, amount: 30_000);
    expect($imp2->fresh(['installments', 'creditNotes'])->paidAmount())->toBe(30_000)
        ->and($imp2->fresh(['installments', 'creditNotes'])->openAmount())->toBe(0)
        ->and($imp2->fresh(['installments', 'creditNotes'])->isPaid())->toBeTrue();

    // Case D: Credit -> Partial payment -> Final payment on 1-partial imported invoice (undo blocked once credit exists)
    $impD = app(ImportInvoice::class)([
        'number' => 'IMP-BB01-D',
        'issued_on' => today()->subDays(45)->toDateString(),
        'due_on' => now()->subMonths(2)->startOfMonth()->toDateString(),
        'total' => 50_000,
        'payments' => [
            ['amount' => 10_000, 'paid_on' => today()->subDays(40)->toDateString(), 'method' => 'transfer'],
        ],
        'tax_lines' => [['rate' => 1900, 'net' => 42_017, 'vat' => 7_983]],
    ], $contact, $project, null, $admin);

    app(ImportCreditNote::class)($impD->fresh(), [
        'number' => 'GS-BB01-D',
        'issued_on' => today()->subDays(5)->toDateString(),
        'amount' => 15_000,
        'reason' => 'Vorab-Gutschrift',
    ], null, $admin);
    expect($impD->fresh(['installments', 'creditNotes'])->openAmount())->toBe(25_000)
        ->and($impD->fresh(['installments', 'creditNotes'])->status())->toBe('overdue')
        ->and(CashFlowForecast::build()['overdue'])->toBe(25_000)
        ->and(UndoInstallmentPayment::allowed($impD->installments()->orderBy('sort_order')->first()->fresh(['invoice.creditNotes'])))->toBeFalse();

    app(RecordInvoicePayment::class)($impD->fresh(), SettledVia::Transfer, today()->toDateString(), 'BB01-D-PART', $admin, amount: 10_000);
    expect($impD->fresh(['installments', 'creditNotes'])->openAmount())->toBe(15_000)
        ->and($impD->fresh(['installments', 'creditNotes'])->status())->toBe('overdue')
        ->and(CashFlowForecast::build()['overdue'])->toBe(15_000);

    app(RecordInvoicePayment::class)($impD->fresh(), SettledVia::Transfer, today()->toDateString(), 'BB01-D-FINAL', $admin, amount: 15_000);
    expect($impD->fresh(['installments', 'creditNotes'])->openAmount())->toBe(0)
        ->and($impD->fresh(['installments', 'creditNotes'])->isPaid())->toBeTrue();

    // Case E: Import with 2 partials (150 € + 150 € + 200 € open) -> undo ONLY Row 2 (before credit) -> 100 € credit -> 250 € open -> book 250 €
    $impE = app(ImportInvoice::class)([
        'number' => 'IMP-BB01-E',
        'issued_on' => today()->subDays(45)->toDateString(),
        'due_on' => now()->subMonths(2)->startOfMonth()->toDateString(),
        'total' => 50_000,
        'payments' => [
            ['amount' => 15_000, 'paid_on' => today()->subDays(40)->toDateString(), 'method' => 'transfer'],
            ['amount' => 15_000, 'paid_on' => today()->subDays(35)->toDateString(), 'method' => 'transfer'],
        ],
        'tax_lines' => [['rate' => 1900, 'net' => 42_017, 'vat' => 7_983]],
    ], $contact, $project, null, $admin);

    $impERows = $impE->installments()->orderBy('sort_order')->get()->values();
    app(UndoInstallmentPayment::class)($impERows[1], $admin);

    app(ImportCreditNote::class)($impE->fresh(), [
        'number' => 'GS-BB01-E',
        'issued_on' => today()->subDays(5)->toDateString(),
        'amount' => 10_000,
        'reason' => 'Teilnachlass',
    ], null, $admin);

    expect($impE->fresh(['installments', 'creditNotes'])->paidAmount())->toBe(15_000)
        ->and($impE->fresh(['installments', 'creditNotes'])->openAmount())->toBe(25_000)
        ->and($impE->fresh(['installments', 'creditNotes'])->status())->toBe('overdue')
        ->and(CashFlowForecast::build()['overdue'])->toBe(25_000);

    app(RecordInvoicePayment::class)($impE->fresh(), SettledVia::Transfer, today()->toDateString(), 'BB01-E-FINISH', $admin, amount: 25_000);
    expect($impE->fresh(['installments', 'creditNotes'])->paidAmount())->toBe(40_000)
        ->and($impE->fresh(['installments', 'creditNotes'])->openAmount())->toBe(0)
        ->and($impE->fresh(['installments', 'creditNotes'])->isPaid())->toBeTrue();
});

it('BB-02 (Fund 2): exposes status credited instead of paid for unpaid credit-settled plan rates so Studio never flags undated tick', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $project = bookedContactProject();
    $contact = $project->primaryContact();
    $contact->update(['email' => 'bb02.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $project->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);

    $plan = app(CreatePaymentPlan::class)($project, 80_000, [
        today()->subDays(20)->toDateString(),
        today()->addDays(10)->toDateString(),
    ]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 50_000]);
    $rates[1]->update(['amount' => 30_000]);

    $invoice = app(IssueInvoice::class)([$rates[0], $rates[1]], $admin);
    app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(15)->toDateString(), 'BB02-1', $admin);

    $rate2Item = $invoice->items()->where('payment_installment_id', $rates[1]->id)->sole();
    app(IssueCreditNote::class)($invoice->fresh(), null, 'Rate 2 erlassen', $admin, itemIds: [$rate2Item->id]);

    $planData = PaymentPlanData::fromModel($plan->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']));
    $rate2Data = $planData->installments[1];

    expect($rate2Data->status)->toBe('credited')
        ->and($rate2Data->statusLabel)->toBe('Gutgeschrieben')
        ->and($rate2Data->remaining)->toBe(0)
        ->and($rate2Data->settledVia)->toBeNull()
        ->and($rate2Data->paidOn)->toBeNull()
        ->and($rate2Data->invoiceStatus)->toBe('paid');
});

it('BB-03 (Fund 3): CashFlowForecast counts Partial payments in received and past projects regardless of payment-vs-credit order', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $project = bookedContactProject();
    $contact = $project->primaryContact();
    $contact->update(['email' => 'bb03.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $project->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);

    // Order A: 200 € rate due this month -> 100 € payment FIRST (status Partial) -> THEN 100 € credit note (0 € open, DB status stays Partial)
    $plan = app(CreatePaymentPlan::class)($project, 20_000, [
        now()->startOfMonth()->addDays(10)->toDateString(),
    ]);
    $rate = $plan->installments()->sole();
    $invoice = app(IssueInvoice::class)($rate, $admin);
    $invoice->forceFill(['issued_at' => now()->startOfMonth(), 'due_on' => now()->startOfMonth()->addDays(10)->toDateString()])->save();

    app(MarkInstallmentPaid::class)($rate->fresh(), SettledVia::Transfer, now()->startOfMonth()->addDay()->toDateString(), 'BB03-1', $admin, amount: 10_000);
    CreditNote::create([
        'invoice_id' => $invoice->id,
        'number' => 'GS-BB03-1',
        'issued_at' => now()->startOfMonth()->addDay(),
        'amount' => 10_000,
        'refund_amount' => 0,
        'reason' => 'Rest erlassen',
    ]);

    $forecast = CashFlowForecast::build();
    $past = CashFlowForecast::past();
    $currentMonth = now()->format('Y-m');

    expect($forecast['overdue'])->toBe(0)
        ->and($forecast['projects'])->toBe(0)
        ->and($forecast['months'][0]['due'])->toBe(0)
        ->and($forecast['months'][0]['received'])->toBe(10_000)
        ->and(collect($past['months'])->firstWhere('month', $currentMonth)['received'])->toBe(10_000)
        ->and($past['projects'])->toBe(1);

    // Order B: separate project — Partial payment (100 €) without credit -> counted in received & past.projects, then undone
    $projectB = bookedContactProject();
    $projectB->primaryContact()->update(['email' => 'bb03b.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $projectB->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $planB = app(CreatePaymentPlan::class)($projectB, 20_000, [
        now()->startOfMonth()->addDays(10)->toDateString(),
    ]);
    $rateB = $planB->installments()->sole();
    $invoiceB = app(IssueInvoice::class)($rateB, $admin);
    $invoiceB->forceFill(['issued_at' => now()->startOfMonth(), 'due_on' => now()->startOfMonth()->addDays(10)->toDateString()])->save();

    app(MarkInstallmentPaid::class)($rateB->fresh(), SettledVia::Transfer, now()->startOfMonth()->addDay()->toDateString(), 'BB03-2', $admin, amount: 10_000);

    $forecastBoth = CashFlowForecast::build();
    $pastBoth = CashFlowForecast::past();
    expect($forecastBoth['months'][0]['due'])->toBe(10_000)
        ->and($forecastBoth['months'][0]['received'])->toBe(20_000)
        ->and(collect($pastBoth['months'])->firstWhere('month', $currentMonth)['received'])->toBe(20_000)
        ->and($pastBoth['projects'])->toBe(2);

    // Undo Order B payment -> received drops back to 100 €, past.projects drops to 1, due rises to 200 €
    app(UndoInstallmentPayment::class)($rateB->fresh(), $admin);
    $forecastAfterUndo = CashFlowForecast::build();
    $pastAfterUndo = CashFlowForecast::past();
    expect($forecastAfterUndo['months'][0]['due'])->toBe(20_000)
        ->and($forecastAfterUndo['months'][0]['received'])->toBe(10_000)
        ->and(collect($pastAfterUndo['months'])->firstWhere('month', $currentMonth)['received'])->toBe(10_000)
        ->and($pastAfterUndo['projects'])->toBe(1);

    // Order C: Credit FIRST (100 €) -> Payment (100 €) on imported invoice -> received adds real 100 € (not full 200 €)
    $impC = app(ImportInvoice::class)([
        'number' => 'IMP-BB03-C',
        'issued_on' => now()->startOfMonth()->toDateString(),
        'due_on' => now()->startOfMonth()->addDays(10)->toDateString(),
        'total' => 20_000,
        'tax_lines' => [['rate' => 1900, 'net' => 16_807, 'vat' => 3_193]],
    ], $contact, $project, null, $admin);
    app(ImportCreditNote::class)($impC->fresh(), [
        'number' => 'GS-BB03-C',
        'issued_on' => now()->startOfMonth()->addDay()->toDateString(),
        'amount' => 10_000,
        'reason' => 'Vorab-Nachlass',
    ], null, $admin);
    app(RecordInvoicePayment::class)($impC->fresh(), SettledVia::Transfer, now()->startOfMonth()->addDays(2)->toDateString(), 'BB03-3', $admin, amount: 10_000);

    $forecastC = CashFlowForecast::build();
    $pastC = CashFlowForecast::past();
    expect($forecastC['months'][0]['due'])->toBe(20_000)
        ->and($forecastC['months'][0]['received'])->toBe(20_000)
        ->and(collect($pastC['months'])->firstWhere('month', $currentMonth)['received'])->toBe(20_000);
});

it('BB-04 (Fund 4): omits unallocated credit notes from cancelled installments in Portal and PaymentPlanData', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    $contact = $project->primaryContact();
    $contact->update(['email' => 'bb04.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $project->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);

    $plan = app(CreatePaymentPlan::class)($project, 100_000, [
        today()->subDays(20)->toDateString(),
        today()->addDays(20)->toDateString(),
    ]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 50_000]);
    $rates[1]->update(['amount' => 50_000]);

    $invoice = app(IssueInvoice::class)([$rates[0], $rates[1]], $admin);
    app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(15)->toDateString(), 'BB04-1', $admin);

    // Settle plan keeping Rate 1 -> Rate 2 becomes Cancelled via dropOpen()
    app(SettlePaymentPlan::class)($plan->fresh(), [$rates[0]->public_id => ['action' => 'keep']], $admin);

    // Issue scalar credit note (200 €, credited_item_ids = null)
    app(IssueCreditNote::class)($invoice->fresh(), 20_000, 'Nachlass', $admin);

    $portalPlan = PortalPaymentPlanData::forCase($project->fresh());
    $portalRate1 = collect($portalPlan->installments)->firstWhere('id', $rates[0]->public_id);
    $portalRate2 = collect($portalPlan->installments)->firstWhere('id', $rates[1]->public_id);
    $studioPlan = PaymentPlanData::fromModel($plan->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']));
    $studioRate1 = collect($studioPlan->installments)->firstWhere('id', $rates[0]->public_id);
    $studioRate2 = collect($studioPlan->installments)->firstWhere('id', $rates[1]->public_id);

    expect($portalRate1->creditNotes)->toHaveCount(1)
        ->and($portalRate1->creditNotes[0]['amount'])->toBe(20_000)
        ->and($portalRate2->portalState)->toBe('cancelled')
        ->and($portalRate2->creditNotes)->toBe([])
        ->and($studioRate1->creditNotes)->toHaveCount(1)
        ->and($studioRate2->status)->toBe('cancelled')
        ->and($studioRate2->creditNotes)->toBe([]);
});

it('CC-01 (Fund 2): never moves a cancelled rate exclusive position credit note onto a kept sibling rate after SettlePaymentPlan', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    $contact = $project->primaryContact();
    $contact->update(['email' => 'cc01.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $project->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);

    $plan = app(CreatePaymentPlan::class)($project, 80_000, [
        today()->subDays(20)->toDateString(),
        today()->addDays(20)->toDateString(),
    ]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 50_000]);
    $rates[1]->update(['amount' => 30_000]);

    $invoice = app(IssueInvoice::class)([$rates[0], $rates[1]], $admin);
    app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(15)->toDateString(), 'CC01-1', $admin);

    $rate2Item = $invoice->items()->where('payment_installment_id', $rates[1]->id)->sole();
    app(IssueCreditNote::class)($invoice->fresh(), null, 'Rate 2 erlassen', $admin, itemIds: [$rate2Item->id]);

    // Before settlement: GS belongs exclusively to Rate 2
    $beforePortal = PortalPaymentPlanData::forCase($project->fresh());
    expect(collect($beforePortal->installments)->firstWhere('id', $rates[0]->public_id)->creditNotes)->toBe([])
        ->and(collect($beforePortal->installments)->firstWhere('id', $rates[1]->public_id)->creditNotes)->toHaveCount(1);

    // Settle plan keeping Rate 1 -> Rate 2 is cancelled via dropOpen()
    app(SettlePaymentPlan::class)($plan->fresh(), [$rates[0]->public_id => ['action' => 'keep']], $admin);

    $afterPortal = PortalPaymentPlanData::forCase($project->fresh());
    $afterStudio = PaymentPlanData::fromModel($plan->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']));

    expect(collect($afterPortal->installments)->firstWhere('id', $rates[0]->public_id)->creditNotes)->toBe([])
        ->and(collect($afterPortal->installments)->firstWhere('id', $rates[1]->public_id)->creditNotes)->toBe([])
        ->and(collect($afterStudio->installments)->firstWhere('id', $rates[0]->public_id)->creditNotes)->toBe([])
        ->and(collect($afterStudio->installments)->firstWhere('id', $rates[1]->public_id)->creditNotes)->toBe([]);
});

it('CC-02 (Fund 3): reopens Paid installments when imported credit notes are deleted or reduced across single/multi-row and before/after full payment', function () {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $project = bookedContactProject();
    $contact = $project->primaryContact();
    $contact->update(['email' => 'cc02.'.uniqid().'@example.test']);
    $overdueDate = now()->subMonths(2)->startOfMonth()->toDateString();

    // 1) Multi-row, BEFORE full payment: reduce (150 -> 50) then delete (50 -> 0)
    $multiBefore = app(ImportInvoice::class)([
        'number' => 'IMP-CC02-MB',
        'issued_on' => today()->subDays(45)->toDateString(),
        'due_on' => $overdueDate,
        'total' => 50_000,
        'payments' => [
            ['amount' => 20_000, 'paid_on' => today()->subDays(40)->toDateString(), 'method' => 'transfer'],
        ],
        'tax_lines' => [['rate' => 1900, 'net' => 42_017, 'vat' => 7_983]],
    ], $contact, $project, null, $admin);

    app(UndoInstallmentPayment::class)($multiBefore->installments()->orderBy('sort_order')->first(), $admin);
    $cnMB = app(ImportCreditNote::class)($multiBefore->fresh(), [
        'number' => 'GS-CC02-MB',
        'issued_on' => today()->subDays(5)->toDateString(),
        'amount' => 15_000,
        'reason' => 'Nachlass',
    ], null, $admin);

    // Partial payment 100 € marks row0 Paid (paid_amount 50 €) and row1 Partial (paid_amount 50 €)
    app(RecordInvoicePayment::class)($multiBefore->fresh(), SettledVia::Transfer, today()->toDateString(), 'CC02-MB-1', $admin, amount: 10_000);
    expect($multiBefore->fresh(['installments', 'creditNotes'])->openAmount())->toBe(25_000);

    // Reduce 150 € -> 50 € => 350 € open
    app(UpdateImportedCreditNote::class)($cnMB->fresh(), [
        'number' => 'GS-CC02-MB',
        'issued_on' => today()->subDays(5)->toDateString(),
        'amount' => 5_000,
        'reason' => 'Korrigiert',
    ], null, $admin);
    expect($multiBefore->fresh(['installments', 'creditNotes'])->openAmount())->toBe(35_000)
        ->and(app(ReadStartOfDay::class)($admin)['kpis']['open'])->toBe(35_000)
        ->and(CashFlowForecast::build()['overdue'])->toBe(35_000);

    // Delete remaining 50 € credit => 400 € open, 401 € rejected, 400 € bookable
    app(DeleteImportedCreditNote::class)($cnMB->fresh(), $admin);
    expect($multiBefore->fresh(['installments', 'creditNotes'])->openAmount())->toBe(40_000)
        ->and(app(ReadStartOfDay::class)($admin)['kpis']['open'])->toBe(40_000)
        ->and(CashFlowForecast::build()['overdue'])->toBe(40_000);
    expect(fn () => app(RecordInvoicePayment::class)($multiBefore->fresh(), SettledVia::Transfer, today()->toDateString(), 'CC02-MB-OVER', $admin, amount: 40_100))
        ->toThrow(ValidationException::class);
    app(RecordInvoicePayment::class)($multiBefore->fresh(), SettledVia::Transfer, today()->toDateString(), 'CC02-MB-REST', $admin, amount: 40_000);
    expect($multiBefore->fresh(['installments', 'creditNotes'])->openAmount())->toBe(0)
        ->and($multiBefore->fresh(['installments', 'creditNotes'])->isPaid())->toBeTrue();

    // 2) Multi-row, AFTER full payment: reduce then delete
    $multiAfter = app(ImportInvoice::class)([
        'number' => 'IMP-CC02-MA',
        'issued_on' => today()->subDays(45)->toDateString(),
        'due_on' => $overdueDate,
        'total' => 50_000,
        'payments' => [
            ['amount' => 20_000, 'paid_on' => today()->subDays(40)->toDateString(), 'method' => 'transfer'],
        ],
        'tax_lines' => [['rate' => 1900, 'net' => 42_017, 'vat' => 7_983]],
    ], $contact, $project, null, $admin);

    app(UndoInstallmentPayment::class)($multiAfter->installments()->orderBy('sort_order')->first(), $admin);
    $cnMA = app(ImportCreditNote::class)($multiAfter->fresh(), [
        'number' => 'GS-CC02-MA',
        'issued_on' => today()->subDays(5)->toDateString(),
        'amount' => 15_000,
        'reason' => 'Nachlass',
    ], null, $admin);
    app(RecordInvoicePayment::class)($multiAfter->fresh(), SettledVia::Transfer, today()->toDateString(), 'CC02-MA-FULL', $admin, amount: 35_000);
    expect($multiAfter->fresh(['installments', 'creditNotes'])->isPaid())->toBeTrue();

    app(UpdateImportedCreditNote::class)($cnMA->fresh(), [
        'number' => 'GS-CC02-MA',
        'issued_on' => today()->subDays(5)->toDateString(),
        'amount' => 5_000,
        'reason' => 'Korrigiert',
    ], null, $admin);
    expect($multiAfter->fresh(['installments', 'creditNotes'])->openAmount())->toBe(10_000)
        ->and($multiAfter->fresh(['installments', 'creditNotes'])->isPaid())->toBeFalse()
        ->and(CashFlowForecast::build()['overdue'])->toBe(10_000);

    app(DeleteImportedCreditNote::class)($cnMA->fresh(), $admin);
    expect($multiAfter->fresh(['installments', 'creditNotes'])->openAmount())->toBe(15_000)
        ->and(CashFlowForecast::build()['overdue'])->toBe(15_000);
    app(RecordInvoicePayment::class)($multiAfter->fresh(), SettledVia::Transfer, today()->toDateString(), 'CC02-MA-REST', $admin, amount: 15_000);
    expect($multiAfter->fresh(['installments', 'creditNotes'])->openAmount())->toBe(0)
        ->and($multiAfter->fresh(['installments', 'creditNotes'])->isPaid())->toBeTrue();

    // 3) Single-row, BEFORE full payment: reduce then delete
    $singleBefore = app(ImportInvoice::class)([
        'number' => 'IMP-CC02-SB',
        'issued_on' => today()->subDays(45)->toDateString(),
        'due_on' => $overdueDate,
        'total' => 50_000,
        'tax_lines' => [['rate' => 1900, 'net' => 42_017, 'vat' => 7_983]],
    ], $contact, $project, null, $admin);

    $cnSB = app(ImportCreditNote::class)($singleBefore->fresh(), [
        'number' => 'GS-CC02-SB',
        'issued_on' => today()->subDays(5)->toDateString(),
        'amount' => 15_000,
        'reason' => 'Nachlass',
    ], null, $admin);
    app(RecordInvoicePayment::class)($singleBefore->fresh(), SettledVia::Transfer, today()->toDateString(), 'CC02-SB-1', $admin, amount: 10_000);
    expect($singleBefore->fresh(['installments', 'creditNotes'])->openAmount())->toBe(25_000);

    app(UpdateImportedCreditNote::class)($cnSB->fresh(), [
        'number' => 'GS-CC02-SB',
        'issued_on' => today()->subDays(5)->toDateString(),
        'amount' => 5_000,
        'reason' => 'Korrigiert',
    ], null, $admin);
    expect($singleBefore->fresh(['installments', 'creditNotes'])->openAmount())->toBe(35_000)
        ->and(CashFlowForecast::build()['overdue'])->toBe(35_000);

    app(DeleteImportedCreditNote::class)($cnSB->fresh(), $admin);
    expect($singleBefore->fresh(['installments', 'creditNotes'])->openAmount())->toBe(40_000)
        ->and(CashFlowForecast::build()['overdue'])->toBe(40_000);
    app(RecordInvoicePayment::class)($singleBefore->fresh(), SettledVia::Transfer, today()->toDateString(), 'CC02-SB-REST', $admin, amount: 40_000);
    expect($singleBefore->fresh(['installments', 'creditNotes'])->openAmount())->toBe(0)
        ->and($singleBefore->fresh(['installments', 'creditNotes'])->isPaid())->toBeTrue();

    // 4) Single-row, AFTER full payment: reduce then delete
    $singleAfter = app(ImportInvoice::class)([
        'number' => 'IMP-CC02-SA',
        'issued_on' => today()->subDays(45)->toDateString(),
        'due_on' => $overdueDate,
        'total' => 50_000,
        'tax_lines' => [['rate' => 1900, 'net' => 42_017, 'vat' => 7_983]],
    ], $contact, $project, null, $admin);

    $cnSA = app(ImportCreditNote::class)($singleAfter->fresh(), [
        'number' => 'GS-CC02-SA',
        'issued_on' => today()->subDays(5)->toDateString(),
        'amount' => 15_000,
        'reason' => 'Nachlass',
    ], null, $admin);
    app(RecordInvoicePayment::class)($singleAfter->fresh(), SettledVia::Transfer, today()->toDateString(), 'CC02-SA-FULL', $admin, amount: 35_000);
    expect($singleAfter->fresh(['installments', 'creditNotes'])->isPaid())->toBeTrue();

    app(UpdateImportedCreditNote::class)($cnSA->fresh(), [
        'number' => 'GS-CC02-SA',
        'issued_on' => today()->subDays(5)->toDateString(),
        'amount' => 5_000,
        'reason' => 'Korrigiert',
    ], null, $admin);
    expect($singleAfter->fresh(['installments', 'creditNotes'])->openAmount())->toBe(10_000)
        ->and($singleAfter->fresh(['installments', 'creditNotes'])->isPaid())->toBeFalse()
        ->and(CashFlowForecast::build()['overdue'])->toBe(10_000);

    app(DeleteImportedCreditNote::class)($cnSA->fresh(), $admin);
    expect($singleAfter->fresh(['installments', 'creditNotes'])->openAmount())->toBe(15_000)
        ->and(CashFlowForecast::build()['overdue'])->toBe(15_000);
    app(RecordInvoicePayment::class)($singleAfter->fresh(), SettledVia::Transfer, today()->toDateString(), 'CC02-SA-REST', $admin, amount: 15_000);
    expect($singleAfter->fresh(['installments', 'creditNotes'])->openAmount())->toBe(0)
        ->and($singleAfter->fresh(['installments', 'creditNotes'])->isPaid())->toBeTrue();
});

it('DD-01 (F1 superseded by Auftragsstorno): settles open partial rates cleanly with 0 open remainder and exact GoBD balance for credit and keep', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $project = bookedContactProject();
    $contact = $project->primaryContact();
    $contact->update(['email' => 'dd01.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $project->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);

    // Plan with Paid Rate 1 (500 €) and open Partial Rate 2 (500 € billed, 200 € paid, 300 € open)
    $plan = app(CreatePaymentPlan::class)($project, 100_000, [
        today()->subDays(30)->toDateString(),
        today()->subDays(10)->toDateString(),
    ]);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();
    $rates[0]->update(['amount' => 50_000]);
    $rates[1]->update(['amount' => 50_000]);

    $inv1 = app(IssueInvoice::class)($rates[0], $admin);
    $inv2 = app(IssueInvoice::class)($rates[1], $admin);
    app(MarkInstallmentPaid::class)($rates[0]->fresh(), SettledVia::Transfer, today()->subDays(25)->toDateString(), 'DD01-1', $admin);
    app(MarkInstallmentPaid::class)($rates[1]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'DD01-2', $admin, amount: 20_000);

    $planData = PaymentPlanData::fromModel($plan->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']));
    expect($planData->installments[0]->settleCreditable)->toBe(50_000)
        ->and($planData->installments[1]->status)->toBe('partial')
        ->and($planData->installments[1]->settleCreditable)->toBe(20_000);

    // HTTP POST with credit on Rate 1 (500 €) + open Partial Rate 2 (200 € refund -> 500 € GS cancelling 300 € unpaid + 200 € refund) leaves 0 € open everywhere
    $this->actingAs($admin, 'staff')
        ->post("/zahlungsplaene/{$plan->public_id}/abwickeln", [
            'decisions' => [
                $rates[0]->public_id => ['action' => 'credit', 'amount' => 50_000],
                $rates[1]->public_id => ['action' => 'credit', 'amount' => 20_000],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($plan->fresh()->settled_at)->not->toBeNull()
        ->and($inv1->fresh(['installments', 'creditNotes'])->creditedAmount())->toBe(50_000)
        ->and($inv2->fresh(['installments', 'creditNotes'])->creditedAmount())->toBe(50_000)
        ->and($inv2->fresh(['installments', 'creditNotes'])->refundedAmount())->toBe(20_000)
        ->and($inv2->fresh(['installments', 'creditNotes'])->openAmount())->toBe(0);
});

it('DD-02 (F2): derives settleCreditable from IssueCreditNote across single/mixed VAT, prior credits, and combo credited_item_ids, and accepts the exact prefill', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => StaffRole::Admin]);

    $makeProject = function (string $tag, bool $mixedVat = false) {
        $project = bookedContactProject();
        $project->primaryContact()->update(['email' => "{$tag}.".uniqid().'@example.test']);
        $quote = Quote::factory()->create([
            'case_id' => $project->id,
            'status' => $mixedVat ? QuoteStatus::Draft : QuoteStatus::Accepted,
            'accepted_at' => $mixedVat ? null : now(),
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
        ]);

        if ($mixedVat) {
            $quote->items()->create(['title' => 'Fotografie 19 %', 'quantity' => 1, 'unit_price' => 8_403, 'vat_rate' => 1900, 'sort_order' => 0]);
            $quote->items()->create(['title' => 'Buch 7 %', 'quantity' => 1, 'unit_price' => 9_346, 'vat_rate' => 700, 'sort_order' => 1]);
            $quote->recalculateTotal();
            $quote->refresh()->snapshotVat();
            $quote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();
        }

        return $project;
    };

    // Case A: legacy credited (single VAT): 200 € billed, 150 € paid, 50 € existing GS -> settleCreditable = 100 € -> exact prefill succeeds
    $projA = $makeProject('dd02a');
    $planA = app(CreatePaymentPlan::class)($projA, 20_000, [today()->subDays(10)->toDateString()]);
    $rateA = $planA->installments()->sole();
    $invA = app(IssueInvoice::class)($rateA, $admin);
    app(MarkInstallmentPaid::class)($rateA->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'DD02-A', $admin, amount: 15_000);
    CreditNote::create([
        'invoice_id' => $invA->id,
        'number' => 'GS-DD02-A',
        'issued_at' => now(),
        'amount' => 5_000,
        'reason' => 'Nachlass',
        'tax_lines' => [['rate' => 1900, 'net' => 4_202, 'vat' => 798]],
    ]);

    $dataA = PaymentPlanData::fromModel($planA->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']))->installments[0];
    expect($dataA->status)->toBe('credited')
        ->and($dataA->settleCreditable)->toBe(10_000);

    $this->actingAs($admin, 'staff')
        ->post("/zahlungsplaene/{$planA->public_id}/abwickeln", [
            'decisions' => [$rateA->public_id => ['action' => 'credit', 'amount' => $dataA->settleCreditable]],
        ])
        ->assertRedirect();

    $invAFresh = $invA->fresh(['installments', 'creditNotes']);
    expect($planA->fresh()->settled_at)->not->toBeNull()
        ->and($invAFresh->openAmount())->toBe(0)
        ->and($invAFresh->amount() - $invAFresh->creditedAmount())->toBe(5_000);

    // Case B: legacy credited (single VAT): 200 € billed, 100 € paid, 100 € existing GS -> settleCreditable = 0
    $projB = $makeProject('dd02b');
    $planB = app(CreatePaymentPlan::class)($projB, 20_000, [today()->subDays(10)->toDateString()]);
    $rateB = $planB->installments()->sole();
    $invB = app(IssueInvoice::class)($rateB, $admin);
    app(MarkInstallmentPaid::class)($rateB->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'DD02-B', $admin, amount: 10_000);
    CreditNote::create([
        'invoice_id' => $invB->id,
        'number' => 'GS-DD02-B',
        'issued_at' => now(),
        'amount' => 10_000,
        'reason' => 'Erlass',
        'tax_lines' => [['rate' => 1900, 'net' => 8_403, 'vat' => 1_597]],
    ]);

    $dataB = PaymentPlanData::fromModel($planB->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']))->installments[0];
    expect($dataB->status)->toBe('credited')
        ->and($dataB->settleCreditable)->toBe(0);

    // Case C: credited (mixed VAT): 200 € billed, 150 € paid, 50 € prior unallocated GS -> settleCreditable = 0 (mixed-VAT unallocated lock)
    $projC = $makeProject('dd02c', mixedVat: true);
    $planC = app(CreatePaymentPlan::class)($projC, 20_000, [today()->subDays(10)->toDateString()]);
    $rateC = $planC->installments()->sole();
    $invC = app(IssueInvoice::class)($rateC, $admin);
    app(MarkInstallmentPaid::class)($rateC->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'DD02-C', $admin, amount: 15_000);
    CreditNote::create([
        'invoice_id' => $invC->id,
        'number' => 'GS-DD02-C',
        'issued_at' => now(),
        'amount' => 5_000,
        'reason' => 'Vorab-Nachlass',
        'tax_lines' => [['rate' => 1900, 'net' => 2_101, 'vat' => 399], ['rate' => 700, 'net' => 2_336, 'vat' => 164]],
    ]);

    $dataC = PaymentPlanData::fromModel($planC->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']))->installments[0];
    expect($dataC->status)->toBe('credited')
        ->and($dataC->settleCreditable)->toBe(10_000);

    $this->actingAs($admin, 'staff')
        ->post("/zahlungsplaene/{$planC->public_id}/abwickeln", [
            'decisions' => [$rateC->public_id => ['action' => 'credit', 'amount' => $dataC->settleCreditable]],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    // Case D: paid (single VAT): 200 € paid, 50 € prior GS -> settleCreditable = 150 € -> exact prefill succeeds
    $projD = $makeProject('dd02d');
    $planD = app(CreatePaymentPlan::class)($projD, 20_000, [today()->subDays(10)->toDateString()]);
    $rateD = $planD->installments()->sole();
    $invD = app(IssueInvoice::class)($rateD, $admin);
    app(MarkInstallmentPaid::class)($rateD->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'DD02-D', $admin);
    app(IssueCreditNote::class)($invD->fresh(), 5_000, 'Teilnachlass', $admin);

    $dataD = PaymentPlanData::fromModel($planD->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']))->installments[0];
    expect($dataD->status)->toBe('paid')
        ->and($dataD->settleCreditable)->toBe(15_000);

    app(SettlePaymentPlan::class)($planD->fresh(), [$rateD->public_id => ['action' => 'credit', 'amount' => $dataD->settleCreditable]], $admin);
    expect($invD->fresh(['installments', 'creditNotes'])->creditedAmount())->toBe(20_000)
        ->and($invD->fresh(['installments', 'creditNotes'])->openAmount())->toBe(0);

    // Case E: paid (mixed VAT): 200 € paid, 50 € prior unallocated GS with provable tax_lines -> settleCreditable = 150 € -> exact prefill succeeds
    $projE = $makeProject('dd02e', mixedVat: true);
    $planE = app(CreatePaymentPlan::class)($projE, 20_000, [today()->subDays(10)->toDateString()]);
    $rateE = $planE->installments()->sole();
    $invE = app(IssueInvoice::class)($rateE, $admin);
    app(MarkInstallmentPaid::class)($rateE->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'DD02-E', $admin);
    CreditNote::create([
        'invoice_id' => $invE->id,
        'number' => 'GS-DD02-E',
        'issued_at' => now(),
        'amount' => 5_000,
        'reason' => 'Vorab-Nachlass',
        'tax_lines' => [['rate' => 1900, 'net' => 2_101, 'vat' => 399], ['rate' => 700, 'net' => 2_336, 'vat' => 164]],
    ]);

    $dataE = PaymentPlanData::fromModel($planE->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']))->installments[0];
    expect($dataE->status)->toBe('paid')
        ->and($dataE->settleCreditable)->toBe(15_000);

    app(SettlePaymentPlan::class)($planE->fresh(), [$rateE->public_id => ['action' => 'credit', 'amount' => $dataE->settleCreditable]], $admin);
    expect($invE->fresh(['installments', 'creditNotes'])->creditedAmount())->toBe(20_000)
        ->and($invE->fresh(['installments', 'creditNotes'])->openAmount())->toBe(0);

    // Case F: Combo invoice with credited_item_ids: Rate 1 (200 € paid, position-credited) -> 0; Rate 2 (300 € paid) -> 300 € -> exact prefill succeeds
    $projF = $makeProject('dd02f');
    $planF = app(CreatePaymentPlan::class)($projF, 50_000, [
        today()->subDays(20)->toDateString(),
        today()->subDays(10)->toDateString(),
    ]);
    $ratesF = $planF->installments()->orderBy('sort_order')->get()->values();
    $ratesF[0]->update(['amount' => 20_000]);
    $ratesF[1]->update(['amount' => 30_000]);
    $invF = app(IssueInvoice::class)([$ratesF[0], $ratesF[1]], $admin);
    app(MarkInstallmentPaid::class)($ratesF[0]->fresh(), SettledVia::Transfer, today()->subDays(15)->toDateString(), 'DD02-F1', $admin);
    app(MarkInstallmentPaid::class)($ratesF[1]->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'DD02-F2', $admin);

    $itemF1 = $invF->items()->where('payment_installment_id', $ratesF[0]->id)->sole();
    app(IssueCreditNote::class)($invF->fresh(), null, 'Rate 1 erstattet', $admin, itemIds: [$itemF1->id]);

    $planDataF = PaymentPlanData::fromModel($planF->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']));
    expect($planDataF->installments[0]->settleCreditable)->toBe(0)
        ->and($planDataF->installments[1]->settleCreditable)->toBe(30_000);

    app(SettlePaymentPlan::class)($planF->fresh(), [
        $ratesF[1]->public_id => ['action' => 'credit', 'amount' => $planDataF->installments[1]->settleCreditable],
    ], $admin);
    expect($invF->fresh(['installments', 'creditNotes'])->creditedAmount())->toBe(50_000)
        ->and($invF->fresh(['installments', 'creditNotes'])->openAmount())->toBe(0);

    // Case G: Combo invoice where unpaid Rate 2 (200 €) was credited leaving paid Rate 1 (200 €) with 0 invoiceRemaining -> both 0
    $projG = $makeProject('dd02g');
    $planG = app(CreatePaymentPlan::class)($projG, 40_000, [
        today()->subDays(20)->toDateString(),
        today()->addDays(10)->toDateString(),
    ]);
    $ratesG = $planG->installments()->orderBy('sort_order')->get()->values();
    $ratesG[0]->update(['amount' => 20_000]);
    $ratesG[1]->update(['amount' => 20_000]);
    $invG = app(IssueInvoice::class)([$ratesG[0], $ratesG[1]], $admin);
    app(MarkInstallmentPaid::class)($ratesG[0]->fresh(), SettledVia::Transfer, today()->subDays(15)->toDateString(), 'DD02-G1', $admin);
    $itemG2 = $invG->items()->where('payment_installment_id', $ratesG[1]->id)->sole();
    app(IssueCreditNote::class)($invG->fresh(), null, 'Rate 2 erlassen', $admin, itemIds: [$itemG2->id]);

    $planDataG = PaymentPlanData::fromModel($planG->fresh(['installments.invoice.items', 'installments.invoice.creditNotes', 'installments.invoice.installments']));
    expect($planDataG->installments[0]->settleCreditable)->toBe(0)
        ->and($planDataG->installments[1]->status)->toBe('credited')
        ->and($planDataG->installments[1]->settleCreditable)->toBe(0);
});

it('DD-03 (Greta PO): blocks credit notes on invoices with open partially-paid plan rates across UI, preview, API/MCP, and combo exception 1 before document or Stripe refund while keeping paid/unpaid rates unchanged', function () {
    Notification::fake();
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $plain = bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create(['user_id' => $admin->id]));

    // 1) Single-VAT open partial plan rate (500 € billed, 200 € paid -> 300 € open)
    $project1 = bookedContactProject();
    $project1->primaryContact()->update(['email' => 'dd03-1.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $project1->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $plan1 = app(CreatePaymentPlan::class)($project1, 50_000, [today()->subDays(10)->toDateString()]);
    $rate1 = $plan1->installments()->sole();
    $inv1 = app(IssueInvoice::class)($rate1, $admin);
    app(MarkInstallmentPaid::class)($rate1->fresh(), SettledVia::Transfer, today()->subDays(5)->toDateString(), 'DD03-1', $admin, amount: 20_000);

    // UI builder shows explicit blocked message
    $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$inv1->public_id}/gutschrift/neu")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('ownCreditBlockedMessage', fn ($msg) => is_string($msg) && str_contains($msg, 'nicht möglich')));

    // UI preview -> 422
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$inv1->public_id}/gutschrift/vorschau", [
            'amount' => 20_000,
            'reason' => 'Nachlass',
        ])
        ->assertUnprocessable();

    // UI submit -> 422, no CreditNote
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$inv1->public_id}/gutschrift", [
            'amount' => 20_000,
            'reason' => 'Nachlass',
        ])
        ->assertUnprocessable();

    // REST API / MCP endpoint (scalar pure discount AND without_stripe_refund) -> 422, no CreditNote
    useSurface(Surface::API);
    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'dd03-api-scalar')
        ->postJson("/api/invoices/{$inv1->public_id}/credit-notes", [
            'amount' => 20_000,
            'reason' => 'Nachlass',
        ])
        ->assertUnprocessable();

    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'dd03-api-skip')
        ->postJson("/api/invoices/{$inv1->public_id}/credit-notes", [
            'amount' => 20_000,
            'reason' => 'Nachlass',
            'without_stripe_refund' => true,
        ])
        ->assertUnprocessable();

    expect(CreditNote::query()->where('invoice_id', $inv1->id)->count())->toBe(0);

    // 2) Exception 1 (Kombi-Rechnung, 1 VAT: Rate 1 = 500 € with 200 € partial Stripe payment, Rate 2 = 200 € unpaid; pos 2 <= 200 € paid)
    useSurface(Surface::ADMIN);
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_dd03',
    ]);
    $fakeStripe = new FakeStripeHttpClient([]);
    ApiRequestor::setHttpClient($fakeStripe);

    try {
        $project2 = bookedContactProject();
        $project2->primaryContact()->update(['email' => 'dd03-2.'.uniqid().'@example.test']);
        Quote::factory()->create([
            'case_id' => $project2->id,
            'status' => QuoteStatus::Accepted,
            'accepted_at' => now(),
            'vat_mode' => 'standard',
            'vat_rate' => 1900,
        ]);
        $plan2 = app(CreatePaymentPlan::class)($project2, 70_000, [
            today()->subDays(20)->toDateString(),
            today()->addDays(10)->toDateString(),
        ]);
        $rates2 = $plan2->installments()->orderBy('sort_order')->get()->values();
        $rates2[0]->update(['amount' => 50_000]);
        $rates2[1]->update(['amount' => 20_000]);
        $inv2 = app(IssueInvoice::class)([$rates2[0], $rates2[1]], $admin);

        // Partial 200 € payment backed by Stripe settlement on Rate 1 (500 €) -> 300 € open on Rate 1 + 200 € open on Rate 2
        $rates2[0]->update([
            'status' => PaymentInstallmentStatus::Partial,
            'settled_via' => SettledVia::Stripe,
            'paid_on' => today()->subDays(5)->toDateString(),
            'paid_amount' => 20_000,
            'payment_reference' => 'pi_dd03_partial',
        ]);
        StripeCheckoutSettlement::create([
            'session_id' => 'cs_test_dd03_partial',
            'payment_installment_id' => $rates2[0]->id,
            'payment_intent_id' => 'pi_dd03_partial',
            'amount' => 20_000,
            'applied' => true,
        ]);

        // UI form blocked
        $this->actingAs($admin, 'staff')
            ->get("/rechnungen/{$inv2->public_id}/gutschrift/neu")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('ownCreditBlockedMessage', fn ($msg) => is_string($msg) && str_contains($msg, 'nicht möglich')));

        // UI submit selecting whole position 2 (200 € <= 200 € paid) with Stripe refund -> 422, 0 Stripe requests, 0 credit notes
        $this->actingAs($admin, 'staff')
            ->postJson("/rechnungen/{$inv2->public_id}/gutschrift", [
                'positions' => [2],
                'amount' => 20_000,
                'reason' => 'Position 2 entfällt',
            ])
            ->assertUnprocessable();

        // UI submit selecting whole position 2 WITHOUT Stripe refund -> also 422
        $this->actingAs($admin, 'staff')
            ->postJson("/rechnungen/{$inv2->public_id}/gutschrift", [
                'positions' => [2],
                'amount' => 20_000,
                'reason' => 'Position 2 entfällt',
                'without_stripe_refund' => true,
            ])
            ->assertUnprocessable();

        // REST API selecting position 2 -> 422
        useSurface(Surface::API);
        $this->withHeader('Authorization', "Bearer {$plain}")
            ->withHeader('Idempotency-Key', 'dd03-api-pos2')
            ->postJson("/api/invoices/{$inv2->public_id}/credit-notes", [
                'positions' => [2],
                'reason' => 'Position 2 entfällt',
            ])
            ->assertUnprocessable();

        expect($fakeStripe->requests)->toHaveCount(0)
            ->and(CreditNote::query()->where('invoice_id', $inv2->id)->count())->toBe(0)
            ->and($inv2->fresh(['installments', 'creditNotes'])->openAmount())->toBe(50_000);
    } finally {
        ApiRequestor::setHttpClient(null);
    }

    // 3) Control: fully paid Rate 1 (200 €) + unpaid Rate 2 (300 €) remains unaffected (201)
    useSurface(Surface::ADMIN);
    $project3 = bookedContactProject();
    $project3->primaryContact()->update(['email' => 'dd03-3.'.uniqid().'@example.test']);
    Quote::factory()->create([
        'case_id' => $project3->id,
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
    ]);
    $plan3 = app(CreatePaymentPlan::class)($project3, 50_000, [
        today()->subDays(20)->toDateString(),
        today()->addDays(10)->toDateString(),
    ]);
    $rates3 = $plan3->installments()->orderBy('sort_order')->get()->values();
    $rates3[0]->update(['amount' => 20_000]);
    $rates3[1]->update(['amount' => 30_000]);
    $inv3 = app(IssueInvoice::class)([$rates3[0], $rates3[1]], $admin);
    app(MarkInstallmentPaid::class)($rates3[0]->fresh(), SettledVia::Transfer, today()->subDays(15)->toDateString(), 'DD03-3', $admin);

    $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$inv3->public_id}/gutschrift/neu")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('ownCreditBlockedMessage', null));

    useSurface(Surface::API);
    $this->withHeader('Authorization', "Bearer {$plain}")
        ->withHeader('Idempotency-Key', 'dd03-api-paid-ok')
        ->postJson("/api/invoices/{$inv3->public_id}/credit-notes", [
            'positions' => [1],
            'reason' => 'Rate 1 erstattet',
        ])
        ->assertCreated();
});

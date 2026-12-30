<?php

use App\Automation\Actions\DraftPaymentReminders;
use App\Automation\Actions\SendFirstPaymentReminder;
use App\Automation\Enums\AutomationCondition;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Notifications\PaymentReminderMail;
use App\Automation\Support\AutomationConditions;
use App\Automation\Support\WorkflowPlaceholders;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Support\DocumentMergeData;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RecordInvoicePayment;
use App\Payments\Actions\SettlePaymentPlan;
use App\Payments\Data\InvoiceRowData;
use App\Payments\Data\PortalPaymentPlanData;
use App\Payments\Enums\SettledVia;
use App\Payments\Jobs\RenderCreditNoteJob;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Notifications\PaymentReminder;
use App\Payments\Support\InvoiceMergeData;
use App\Portal\Screens\ReadClientNextStep;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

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

    // Partial payment 100 € + 50 € credit note -> 50 € open
    app(MarkInstallmentPaid::class)(
        $rate->fresh(),
        SettledVia::Transfer,
        today()->subDays(3)->toDateString(),
        'BANK-WF-1',
        $admin,
        amount: 10_000,
    );
    app(IssueCreditNote::class)($invoice->fresh(), 5_000, 'Nachlass', $admin);

    [$filled] = app(WorkflowPlaceholders::class)->fill('Offen: {Betrag}', $project->fresh(), $contact);
    $portalPlan = PortalPaymentPlanData::forCase($project->fresh());

    expect($filled)->toBe('Offen: '.DocumentMergeData::money(5_000))
        ->and($portalPlan->openTotal)->toBe(5_000)
        ->and(app(AutomationConditions::class)->holds(AutomationCondition::PaymentOpen, $project->fresh()))->toBeTrue();

    // Another 50 € credit note -> 0 € open: payment_open becomes false and workflow has no owed rate
    app(IssueCreditNote::class)($invoice->fresh(), 5_000, 'Rest erlassen', $admin);

    expect(app(AutomationConditions::class)->holds(AutomationCondition::PaymentOpen, $project->fresh()))->toBeFalse()
        ->and($project->fresh()->paymentPlan->owedRate())->toBeNull()
        ->and(PortalPaymentPlanData::forCase($project->fresh())->openTotal)->toBe(0);
});

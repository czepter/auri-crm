<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Actions\DeliverWorkflowEvent;
use App\Automation\Actions\DraftPaymentReminders;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Notifications\AutomationReminder;
use App\Automation\Notifications\PaymentReminderMail;
use App\Automation\Support\WorkflowTemplates;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Enums\WorkflowEventType;
use App\Models\StudioSettings;
use App\Models\WorkflowEvent;
use App\Notifications\Models\InAppNotification;
use App\Notifications\NotificationService;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreateInstallmentCheckoutSession;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\ReadPaymentColumn;
use App\Payments\Data\InvoiceRowData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Jobs\ProcessStripeWebhookEvent;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\StripeCheckoutSession;
use App\Payments\Models\StripeCheckoutSettlement;
use App\Payments\Notifications\PaymentReminder;
use App\Payments\Notifications\PaymentThankYouMail;
use App\Payments\Notifications\Studio\StripePaymentConflict;
use App\Payments\Screens\ReadInvoiceReminders;
use App\Portal\Notifications\ClientAccessLink;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('documents');
    Bus::fake([RenderInvoiceJob::class]);
    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update([
        'tax_number' => '22/123/45678',
        'timezone' => 'Europe/Berlin',
        'mail_clients_enabled' => true,
        'payments_reminders_enabled' => true,
        'portal_maintenance_enabled' => false,
        'portal_payment_status_enabled' => true,
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_publishable_key' => 'pk_test_816',
        'payments_stripe_test_secret_key' => 'sk_test_816',
    ]);
    StudioSettings::forgetCurrent();
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

/**
 * @param  list<int>  $amounts
 * @return array{0: ClientCase, 1: Contact, 2: Invoice, 3: list<PaymentInstallment>}
 */
function setup816Invoice(array $amounts = [39_000], int $dueDaysOffset = -3): array
{
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    $contact = $project->primaryContact();
    $contact->update(['email' => 'lena.'.uniqid().'@example.test', 'phone' => '+49 170 1234567']);
    Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Accepted, 'accepted_at' => now()]);

    $dates = array_map(
        fn (int $index) => today()->addDays($dueDaysOffset + $index)->toDateString(),
        array_keys($amounts),
    );
    $plan = app(CreatePaymentPlan::class)($project, array_sum($amounts), $dates);
    $rates = $plan->installments()->orderBy('sort_order')->get()->values();

    foreach ($amounts as $index => $amount) {
        $rates[$index]->update(['amount' => $amount]);
    }

    $positions = $rates->map(fn (PaymentInstallment $rate) => [
        'title' => 'Rate',
        'quantity' => 1,
        'unit_price' => (int) $rate->amount,
        'installment' => $rate->fresh(),
    ])->all();

    $issuedOn = min(today()->subDays(14)->toDateString(), $dates[0]);

    $invoice = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        $positions,
        $dates[0],
        ['issued_on' => $issuedOn],
    );
    $invoice->update(['sent_at' => now()->subDays(10)]);
    Storage::disk('documents')->put($invoice->pdf_path ?? "invoices/{$invoice->public_id}.pdf", 'pdf-bytes');

    if ($invoice->pdf_path === null) {
        $invoice->update(['pdf_path' => "invoices/{$invoice->public_id}.pdf"]);
    }

    return [
        $project->fresh(),
        $contact->fresh(),
        $invoice->fresh('installments'),
        $invoice->fresh('installments')->installments->all(),
    ];
}

function stripeSession816(string $id, string $status = 'open', string $paymentStatus = 'unpaid', int $amountTotal = 39_000, string $intent = 'pi_816'): array
{
    return [
        'status' => 200,
        'body' => [
            'id' => $id,
            'object' => 'checkout.session',
            'url' => "https://checkout.stripe.com/c/pay/{$id}",
            'status' => $status,
            'payment_status' => $paymentStatus,
            'amount_total' => $amountTotal,
            'mode' => 'payment',
            'payment_intent' => $intent,
        ],
    ];
}

function stripeWebhook816(string $type, string $sessionId, int $amountTotal, string $intent = 'pi_816_wh', string $paymentStatus = 'paid'): void
{
    $job = new ProcessStripeWebhookEvent([
        'id' => 'evt_816_'.uniqid(),
        'type' => $type,
        'data' => [
            'object' => [
                'id' => $sessionId,
                'payment_status' => $paymentStatus,
                'payment_intent' => $intent,
                'amount_total' => $amountTotal,
            ],
        ],
    ]);
    app()->call([$job, 'handle']);
}

// 816-G1: 39000, Teilzahlung 15000 -> Rest 24000, inkl. Bar und PayPal
it('816-G1: records partial payment 15000 on 39000 leaving 24000 open and supports cash and paypal', function (string $method) {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , $invoice, [$rate]] = setup816Invoice([39_000]);

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 15_000,
            'paid_on' => today()->toDateString(),
            'method' => $method,
            'expected_remaining' => 39_000,
            'send_thanks' => false,
        ])
        ->assertRedirect();

    $rate = $rate->fresh();
    expect($rate->status)->toBe(PaymentInstallmentStatus::Partial)
        ->and((int) $rate->paid_amount)->toBe(15_000)
        ->and($rate->remaining())->toBe(24_000)
        ->and($rate->settled_via?->value)->toBe($method)
        ->and($invoice->fresh('installments')->openAmount())->toBe(24_000)
        ->and($invoice->fresh('installments')->status())->toBe('overdue');
})->with(['transfer', 'cash', 'paypal']);

// 816-G2: veralteter expected_remaining oder Überzahlung -> 422, DB unverändert
it('816-G2: rejects stale expected_remaining and overpayment with 422 leaving DB unchanged', function () {
    $admin = staffMember(StaffRole::Admin);
    [, , $invoice, [$rate]] = setup816Invoice([39_000]);

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 15_000,
            'paid_on' => today()->toDateString(),
            'method' => 'transfer',
            'expected_remaining' => 24_000,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('amount');

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 39_001,
            'paid_on' => today()->toDateString(),
            'method' => 'transfer',
            'expected_remaining' => 39_000,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('amount');

    expect($rate->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and((int) $rate->fresh()->paid_amount)->toBe(0)
        ->and($rate->fresh()->settled_via)->toBeNull();
});

// 816-G3: zwei Raten 10000+20000 in einer Zahlung chronologisch & atomar verteilen
it('816-G3: distributes a single payment chronologically and atomically across two rates 10000 plus 20000', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , $invoice, [$r1, $r2]] = setup816Invoice([10_000, 20_000]);

    // Partial 15000: fills r1 (10000 -> Paid) and applies 5000 to r2 (Partial, 15000 remaining).
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 15_000,
            'paid_on' => today()->toDateString(),
            'method' => 'cash',
            'expected_remaining' => 30_000,
            'send_thanks' => false,
        ])
        ->assertRedirect();

    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $r1->fresh()->paid_amount)->toBe(10_000)
        ->and($r2->fresh()->status)->toBe(PaymentInstallmentStatus::Partial)
        ->and((int) $r2->fresh()->paid_amount)->toBe(5_000)
        ->and($r2->fresh()->remaining())->toBe(15_000);

    // Remaining 15000 completes r2 and the invoice.
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 15_000,
            'paid_on' => today()->toDateString(),
            'method' => 'paypal',
            'expected_remaining' => 15_000,
            'send_thanks' => false,
        ])
        ->assertRedirect();

    expect($r2->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $r2->fresh()->paid_amount)->toBe(20_000)
        ->and($invoice->fresh('installments')->isPaid())->toBeTrue();
});

// 816-G4: manuell gebucht plus Stripe-Webhook -> kein doppeltes paid_amount, Konflikt gemeldet; kein Mix mit Stripe
it('816-G4: preserves AURIC-810 conflict reporting when Stripe webhook arrives after manual cash/paypal payment and blocks manual payment after Stripe', function () {
    Exceptions::fake();
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , $invoice, [$rate]] = setup816Invoice([39_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([stripeSession816('cs_816_g4', 'open', 'unpaid', 39_000)]));
    app(CreateInstallmentCheckoutSession::class)($rate->fresh(), 'https://p.test/ok', 'https://p.test/cancel');

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        stripeSession816('cs_816_g4', 'open', 'unpaid', 39_000),
        stripeSession816('cs_816_g4', 'expired', 'unpaid', 39_000),
    ]));

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 39_000,
            'paid_on' => today()->toDateString(),
            'method' => 'paypal',
            'expected_remaining' => 39_000,
        ])
        ->assertRedirect();

    stripeWebhook816('checkout.session.completed', 'cs_816_g4', 39_000, 'pi_816_g4_conflict');

    $settlement = StripeCheckoutSettlement::query()->where('session_id', 'cs_816_g4')->sole();
    expect($settlement->applied)->toBeFalse()
        ->and((int) $rate->fresh()->paid_amount)->toBe(39_000)
        ->and($rate->fresh()->settled_via?->value)->toBe('paypal')
        ->and(InAppNotification::query()->where('type', StripePaymentConflict::class)->where('notifiable_id', $admin->id)->count())->toBe(1);

    // Reverse direction: Stripe-settled invoice blocks manual cash/paypal booking.
    [, , $stripeInvoice, [$stripeRate]] = setup816Invoice([39_000]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([stripeSession816('cs_816_g4_rev', 'open', 'unpaid', 39_000)]));
    app(CreateInstallmentCheckoutSession::class)($stripeRate->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    stripeWebhook816('checkout.session.completed', 'cs_816_g4_rev', 39_000, 'pi_816_g4_rev');

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$stripeInvoice->public_id}/zahlung", [
            'amount' => 10_000,
            'paid_on' => today()->toDateString(),
            'method' => 'cash',
            'expected_remaining' => 0,
        ])
        ->assertStatus(422);
});

// 816-V1: offener Posteingang-Entwurf wird atomar sent (nicht gelöscht), genau eine Mail
it('816-V1: transitions open Posteingang reminder draft atomically to sent without deleting it and sends exactly one mail', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [, $contact, $invoice, [$rate]] = setup816Invoice([39_000]);

    $draft = AutomationRun::query()->create([
        'idempotency_key' => hash('sha256', 'legacy-draft-816-v1'),
        'anchorable_type' => $rate->getMorphClass(),
        'anchorable_id' => $rate->getKey(),
        'fired_at' => now()->subDay(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Alter Entwurf',
        'body' => 'Alter Text',
        'contact_ids' => [$contact->id],
    ]);

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", [
            'subject' => 'Kleine Erinnerung zur Anzahlung',
            'message' => 'Bitte überweist die offene Rate.',
            'send_token' => 'tok-v1-1',
        ])
        ->assertOk();

    expect($draft->fresh())->not->toBeNull()
        ->and($draft->fresh()->status)->toBe(AutomationRunStatus::Sent)
        ->and($rate->fresh()->first_reminder_sent_at)->not->toBeNull()
        ->and($rate->fresh()->last_reminded_at)->not->toBeNull();

    Notification::assertSentToTimes($contact, PaymentReminderMail::class, 1);

    // Clicking send on the old Posteingang draft afterwards sends nothing.
    $this->actingAs($admin, 'staff')
        ->from('/posteingang/entwuerfe')
        ->post("/posteingang/entwuerfe/{$draft->public_id}/versenden", [
            'subject' => 'Alter Entwurf',
            'message' => 'Alter Text',
        ])
        ->assertRedirect('/posteingang/entwuerfe')
        ->assertSessionHasErrors('draft');

    Notification::assertSentToTimes($contact, PaymentReminderMail::class, 1);
});

// 816-V2: nur die nicht angehaltene offene Rate bekommt die 2. Mail, nach weiteren 7 Tagen "Anrufen" auf der Studio-Liste
it('816-V2: sends 2nd reminder after 7 days and escalates to Anrufen after 7 more days only for non-paused open rate', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [$projectA, $contactA, $invoiceA, [$rateA]] = setup816Invoice([39_000]);
    [, $contactB, $invoiceB, [$rateB]] = setup816Invoice([25_000]);

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoiceA->public_id}/erinnern", [
            'subject' => 'Erinnerung A',
            'message' => 'Text A',
        ])
        ->assertOk();

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoiceB->public_id}/erinnern", [
            'subject' => 'Erinnerung B',
            'message' => 'Text B',
        ])
        ->assertOk();

    // Pause automation for rate B only.
    $this->actingAs($admin, 'staff')
        ->patchJson("/raten/{$rateB->public_id}/erinnerung-automatik", ['paused' => true])
        ->assertOk();

    expect($rateB->fresh()->reminder_automation_paused_at)->not->toBeNull()
        ->and($rateA->fresh()->reminder_automation_paused_at)->toBeNull();

    // Day 6: too early for 2nd reminder.
    $this->travel(6)->days();
    app(DraftPaymentReminders::class)();
    Notification::assertSentToTimes($contactA, PaymentReminderMail::class, 1);
    Notification::assertSentToTimes($contactB, PaymentReminderMail::class, 1);

    // Day 7: rate A gets automatic 2nd reminder; paused rate B does NOT.
    $this->travel(1)->days();
    app(DraftPaymentReminders::class)();

    expect($rateA->fresh()->second_reminder_sent_at)->not->toBeNull()
        ->and($rateB->fresh()->second_reminder_sent_at)->toBeNull();
    Notification::assertSentToTimes($contactA, PaymentReminderMail::class, 2);
    Notification::assertSentToTimes($contactB, PaymentReminderMail::class, 1);

    // Day 13: not escalated yet.
    $this->travel(6)->days();
    app(DraftPaymentReminders::class)();
    expect($rateA->fresh()->reminder_escalated_at)->toBeNull();

    // Day 14: rate A escalates to "Anrufen" on the Studio-Liste (ReadPaymentColumn); paused rate B does NOT.
    $this->travel(1)->days();
    app(DraftPaymentReminders::class)();

    expect($rateA->fresh()->reminder_escalated_at)->not->toBeNull()
        ->and($rateB->fresh()->reminder_escalated_at)->toBeNull();

    $dunning = app(ReadPaymentColumn::class)($admin);
    $rowA = $dunning->firstWhere('projectId', $projectA->public_id);
    expect($rowA)->not->toBeNull()
        ->and($rowA->action?->label)->toBe('Anrufen')
        ->and($dunning->where('projectId', $invoiceB->case->public_id)->count())->toBe(0);
});

// 816-V3: genau eine Dankmail (Voll- & Teilzahlung mit Eingang + offenem Rest, abwählbar, keine 2. Mail aus Workflow bestaetigung, kein Mahnknoten ueberfaellig)
it('816-V3: sends exactly one thank-you mail including partial remaining amount, respects opt-out, and suppresses legacy 08-zahlungen bestaetigung and ueberfaellig nodes', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    config(['automation.workflow_auto_send' => true]);

    // Template 08-zahlungen v3 no longer contains bestaetigung or ueberfaellig.
    $template = app(WorkflowTemplates::class)->find('zahlungen');
    $nodeIds = collect($template['graph']['nodes'])->pluck('id')->all();
    expect($nodeIds)->not->toContain('bestaetigung')
        ->and($nodeIds)->not->toContain('ueberfaellig');

    // Simulate a studio with already-published legacy 08-zahlungen v2 graph waiting on payment_received!
    [$project, $contact, $invoice, [$rate]] = setup816Invoice([39_000]);
    $legacyGraph = [
        'schema_version' => 1,
        'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'installment_created', 'filters' => []], 'next' => 'bezahlt'],
            ['id' => 'bezahlt', 'type' => 'wait', 'params' => ['kind' => 'event', 'event' => 'payment_received', 'timeout' => ['amount' => 4, 'unit' => 'days']], 'on_event' => 'bestaetigung', 'on_timeout' => 'ueberfaellig'],
            ['id' => 'bestaetigung', 'type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Zahlung erhalten', 'body' => 'Alte Workflow-Dankmail', 'stop_on_reply' => false], 'next' => 'ende'],
            ['id' => 'ueberfaellig', 'type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Offene Rate', 'body' => 'Alter Workflow-Mahnknoten', 'stop_on_reply' => false], 'next' => 'ende'],
            ['id' => 'ende', 'type' => 'end', 'params' => []],
        ],
    ];
    $definition = WorkflowDefinition::create([
        'key' => 'zahlungen',
        'name' => 'Zahlungen',
        'mode' => WorkflowMode::Automatic,
        'source_template_key' => 'zahlungen',
        'source_template_version' => 2,
    ]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'graph' => $legacyGraph,
        'source_template_version' => 2,
        'validated_at' => now(),
        'published_at' => now(),
    ]);
    $run = WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $project->id,
        'status' => WorkflowRunStatus::Waiting,
        'current_node_id' => 'bezahlt',
        'wait_event' => ['event' => 'payment_received', 'since' => now()->subMinute()->utc()->toIso8601String()],
        'dedupe_key' => 'v3-legacy-run',
    ]);

    // Partial payment 15000 with send_thanks = true -> 1 thank-you mail with received (150,00 €) and open remaining (240,00 €).
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 15_000,
            'paid_on' => today()->toDateString(),
            'method' => 'transfer',
            'expected_remaining' => 39_000,
            'send_thanks' => true,
        ])
        ->assertRedirect();

    Notification::assertSentToTimes($contact, PaymentThankYouMail::class, 1);
    Notification::assertSentTo($contact, PaymentThankYouMail::class, function (PaymentThankYouMail $mail) use ($contact) {
        $html = (string) $mail->toMail($contact)->render();

        return str_contains($html, '150,00') && str_contains($html, '240,00');
    });

    // Full rest payment 24000 with send_thanks = true + delivering PaymentReceived workflow event -> still no 2nd mail from workflow bestaetigung!
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 24_000,
            'paid_on' => today()->toDateString(),
            'method' => 'transfer',
            'expected_remaining' => 24_000,
            'send_thanks' => true,
        ])
        ->assertRedirect();

    foreach (WorkflowEvent::query()->where('type', WorkflowEventType::PaymentReceived)->whereNull('dispatched_at')->get() as $event) {
        app(DeliverWorkflowEvent::class)($event);
    }

    Notification::assertSentToTimes($contact, PaymentThankYouMail::class, 2);
    Notification::assertNotSentTo($contact, AutomationReminder::class);

    // Legacy timeout Mahnknoten ueberfaellig must also send zero mails.
    $dunningRun = WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $project->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => 'ueberfaellig',
        'dedupe_key' => 'v3-legacy-dunning',
    ]);
    app(AdvanceWorkflowRun::class)($dunningRun);
    Notification::assertNotSentTo($contact, AutomationReminder::class);
});

// 816-Altbestand: alter Zähler client_reminders_sent darf allein nie die 2. Mail auslösen oder alte Entwürfe löschen
it('816-Altbestand: never triggers 2nd reminder from legacy client_reminders_sent alone, creates no new drafts, and keeps existing drafts intact', function () {
    Notification::fake();
    [, $contact, , [$rate]] = setup816Invoice([39_000], dueDaysOffset: -20);

    $rate->update([
        'overdue_notified_at' => now()->subDays(18),
        'client_reminders_sent' => 2,
        'first_reminder_sent_at' => null,
    ]);

    $existingDraft = AutomationRun::query()->create([
        'idempotency_key' => hash('sha256', 'altbestand-draft'),
        'anchorable_type' => $rate->getMorphClass(),
        'anchorable_id' => $rate->getKey(),
        'fired_at' => now()->subDays(10),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Bestehender Entwurf',
        'body' => 'Bleibt erhalten',
        'contact_ids' => [$contact->id],
    ]);

    app(DraftPaymentReminders::class)();

    Notification::assertNothingSent();
    expect($rate->fresh()->second_reminder_sent_at)->toBeNull()
        ->and($rate->fresh()->reminder_escalated_at)->toBeNull()
        ->and(AutomationRun::count())->toBe(1)
        ->and($existingDraft->fresh()->status)->toBe(AutomationRunStatus::AwaitingApproval);
});

// 816-Doppelklick & paralleler Tageslauf
it('816-Concurrency: guards against double-click on 1st reminder and repeated daily runs on 2nd reminder', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [, $contact, $invoice, [$rate]] = setup816Invoice([39_000]);

    // Double-click with same token AND second request without token.
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", [
            'subject' => 'Erinnerung',
            'message' => 'Bitte zahlen.',
            'send_token' => 'dup-token',
        ])
        ->assertOk();

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", [
            'subject' => 'Erinnerung',
            'message' => 'Bitte zahlen.',
            'send_token' => 'dup-token',
        ])
        ->assertOk();

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", [
            'subject' => 'Erinnerung',
            'message' => 'Bitte zahlen.',
        ])
        ->assertOk();

    Notification::assertSentToTimes($contact, PaymentReminderMail::class, 1);

    // Day 7: two back-to-back daily runs send only ONE 2nd reminder.
    $this->travel(7)->days();
    app(DraftPaymentReminders::class)();
    app(DraftPaymentReminders::class)();

    Notification::assertSentToTimes($contact, PaymentReminderMail::class, 2);
});

// 816-SMTP-Fehler: Rollback bei 1. und 2. Erinnerung
it('816-SMTP-Fehler: rolls back reminder markers and draft status on SMTP failure so retry succeeds', function () {
    Exceptions::fake();
    $admin = staffMember(StaffRole::Admin);
    [, $contact, $invoice, [$rate]] = setup816Invoice([39_000]);

    $draft = AutomationRun::query()->create([
        'idempotency_key' => hash('sha256', 'smtp-draft'),
        'anchorable_type' => $rate->getMorphClass(),
        'anchorable_id' => $rate->getKey(),
        'fired_at' => now()->subDay(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Entwurf',
        'body' => 'Text',
        'contact_ids' => [$contact->id],
    ]);

    $this->mock(NotificationService::class, function ($mock) {
        $mock->shouldReceive('sendNow')->andThrow(new RuntimeException('SMTP connection refused'));
    });

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", [
            'subject' => 'Erinnerung',
            'message' => 'Text',
            'send_token' => 'smtp-tok-1',
        ])
        ->assertStatus(422);

    expect($rate->fresh()->first_reminder_sent_at)->toBeNull()
        ->and($rate->fresh()->last_reminded_at)->toBeNull()
        ->and($draft->fresh()->status)->toBe(AutomationRunStatus::AwaitingApproval);

    // Now simulate SMTP failure on 2nd reminder for rate 1 while rate 2 succeeds.
    [, $contact2, , [$rate2]] = setup816Invoice([20_000]);
    $rate->update(['first_reminder_sent_at' => now()->subDays(8), 'last_reminded_at' => now()->subDays(8)]);
    $rate2->update(['first_reminder_sent_at' => now()->subDays(8), 'last_reminded_at' => now()->subDays(8)]);

    $sentTo = [];
    $this->mock(NotificationService::class, function ($mock) use ($contact, &$sentTo) {
        $mock->shouldReceive('sendNow')->andReturnUsing(function ($recipient) use ($contact, &$sentTo) {
            if ($recipient->is($contact)) {
                throw new RuntimeException('SMTP transient error');
            }
            $sentTo[] = $recipient->id;
        });
    });

    app(DraftPaymentReminders::class)();

    expect($rate->fresh()->second_reminder_sent_at)->toBeNull()
        ->and($rate2->fresh()->second_reminder_sent_at)->not->toBeNull()
        ->and($sentTo)->toBe([$contact2->id]);
});

// 816-Storno: stornierte Rechnung lehnt Erinnerung und Zahlung ab und löst keine 2. Mail / Eskalation aus
it('816-Storno: blocks manual reminder and payment and skips 2nd reminder and escalation on cancelled invoice', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , $invoice, [$rate]] = setup816Invoice([39_000]);

    $rate->update(['first_reminder_sent_at' => now()->subDays(8), 'last_reminded_at' => now()->subDays(8)]);
    app(CancelInvoice::class)($invoice->fresh(), CancellationKind::Void, 'Storno Test', $admin);

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", ['subject' => 'Erinnerung', 'message' => 'Text'])
        ->assertStatus(422);

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 39_000,
            'paid_on' => today()->toDateString(),
            'method' => 'transfer',
            'expected_remaining' => 39_000,
        ])
        ->assertStatus(422);

    app(DraftPaymentReminders::class)();
    Notification::assertNothingSent();
    expect($rate->fresh()->second_reminder_sent_at)->toBeNull()
        ->and($rate->fresh()->reminder_escalated_at)->toBeNull();
});

// 816-SEPA: laufende SEPA-Zahlung sperrt manuelle Erinnerung, manuelle Zahlung und 2. Erinnerung
it('816-SEPA: blocks manual reminder, manual payment, and automatic 2nd reminder while async SEPA Stripe payment is processing', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , $invoice, [$rate]] = setup816Invoice([39_000]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([stripeSession816('cs_816_sepa', 'open', 'unpaid', 39_000)]));
    app(CreateInstallmentCheckoutSession::class)($rate->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    stripeWebhook816('checkout.session.completed', 'cs_816_sepa', 39_000, 'pi_816_sepa', 'unpaid');

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", ['subject' => 'Erinnerung', 'message' => 'Text'])
        ->assertStatus(422);

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 39_000,
            'paid_on' => today()->toDateString(),
            'method' => 'transfer',
            'expected_remaining' => 39_000,
        ])
        ->assertStatus(422);

    $rate->update(['first_reminder_sent_at' => now()->subDays(8), 'last_reminded_at' => now()->subDays(8)]);
    app(DraftPaymentReminders::class)();
    Notification::assertNothingSent();
    expect($rate->fresh()->second_reminder_sent_at)->toBeNull();
});

// 816-DSGVO: gelöschter Kontakt -> keine Erinnerung (422), keine 2. Mail, Zahlung buchbar aber ohne Dankmail
it('816-DSGVO: refuses reminder and sends zero mails for DSGVO-erased contact while still allowing manual payment booking', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [, $contact, $invoice, [$rate]] = setup816Invoice([39_000]);

    $contact->forceFill(['dsgvo_erased_at' => now(), 'email' => null])->save();

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", ['subject' => 'Erinnerung', 'message' => 'Text'])
        ->assertStatus(422);

    expect($rate->fresh()->first_reminder_sent_at)->toBeNull();

    // Even if first_reminder_sent_at was set before erasure, 2nd reminder sends zero mails.
    $rate->update(['first_reminder_sent_at' => now()->subDays(8), 'last_reminded_at' => now()->subDays(8)]);
    app(DraftPaymentReminders::class)();
    Notification::assertNothingSent();
    expect($rate->fresh()->second_reminder_sent_at)->toBeNull();

    // Payment booking still succeeds, and send_thanks = true sends zero mails to erased contact.
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 39_000,
            'paid_on' => today()->toDateString(),
            'method' => 'transfer',
            'expected_remaining' => 39_000,
            'send_thanks' => true,
        ])
        ->assertRedirect();

    expect($rate->fresh()->status)->toBe(PaymentInstallmentStatus::Paid);
    Notification::assertNothingSentTo($contact);
    Notification::assertNotSentTo($contact, PaymentThankYouMail::class);
});

// 816-Data: InvoiceRowData & ReadInvoiceReminders expose 2-stage reminder state cleanly
it('816-Data: exposes 2-stage reminder status in InvoiceRowData and ReadInvoiceReminders without duplicate entries', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , $invoice, [$rate]] = setup816Invoice([39_000]);

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", [
            'subject' => 'Erinnerung',
            'message' => 'Bitte zahlen.',
        ])
        ->assertOk();

    $studioToday = now(StudioSettings::current()->localTimezone())->startOfDay();
    $row = InvoiceRowData::fromModel($invoice->fresh(['installments', 'creditNotes', 'contact', 'case', 'views']));
    expect($row->firstReminderSentAt)->not->toBeNull()
        ->and($row->nextReminderOn)->toBe($studioToday->copy()->addDays(7)->toDateString())
        ->and($row->escalateOn)->toBe($studioToday->copy()->addDays(14)->toDateString())
        ->and($row->reminderPausedAt)->toBeNull();

    $timeline = app(ReadInvoiceReminders::class)($invoice->fresh('installments'));
    expect(collect($timeline)->where('kind', 'reminded')->count())->toBe(1);
});

it('816-Stripe-Webhook: drafts 2nd reminder for studio approval instead of auto-sending when an open or uncheckable Stripe session exists, while rates without open session still auto-remind', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);

    // Rate A: client opened Stripe Checkout and paid on time, but webhook never arrived (session stays unresolved in DB).
    [, $contactA, $invoiceA, [$rateA]] = setup816Invoice([39_000]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([stripeSession816('cs_816_missing_wh', 'open', 'unpaid', 39_000)]));
    app(CreateInstallmentCheckoutSession::class)($rateA->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    $rateA->update(['first_reminder_sent_at' => now()->subDays(8), 'last_reminded_at' => now()->subDays(8)]);

    // Rate B: Stripe disabled with open session (uncheckable) -> must also become a draft without auto-sending.
    [, $contactB, $invoiceB, [$rateB]] = setup816Invoice([25_000]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([stripeSession816('cs_816_uncheckable', 'open', 'unpaid', 25_000)]));
    app(CreateInstallmentCheckoutSession::class)($rateB->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    $rateB->update(['first_reminder_sent_at' => now()->subDays(8), 'last_reminded_at' => now()->subDays(8)]);

    // Rate C: no Stripe session at all -> must still receive automatic 2nd reminder as in #816.
    [, $contactC, , [$rateC]] = setup816Invoice([18_000]);
    $rateC->update(['first_reminder_sent_at' => now()->subDays(8), 'last_reminded_at' => now()->subDays(8)]);

    StudioSettings::query()->first()->update(['payments_stripe_enabled' => false]);
    StudioSettings::forgetCurrent();

    // Two daily runs must be idempotent: zero auto-mails for A & B, one draft each, automatic 2nd mail for C.
    app(DraftPaymentReminders::class)();
    app(DraftPaymentReminders::class)();

    Notification::assertNotSentTo($contactA, PaymentReminderMail::class);
    Notification::assertNotSentTo($contactB, PaymentReminderMail::class);
    Notification::assertSentToTimes($contactC, PaymentReminderMail::class, 1);

    expect($rateA->fresh()->second_reminder_sent_at)->toBeNull()
        ->and($rateA->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and($rateB->fresh()->second_reminder_sent_at)->toBeNull()
        ->and($rateC->fresh()->second_reminder_sent_at)->not->toBeNull();

    $draftA = AutomationRun::query()
        ->whereMorphedTo('anchorable', $rateA)
        ->where('status', AutomationRunStatus::AwaitingApproval)
        ->sole();
    $draftB = AutomationRun::query()
        ->whereMorphedTo('anchorable', $rateB)
        ->where('status', AutomationRunStatus::AwaitingApproval)
        ->sole();

    expect(AutomationRun::awaitingFor($admin)->pluck('id')->all())
        ->toContain($draftA->id, $draftB->id);

    // Studio verifies B was not paid and approves/sends the draft explicitly.
    $this->actingAs($admin, 'staff')
        ->post("/posteingang/entwuerfe/{$draftB->public_id}/versenden", [
            'subject' => $draftB->subject,
            'message' => $draftB->body,
        ])
        ->assertRedirect('/posteingang/entwuerfe')
        ->assertSessionHasNoErrors();

    Notification::assertSentToTimes($contactB, PaymentReminderMail::class, 1);
    expect($rateB->fresh()->second_reminder_sent_at)->not->toBeNull()
        ->and($draftB->fresh()->status)->toBe(AutomationRunStatus::Sent);

    // Studio sees A was paid in Stripe and discards the draft; subsequent runs neither recreate nor auto-send it.
    $this->actingAs($admin, 'staff')
        ->post("/posteingang/entwuerfe/{$draftA->public_id}/verwerfen")
        ->assertRedirect('/posteingang/entwuerfe')
        ->assertSessionHasNoErrors();

    app(DraftPaymentReminders::class)();
    Notification::assertNotSentTo($contactA, PaymentReminderMail::class);
    expect($draftA->fresh()->status)->toBe(AutomationRunStatus::Skipped)
        ->and($rateA->fresh()->second_reminder_sent_at)->toBeNull();
});

it('F4 (Variante A): escalates a discarded 2nd-reminder draft to Anrufen 14 days after 1st reminder, immediately if already past day 14, without mailing the client or affecting untouched/blocked rates', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);

    // Rate A: discarded on day 8 -> escalates on day 14 (not day 13), zero client mails, no recreated draft.
    [$projectA, $contactA, , [$rateA]] = setup816Invoice([39_000]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([stripeSession816('cs_f4_a', 'open', 'unpaid', 39_000)]));
    app(CreateInstallmentCheckoutSession::class)($rateA->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    $rateA->update(['first_reminder_sent_at' => now()->subDays(8), 'last_reminded_at' => now()->subDays(8)]);

    // Rate B: discarded on day 15 (>= 14 days already elapsed) -> escalates immediately upon discard.
    [$projectB, $contactB, , [$rateB]] = setup816Invoice([28_000]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([stripeSession816('cs_f4_b', 'open', 'unpaid', 28_000)]));
    app(CreateInstallmentCheckoutSession::class)($rateB->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    $rateB->update(['first_reminder_sent_at' => now()->subDays(15), 'last_reminded_at' => now()->subDays(15)]);

    // Rate C: draft stays untouched (AwaitingApproval) even past day 14 -> must NOT escalate.
    [$projectC, $contactC, , [$rateC]] = setup816Invoice([22_000]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([stripeSession816('cs_f4_c', 'open', 'unpaid', 22_000)]));
    app(CreateInstallmentCheckoutSession::class)($rateC->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    $rateC->update(['first_reminder_sent_at' => now()->subDays(15), 'last_reminded_at' => now()->subDays(15)]);

    // Rate D: paused -> discarded on day 15 must NOT escalate.
    [$projectD, , , [$rateD]] = setup816Invoice([19_000]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([stripeSession816('cs_f4_d', 'open', 'unpaid', 19_000)]));
    app(CreateInstallmentCheckoutSession::class)($rateD->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    $rateD->update(['first_reminder_sent_at' => now()->subDays(15), 'last_reminded_at' => now()->subDays(15)]);

    // Rate E: SEPA processing -> discarded on day 15 must NOT escalate while Stripe payment is pending.
    [$projectE, , , [$rateE]] = setup816Invoice([21_000]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([stripeSession816('cs_f4_e', 'open', 'unpaid', 21_000)]));
    app(CreateInstallmentCheckoutSession::class)($rateE->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    $rateE->update(['first_reminder_sent_at' => now()->subDays(15), 'last_reminded_at' => now()->subDays(15)]);

    // Rate F: paid -> must NOT escalate.
    [$projectF, , , [$rateF]] = setup816Invoice([17_000]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([stripeSession816('cs_f4_f', 'open', 'unpaid', 17_000)]));
    app(CreateInstallmentCheckoutSession::class)($rateF->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    $rateF->update(['first_reminder_sent_at' => now()->subDays(15), 'last_reminded_at' => now()->subDays(15)]);

    // Rate G: cancelled invoice -> must NOT escalate.
    [$projectG, , $invoiceG, [$rateG]] = setup816Invoice([16_000]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([stripeSession816('cs_f4_g', 'open', 'unpaid', 16_000)]));
    app(CreateInstallmentCheckoutSession::class)($rateG->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    $rateG->update(['first_reminder_sent_at' => now()->subDays(15), 'last_reminded_at' => now()->subDays(15)]);

    // Generate drafts for A..G (all have open Stripe sessions).
    app(DraftPaymentReminders::class)();

    $draftA = AutomationRun::query()->whereMorphedTo('anchorable', $rateA)->sole();
    $draftB = AutomationRun::query()->whereMorphedTo('anchorable', $rateB)->sole();
    $draftC = AutomationRun::query()->whereMorphedTo('anchorable', $rateC)->sole();
    $draftD = AutomationRun::query()->whereMorphedTo('anchorable', $rateD)->sole();
    $draftE = AutomationRun::query()->whereMorphedTo('anchorable', $rateE)->sole();
    $draftF = AutomationRun::query()->whereMorphedTo('anchorable', $rateF)->sole();
    $draftG = AutomationRun::query()->whereMorphedTo('anchorable', $rateG)->sole();

    // Apply guards before discarding D (paused), E (SEPA processing), F (paid), G (cancelled).
    $rateD->update(['reminder_automation_paused_at' => now()]);
    stripeWebhook816('checkout.session.completed', 'cs_f4_e', 21_000, 'pi_f4_e', 'unpaid');
    $rateF->update(['status' => PaymentInstallmentStatus::Paid, 'paid_amount' => 17_000, 'paid_on' => today()->toDateString()]);
    $invoiceG->update(['cancelled_at' => now()]);

    // Discard A (day 8), B (day 15, session expired at Stripe), D (paused), E (SEPA processing); leave C untouched.
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        stripeSession816('cs_f4_b', 'expired', 'unpaid', 28_000),
    ]));
    $this->actingAs($admin, 'staff')->post("/posteingang/entwuerfe/{$draftA->public_id}/verwerfen")->assertRedirect();
    $this->actingAs($admin, 'staff')->post("/posteingang/entwuerfe/{$draftB->public_id}/verwerfen")->assertRedirect();
    $this->actingAs($admin, 'staff')->post("/posteingang/entwuerfe/{$draftD->public_id}/verwerfen")->assertRedirect();
    $this->actingAs($admin, 'staff')->post("/posteingang/entwuerfe/{$draftE->public_id}/verwerfen")->assertRedirect();
    $draftF->update(['status' => AutomationRunStatus::Skipped]);
    $draftG->update(['status' => AutomationRunStatus::Skipped]);

    // Immediately after discard: B (>= 14 days) MUST already be escalated ("Anrufen"); A/C/D/E/F/G MUST NOT.
    expect($rateB->fresh()->reminder_escalated_at)->not->toBeNull()
        ->and($rateB->fresh()->second_reminder_sent_at)->toBeNull()
        ->and($rateB->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and($rateA->fresh()->reminder_escalated_at)->toBeNull()
        ->and($rateC->fresh()->reminder_escalated_at)->toBeNull()
        ->and($rateD->fresh()->reminder_escalated_at)->toBeNull()
        ->and($rateE->fresh()->reminder_escalated_at)->toBeNull()
        ->and($rateF->fresh()->reminder_escalated_at)->toBeNull()
        ->and($rateG->fresh()->reminder_escalated_at)->toBeNull();

    $dunningNow = app(ReadPaymentColumn::class)($admin);
    expect($dunningNow->firstWhere('projectId', $projectB->public_id)?->action?->label)->toBe('Anrufen')
        ->and($dunningNow->firstWhere('projectId', $projectA->public_id))->toBeNull()
        ->and($dunningNow->firstWhere('projectId', $projectC->public_id))->toBeNull()
        ->and($dunningNow->firstWhere('projectId', $projectD->public_id))->toBeNull()
        ->and($dunningNow->firstWhere('projectId', $projectE->public_id))->toBeNull()
        ->and($dunningNow->firstWhere('projectId', $projectF->public_id))->toBeNull()
        ->and($dunningNow->firstWhere('projectId', $projectG->public_id))->toBeNull();

    // Day 13 for A (+5 days from day 8): still NOT escalated.
    $this->travel(5)->days();
    app(DraftPaymentReminders::class)();
    expect($rateA->fresh()->reminder_escalated_at)->toBeNull();

    // Day 14 for A (+1 more day): daily run checks expired session at Stripe and escalates A to "Anrufen"; C/D/E/F/G remain unescalated; ZERO client mails; no 2nd draft recreated.
    $this->travel(1)->days();
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        stripeSession816('cs_f4_a', 'expired', 'unpaid', 39_000),
    ]));
    app(DraftPaymentReminders::class)();

    expect($rateA->fresh()->reminder_escalated_at)->not->toBeNull()
        ->and($rateA->fresh()->second_reminder_sent_at)->toBeNull()
        ->and($rateA->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and($rateC->fresh()->reminder_escalated_at)->toBeNull()
        ->and($draftC->fresh()->status)->toBe(AutomationRunStatus::AwaitingApproval)
        ->and($rateD->fresh()->reminder_escalated_at)->toBeNull()
        ->and($rateE->fresh()->reminder_escalated_at)->toBeNull()
        ->and($rateF->fresh()->reminder_escalated_at)->toBeNull()
        ->and($rateG->fresh()->reminder_escalated_at)->toBeNull()
        ->and(AutomationRun::query()->whereMorphedTo('anchorable', $rateA)->count())->toBe(1);

    $dunningDay14 = app(ReadPaymentColumn::class)($admin);
    expect($dunningDay14->firstWhere('projectId', $projectA->public_id)?->action?->label)->toBe('Anrufen')
        ->and($dunningDay14->firstWhere('projectId', $projectC->public_id))->toBeNull()
        ->and($dunningDay14->firstWhere('projectId', $projectD->public_id))->toBeNull()
        ->and($dunningDay14->firstWhere('projectId', $projectE->public_id))->toBeNull()
        ->and($dunningDay14->firstWhere('projectId', $projectF->public_id))->toBeNull()
        ->and($dunningDay14->firstWhere('projectId', $projectG->public_id))->toBeNull();

    Notification::assertNothingSent();
});

it('A2: blocks Anrufen escalation for open, paid-without-webhook, or uncheckable Stripe sessions and honors the 25h release rule without mailing clients', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);

    $makeDiscardedRate = function (string $sessionId, int $firstReminderDaysAgo, int $sessionHoursAgo): PaymentInstallment {
        [, , , [$rate]] = setup816Invoice([30_000]);
        ApiRequestor::setHttpClient(new FakeStripeHttpClient([stripeSession816($sessionId, 'open', 'unpaid', 30_000)]));
        app(CreateInstallmentCheckoutSession::class)($rate->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
        StripeCheckoutSession::query()->where('session_id', $sessionId)->update(['created_at' => now()->subHours($sessionHoursAgo)]);
        $rate->update(['first_reminder_sent_at' => now()->subDays($firstReminderDaysAgo), 'last_reminded_at' => now()->subDays($firstReminderDaysAgo)]);

        app(DraftPaymentReminders::class)();
        $draft = AutomationRun::query()->whereMorphedTo('anchorable', $rate)->sole();
        $draft->update(['status' => AutomationRunStatus::Skipped]);

        return $rate->fresh();
    };

    // 1. Open Stripe session (<25h): must NOT escalate on discard or daily run.
    $openRate = $makeDiscardedRate('cs_test_a2_open', 15, 2);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        stripeSession816('cs_test_a2_open', 'open', 'unpaid', 30_000),
    ]));
    app(DraftPaymentReminders::class)();
    expect($openRate->fresh()->reminder_escalated_at)->toBeNull();

    // 2. Paid at Stripe without webhook (complete/paid, even >25h old): must NOT escalate!
    $openRate->update(['reminder_automation_paused_at' => now()]);
    $paidNoWh = $makeDiscardedRate('cs_test_a2_paid', 15, 72);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        stripeSession816('cs_test_a2_paid', 'complete', 'paid', 30_000),
    ]));
    app(DraftPaymentReminders::class)();
    expect($paidNoWh->fresh()->reminder_escalated_at)->toBeNull();
    $paidNoWh->update(['reminder_automation_paused_at' => now()]);

    // 3. Expired session at Stripe -> escalates cleanly to "Anrufen".
    $expiredRate = $makeDiscardedRate('cs_test_a2_expired', 15, 48);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        stripeSession816('cs_test_a2_expired', 'expired', 'unpaid', 30_000),
    ]));
    app(DraftPaymentReminders::class)();
    expect($expiredRate->fresh()->reminder_escalated_at)->not->toBeNull();

    // 4. Uncheckable <=25h (revoked key 401, Stripe 500, Stripe disabled) -> stays BLOCKED.
    $revokedFresh = $makeDiscardedRate('cs_test_a2_401_fresh', 15, 5);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 401, 'body' => ['error' => ['type' => 'authentication_error', 'message' => 'Invalid API key']]],
    ]));
    app(DraftPaymentReminders::class)();
    expect($revokedFresh->fresh()->reminder_escalated_at)->toBeNull();

    // 5. Revoked key 401 with session >25h -> 25h release applies -> escalates!
    StripeCheckoutSession::query()->where('session_id', 'cs_test_a2_401_fresh')->update(['created_at' => now()->subHours(26)]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 401, 'body' => ['error' => ['type' => 'authentication_error', 'message' => 'Invalid API key']]],
    ]));
    app(DraftPaymentReminders::class)();
    expect($revokedFresh->fresh()->reminder_escalated_at)->not->toBeNull();

    // 6. Stripe enabled + 500/network error (even >25h) -> stays BLOCKED.
    $netErrRate = $makeDiscardedRate('cs_test_a2_500', 15, 30);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([
        ['status' => 500, 'body' => ['error' => ['type' => 'api_error', 'message' => 'Stripe 500']]],
    ]));
    app(DraftPaymentReminders::class)();
    expect($netErrRate->fresh()->reminder_escalated_at)->toBeNull();
    $netErrRate->update(['reminder_automation_paused_at' => now()]);

    // 7. Stripe disabled (no key): <=25h blocked, >25h released -> escalates.
    $disabledFresh = $makeDiscardedRate('cs_test_a2_disabled', 15, 4);
    StudioSettings::query()->first()->update(['payments_stripe_enabled' => false, 'payments_stripe_test_secret_key' => null]);
    StudioSettings::forgetCurrent();
    app(DraftPaymentReminders::class)();
    expect($disabledFresh->fresh()->reminder_escalated_at)->toBeNull();

    StripeCheckoutSession::query()->where('session_id', 'cs_test_a2_disabled')->update(['created_at' => now()->subHours(26)]);
    app(DraftPaymentReminders::class)();
    expect($disabledFresh->fresh()->reminder_escalated_at)->not->toBeNull();

    // 8. Live session (cs_live_) paid without webhook while studio is in test mode (stored live key used) -> stays BLOCKED.
    StudioSettings::query()->first()->update([
        'payments_stripe_enabled' => true,
        'payments_stripe_mode' => 'test',
        'payments_stripe_test_secret_key' => 'sk_test_816',
        'payments_stripe_live_secret_key' => 'sk_live_816_stored',
    ]);
    StudioSettings::forgetCurrent();

    [, , , [$liveRate]] = setup816Invoice([30_000]);
    StripeCheckoutSession::query()->create([
        'session_id' => 'cs_live_a2_paid',
        'payment_installment_id' => $liveRate->id,
        'amount' => 30_000,
        'created_at' => now()->subDays(5),
    ]);
    $liveRate->update([
        'first_reminder_sent_at' => now()->subDays(15),
        'second_reminder_sent_at' => now()->subDays(8),
    ]);
    $liveFake = new FakeStripeHttpClient([
        stripeSession816('cs_live_a2_paid', 'complete', 'paid', 30_000),
    ]);
    ApiRequestor::setHttpClient($liveFake);
    app(DraftPaymentReminders::class)();

    expect($liveRate->fresh()->reminder_escalated_at)->toBeNull()
        ->and($liveFake->requests[0]['headers'])->toContain('Authorization: Bearer sk_live_816_stored');

    Notification::assertNothingSent();
});

it('A5: clears nextSecondReminderDate and nextReminderOn once the 2nd-reminder draft was discarded while keeping escalateOn for day 14', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);

    [, , $invoice, [$rate]] = setup816Invoice([32_000]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([stripeSession816('cs_a5_draft', 'open', 'unpaid', 32_000)]));
    app(CreateInstallmentCheckoutSession::class)($rate->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    $rate->update(['first_reminder_sent_at' => now()->subDays(8), 'last_reminded_at' => now()->subDays(8)]);

    app(DraftPaymentReminders::class)();
    $draft = AutomationRun::query()->whereMorphedTo('anchorable', $rate)->sole();

    $this->actingAs($admin, 'staff')
        ->post("/posteingang/entwuerfe/{$draft->public_id}/verwerfen")
        ->assertRedirect();

    $tz = StudioSettings::current()->localTimezone();
    $expectedEscalate = $rate->fresh()->first_reminder_sent_at->setTimezone($tz)->startOfDay()->addDays(14)->toDateString();
    $row = InvoiceRowData::fromModel($invoice->fresh(['installments', 'creditNotes', 'contact', 'case', 'views']));

    expect($rate->fresh()->reminder_escalated_at)->toBeNull()
        ->and($rate->fresh()->nextSecondReminderDate($tz))->toBeNull()
        ->and($row->nextReminderOn)->toBeNull()
        ->and($row->escalateOn)->toBe($expectedEscalate);

    $this->actingAs($admin, 'staff')
        ->getJson("/rechnungen/{$invoice->public_id}/erinnerung")
        ->assertOk()
        ->assertJsonPath('nextReminderOn', null)
        ->assertJsonPath('escalateOn', $expectedEscalate);
});

it('T-F6: blocks 1st and automatic 2nd reminders for unsent own invoices and marks them unsent on dashboard', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);

    [, , $invoice, [$rate]] = setup816Invoice([30_000]);
    $invoice->update(['sent_at' => null]);

    // 1st reminder refused for unsent own invoice.
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", [
            'subject' => 'Erinnerung',
            'message' => 'Bitte zahlen.',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reminder');

    // Automatic 2nd reminder and escalation never fire on an unsent own invoice.
    $rate->update(['first_reminder_sent_at' => now()->subDays(16), 'last_reminded_at' => now()->subDays(16)]);
    app(DraftPaymentReminders::class)();

    expect($rate->fresh()->second_reminder_sent_at)->toBeNull()
        ->and($rate->fresh()->reminder_escalated_at)->toBeNull();
    Notification::assertNothingSent();

    // Dashboard marks the overdue unsent invoice as 'unsent' so primary CTA is Versenden.
    $dashboard = $this->actingAs($admin, 'staff')->get('/')->assertOk()->viewData('page')['props'];
    $item = collect($dashboard['todoItems'] ?? [])->firstWhere('key', "inv:{$invoice->public_id}");
    expect($item)->not->toBeNull()
        ->and($item['reminderState'])->toBe('unsent');
});

it('T-F13d: exposes pending and discarded 2nd-reminder draft state on InvoiceRowData and reminderPreview', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);

    [, , $invoice, [$rate]] = setup816Invoice([32_000]);
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([stripeSession816('cs_tf13d_draft', 'open', 'unpaid', 32_000)]));
    app(CreateInstallmentCheckoutSession::class)($rate->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    $rate->update(['first_reminder_sent_at' => now()->subDays(8), 'last_reminded_at' => now()->subDays(8)]);

    app(DraftPaymentReminders::class)();
    $draft = AutomationRun::query()->whereMorphedTo('anchorable', $rate)->sole();

    $rowPending = InvoiceRowData::fromModel($invoice->fresh(['installments', 'creditNotes', 'contact', 'case', 'views']));
    expect($rowPending->secondReminderDraftPending)->toBeTrue();

    $this->actingAs($admin, 'staff')
        ->getJson("/rechnungen/{$invoice->public_id}/erinnerung")
        ->assertOk()
        ->assertJsonPath('secondReminderDraftStatus', 'pending');

    $this->actingAs($admin, 'staff')
        ->post("/posteingang/entwuerfe/{$draft->public_id}/verwerfen")
        ->assertRedirect();

    $rowDiscarded = InvoiceRowData::fromModel($invoice->fresh(['installments', 'creditNotes', 'contact', 'case', 'views']));
    expect($rowDiscarded->secondReminderDraftPending)->toBeFalse();

    $this->actingAs($admin, 'staff')
        ->getJson("/rechnungen/{$invoice->public_id}/erinnerung")
        ->assertOk()
        ->assertJsonPath('secondReminderDraftStatus', 'discarded');
});

it('T-F14b: formats PaymentReminder 1st-draft fallback with contact name and Sie/Du and starts ClientAccessLink body lowercase after comma', function () {
    [, $contact, , [$rate]] = setup816Invoice([30_000]);
    $contact->update(['name' => 'Elena Weber']);

    StudioSettings::query()->first()->update(['client_register' => 'formal']);
    StudioSettings::forgetCurrent();
    $formalDraft = (new PaymentReminder($rate->fresh()))->draft($contact->fresh());
    expect($formalDraft['body'])->toContain('Guten Tag Elena Weber,');

    $formalAccess = (new ClientAccessLink($contact->fresh(), 'https://portal.test/zugang/abc'))->toMail($contact->fresh());
    expect($formalAccess->introLines[0])->toStartWith('mit diesem Link');

    StudioSettings::query()->first()->update(['client_register' => 'informal']);
    StudioSettings::forgetCurrent();
    $informalDraft = (new PaymentReminder($rate->fresh()))->draft($contact->fresh());
    expect($informalDraft['body'])->toContain('Hallo Elena,');

    $informalAccess = (new ClientAccessLink($contact->fresh(), 'https://portal.test/zugang/abc'))->toMail($contact->fresh());
    expect($informalAccess->introLines[0])->toStartWith('mit diesem Link');
});

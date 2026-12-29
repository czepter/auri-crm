<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Actions\DeliverWorkflowEvent;
use App\Automation\Actions\DraftPaymentReminders;
use App\Automation\Actions\SendFirstPaymentReminder;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Notifications\AutomationReminder;
use App\Automation\Notifications\PaymentReminderMail;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Task;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Enums\WorkflowEventType;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Mcp\Tools\MoneyTools;
use App\Integration\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\WorkflowEvent;
use App\Notifications\NotificationService;
use App\Payments\Actions\CancelInvoice;
use App\Payments\Actions\CreateInstallmentCheckoutSession;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Data\InvoiceRowData;
use App\Payments\Enums\CancellationKind;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Jobs\ProcessStripeWebhookEvent;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Notifications\PaymentThankYouMail;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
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
        'payments_stripe_test_publishable_key' => 'pk_test_r816',
        'payments_stripe_test_secret_key' => 'sk_test_r816',
    ]);
    StudioSettings::forgetCurrent();
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

/**
 * @param  list<int>  $amounts
 * @return array{0: ClientCase, 1: Contact, 2: Invoice, 3: list<PaymentInstallment>}
 */
function review816Invoice(array $amounts = [39_000], int $dueDaysOffset = -3): array
{
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    $contact = $project->primaryContact();
    $contact->update([
        'name' => 'Klara Beispiel',
        'email' => 'klara.'.uniqid().'@example.test',
        'phone' => '+49 170 9876543',
    ]);
    Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Accepted, 'accepted_at' => now()]);

    $tz = StudioSettings::current()->localTimezone();
    $studioToday = now($tz)->startOfDay();
    $dates = array_map(
        fn (int $index) => $studioToday->copy()->addDays($dueDaysOffset + $index)->toDateString(),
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

    $issuedOn = min($studioToday->copy()->subDays(14)->toDateString(), $dates[0]);

    $invoice = app(IssueInvoice::class)->positions(
        $contact,
        $project,
        $positions,
        $dates[0],
        ['issued_on' => $issuedOn],
    );
    $invoice->update(['sent_at' => now()->subDays(10)]);
    $pdfPath = $invoice->pdf_path ?? "invoices/{$invoice->public_id}.pdf";
    Storage::disk('documents')->put($pdfPath, 'pdf-bytes');
    if ($invoice->pdf_path === null) {
        $invoice->update(['pdf_path' => $pdfPath]);
    }

    return [
        $project->fresh(),
        $contact->fresh(),
        $invoice->fresh('installments'),
        $invoice->fresh('installments')->installments->all(),
    ];
}

function review816StripeSession(string $id, int $amountTotal = 39_000): array
{
    return [
        'status' => 200,
        'body' => [
            'id' => $id,
            'object' => 'checkout.session',
            'url' => "https://checkout.stripe.com/c/pay/{$id}",
            'status' => 'open',
            'payment_status' => 'unpaid',
            'amount_total' => $amountTotal,
            'mode' => 'payment',
            'payment_intent' => "pi_{$id}",
        ],
    ];
}

function review816Webhook(string $type, string $sessionId, int $amountTotal, string $paymentStatus = 'unpaid'): void
{
    $job = new ProcessStripeWebhookEvent([
        'id' => 'evt_r816_'.uniqid(),
        'type' => $type,
        'data' => [
            'object' => [
                'id' => $sessionId,
                'payment_status' => $paymentStatus,
                'payment_intent' => "pi_{$sessionId}",
                'amount_total' => $amountTotal,
            ],
        ],
    ]);
    app()->call([$job, 'handle']);
}

// --- F1 (Kritisch): Keine Klartext-E-Mail im Append-only-Audit-Log, auch nach DSGVO-Löschung ---
it('F1: never stores plaintext recipient email in audit_logs across 1st and 2nd reminders and survives DSGVO erasure cleanly', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [, $contact, $invoice] = review816Invoice([39_000]);
    $email = $contact->email;

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", [
            'subject' => 'Erinnerung',
            'message' => 'Bitte zahlen.',
        ])
        ->assertOk();

    $this->travel(7)->days();
    app(DraftPaymentReminders::class)();

    app(EraseContactDsgvo::class)($contact->fresh(), $admin);

    $auditDump = json_encode(AuditLog::query()->get(['event', 'subject', 'context'])->toArray());
    expect($auditDump)->not->toContain($email)
        ->and(AuditLog::query()->where('event', 'payments.reminder.first_sent')->count())->toBe(1)
        ->and(AuditLog::query()->where('event', 'payments.reminder.second_sent')->count())->toBe(1);
});

// --- F2 (Kritisch): Posteingang-Entwurf zuerst -> keine doppelte 1. Erinnerung im Drawer + SEPA-Sperre im Posteingang ---
it('F2a: sending an existing Posteingang reminder draft first prevents a duplicate 1st reminder from the drawer and triggers no automatic 2nd mail', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [, $contact, $invoice, [$rate]] = review816Invoice([39_000]);

    $draft = AutomationRun::query()->create([
        'idempotency_key' => hash('sha256', 'review-f2a-draft'),
        'anchorable_type' => $rate->getMorphClass(),
        'anchorable_id' => $rate->getKey(),
        'fired_at' => now()->subDay(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Alter Entwurf',
        'body' => 'Alter Text',
        'contact_ids' => [$contact->id],
    ]);

    // Order: Posteingang draft sent FIRST.
    $this->actingAs($admin, 'staff')
        ->post("/posteingang/entwuerfe/{$draft->public_id}/versenden", [
            'subject' => 'Alter Entwurf',
            'message' => 'Alter Text',
        ])
        ->assertRedirect('/posteingang/entwuerfe');

    Notification::assertSentToTimes($contact, PaymentReminderMail::class, 1);

    expect($rate->fresh()->last_reminded_at)->not->toBeNull()
        ->and($rate->fresh()->first_reminder_sent_at)->toBeNull();

    // Drawer must NOT send a duplicate 1st reminder.
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", [
            'subject' => 'Nochmal',
            'message' => 'Nochmal',
        ])
        ->assertOk()
        ->assertJsonPath('sent', false);

    Notification::assertSentToTimes($contact, PaymentReminderMail::class, 1);

    // Reverse order: if an installment was already reminded via the drawer, a stale Posteingang draft cannot send a duplicate mail.
    [, $contact2, $invoice2, [$rate2]] = review816Invoice([39_000]);
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice2->public_id}/erinnern", [
            'subject' => 'Erste Erinnerung',
            'message' => 'Bitte zahlen.',
        ])
        ->assertOk()
        ->assertJsonPath('sent', true);

    $staleDraft = AutomationRun::query()->create([
        'idempotency_key' => hash('sha256', 'review-f2a-reverse-stale'),
        'anchorable_type' => $rate2->getMorphClass(),
        'anchorable_id' => $rate2->getKey(),
        'fired_at' => now()->subDay(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Nachzügler-Entwurf',
        'body' => 'Alt',
        'contact_ids' => [$contact2->id],
    ]);

    $this->actingAs($admin, 'staff')
        ->from('/posteingang/entwuerfe')
        ->post("/posteingang/entwuerfe/{$staleDraft->public_id}/versenden", [
            'subject' => 'Nachzügler-Entwurf',
            'message' => 'Alt',
        ])
        ->assertRedirect('/posteingang/entwuerfe')
        ->assertSessionHasErrors('draft');

    Notification::assertSentToTimes($contact2, PaymentReminderMail::class, 1);

    // Legacy Posteingang send must NOT trigger automatic 2nd mail 7 days later.
    $this->travel(7)->days();
    app(DraftPaymentReminders::class)();
    Notification::assertSentToTimes($contact, PaymentReminderMail::class, 1);
});

it('F2b: blocks sending a legacy Posteingang reminder draft while an async SEPA Stripe payment is processing', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [, $contact, , [$rate]] = review816Invoice([39_000]);

    $draft = AutomationRun::query()->create([
        'idempotency_key' => hash('sha256', 'review-f2b-sepa'),
        'anchorable_type' => $rate->getMorphClass(),
        'anchorable_id' => $rate->getKey(),
        'fired_at' => now()->subDay(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Entwurf',
        'body' => 'Text',
        'contact_ids' => [$contact->id],
    ]);

    ApiRequestor::setHttpClient(new FakeStripeHttpClient([review816StripeSession('cs_f2b_sepa', 39_000)]));
    app(CreateInstallmentCheckoutSession::class)($rate->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    review816Webhook('checkout.session.completed', 'cs_f2b_sepa', 39_000, 'unpaid');

    $this->actingAs($admin, 'staff')
        ->postJson("/posteingang/entwuerfe/{$draft->public_id}/versenden", [
            'subject' => 'Entwurf',
            'message' => 'Text',
        ])
        ->assertStatus(422);

    Notification::assertNothingSent();
    expect($draft->fresh()->status)->toBe(AutomationRunStatus::AwaitingApproval);
});

// --- F3 (Kritisch): Kein Stripe-Mix auf manuellen Routen & cash/paypal über API und MCP ---
it('F3a: blocks method=stripe on /rechnungen/{invoice}/zahlung and blocks mixing Stripe with cash/paypal on Studio, API and MCP', function () {
    $admin = staffMember(StaffRole::Admin);
    [, , $invoice, [$rate]] = review816Invoice([39_000]);

    // 1) /rechnungen/{invoice}/zahlung and /raten/{rate}/bezahlt never accept manual method=stripe.
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 15_000,
            'paid_on' => today()->toDateString(),
            'method' => 'stripe',
            'expected_remaining' => 39_000,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('method');

    $this->actingAs($admin, 'staff')
        ->postJson("/raten/{$rate->public_id}/bezahlt", [
            'amount' => 15_000,
            'paid_on' => today()->toDateString(),
            'method' => 'stripe',
            'expected_remaining' => 39_000,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('method');

    // 2) Real Stripe Checkout settlement blocks cash/paypal on Studio routes.
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([review816StripeSession('cs_f3a_settled', 39_000)]));
    app(CreateInstallmentCheckoutSession::class)($rate->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    review816Webhook('checkout.session.completed', 'cs_f3a_settled', 39_000, 'paid');

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 10_000,
            'paid_on' => today()->toDateString(),
            'method' => 'cash',
            'expected_remaining' => 0,
        ])
        ->assertStatus(422);

    $this->actingAs($admin, 'staff')
        ->postJson("/raten/{$rate->public_id}/bezahlt", [
            'amount' => 10_000,
            'paid_on' => today()->toDateString(),
            'method' => 'paypal',
            'expected_remaining' => 0,
        ])
        ->assertStatus(422);

    // 3) Reverse order: manual partial cash followed by method=stripe -> blocked on Studio and API.
    [, , , [$rate2]] = review816Invoice([39_000]);
    $this->actingAs($admin, 'staff')
        ->postJson("/raten/{$rate2->public_id}/bezahlt", [
            'amount' => 15_000,
            'paid_on' => today()->toDateString(),
            'method' => 'cash',
            'expected_remaining' => 39_000,
        ])
        ->assertRedirect();

    $this->actingAs($admin, 'staff')
        ->postJson("/raten/{$rate2->public_id}/bezahlt", [
            'amount' => 24_000,
            'paid_on' => today()->toDateString(),
            'method' => 'stripe',
            'expected_remaining' => 24_000,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('method');

    useSurface(Surface::API);
    $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'f3a-api-mix-stripe')
        ->postJson("/api/payment-installments/{$rate2->public_id}/paid", [
            'paid_on' => today()->toDateString(),
            'method' => 'stripe',
            'amount' => 24_000,
            'expected_remaining' => 24_000,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('method');

    useSurface(Surface::ADMIN);
    expect((int) $rate2->fresh()->paid_amount)->toBe(15_000)
        ->and($rate2->fresh()->settled_via)->toBe(SettledVia::Cash);
});

it('F3b: supports cash and paypal in MCP record_payment schema and API/MCP payment booking', function (string $method) {
    $def = collect(MoneyTools::definitions())->firstWhere('name', 'record_payment');
    $tool = new ApiTool($def);
    $schema = $tool->toArray()['inputSchema']['properties']['method']['enum'] ?? [];
    expect($schema)->toContain('cash', 'paypal');

    [, , , [$rateApi]] = review816Invoice([25_000]);
    [, , , [$rateMcp]] = review816Invoice([25_000]);

    useSurface(Surface::API);
    $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', "f3b-api-{$method}")
        ->postJson("/api/payment-installments/{$rateApi->public_id}/paid", [
            'paid_on' => today()->toDateString(),
            'method' => $method,
            'amount' => 25_000,
            'expected_remaining' => 25_000,
        ])
        ->assertOk();

    request()->headers->set('Authorization', $bearer);
    $mcpTool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'record_payment'));
    CrmServer::tool($mcpTool, [
        'installment' => $rateMcp->public_id,
        'paid_on' => today()->toDateString(),
        'method' => $method,
        'amount' => 25_000,
        'expected_remaining' => 25_000,
    ])->assertOk();

    useSurface(Surface::ADMIN);

    expect($rateApi->fresh()->settled_via?->value)->toBe($method)
        ->and($rateMcp->fresh()->settled_via?->value)->toBe($method);
})->with(['cash', 'paypal']);

// --- F4 (Hoch): Mehrraten-Rechnungen (Betrag im Drawer, 2. Rate mahnbar, vollständiges Undo, Referenz erhalten) ---
it('F4: handles multi-rate reminder preview amount, reminding rate 2 after rate 1, full invoice undo, and keeping reference on 2nd partial payment', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [, $contact, $invoice, [$r1, $r2]] = review816Invoice([10_000, 20_000], dueDaysOffset: -5);

    // Preview returns rate 1's remaining (10000), not total 30000, and exposes both open installments.
    $this->actingAs($admin, 'staff')
        ->getJson("/rechnungen/{$invoice->public_id}/erinnerung")
        ->assertOk()
        ->assertJsonPath('installmentId', $r1->public_id)
        ->assertJsonPath('installmentRemaining', 10_000)
        ->assertJsonCount(2, 'installments');

    // Remind rate 1.
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", [
            'subject' => 'Erinnerung Rate 1',
            'message' => 'Bitte Rate 1 zahlen.',
            'installment_id' => $r1->public_id,
        ])
        ->assertOk();

    // Now rate 2 is still overdue & unreminded: preview defaults to rate 2 so rate 2 can be reminded!
    $this->actingAs($admin, 'staff')
        ->getJson("/rechnungen/{$invoice->public_id}/erinnerung")
        ->assertOk()
        ->assertJsonPath('installmentId', $r2->public_id)
        ->assertJsonPath('installmentRemaining', 20_000)
        ->assertJsonPath('firstReminderSentAt', null);

    // Remind rate 2.
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", [
            'subject' => 'Erinnerung Rate 2',
            'message' => 'Bitte Rate 2 zahlen.',
            'installment_id' => $r2->public_id,
        ])
        ->assertOk();

    expect($r1->fresh()->first_reminder_sent_at)->not->toBeNull()
        ->and($r2->fresh()->first_reminder_sent_at)->not->toBeNull();
    Notification::assertSentToTimes($contact, PaymentReminderMail::class, 2);

    // Pay 15000 with reference, then 15000 without reference -> reference on r2 is kept (not wiped to null).
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 15_000,
            'paid_on' => today()->toDateString(),
            'method' => 'cash',
            'reference' => 'QUITTUNG-1',
            'expected_remaining' => 30_000,
        ])
        ->assertRedirect();

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 15_000,
            'paid_on' => today()->toDateString(),
            'method' => 'paypal',
            'reference' => null,
            'expected_remaining' => 15_000,
        ])
        ->assertRedirect();

    expect($r2->fresh()->payment_reference)->toBe('QUITTUNG-1');

    // Invoice-level undo rejects multi-rate payments (H2); each rate is undone individually via /raten/{id}/bezahlt.
    $this->actingAs($admin, 'staff')
        ->deleteJson("/rechnungen/{$invoice->public_id}/zahlung")
        ->assertStatus(422)
        ->assertJsonValidationErrors('installment');

    $this->actingAs($admin, 'staff')
        ->delete("/raten/{$r2->public_id}/bezahlt")
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $r1->fresh()->paid_amount)->toBe(10_000)
        ->and($r2->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and((int) $r2->fresh()->paid_amount)->toBe(0);

    $this->actingAs($admin, 'staff')
        ->delete("/raten/{$r1->public_id}/bezahlt")
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and((int) $r1->fresh()->paid_amount)->toBe(0);
});

// --- F5 (Hoch): Altbestand mit gesendeter Alt-Erinnerung wird als erinnert angezeigt + Migration down/up ---
it('F5a: shows legacy sent AutomationRun reminders as reminded on /rechnungen and in reminderPreview without enabling auto 2nd mail', function () {
    $admin = staffMember(StaffRole::Admin);
    [, $contact, $invoice, [$rate]] = review816Invoice([39_000]);

    AutomationRun::query()->create([
        'idempotency_key' => hash('sha256', 'f5a-legacy-sent'),
        'anchorable_type' => $rate->getMorphClass(),
        'anchorable_id' => $rate->getKey(),
        'fired_at' => now()->subDays(5),
        'status' => AutomationRunStatus::Sent,
        'subject' => 'Alt',
        'body' => 'Alt',
        'contact_ids' => [$contact->id],
    ]);

    $props = $this->actingAs($admin, 'staff')
        ->get('/rechnungen')
        ->assertOk()
        ->viewData('page')['props'];

    $row = collect($props['invoices'])->firstWhere('id', $invoice->public_id);
    expect($row['lastRemindedAt'])->not->toBeNull()
        ->and($row['firstReminderSentAt'])->toBeNull()
        ->and($row['legacyReminded'])->toBeTrue();

    $this->actingAs($admin, 'staff')
        ->getJson("/rechnungen/{$invoice->public_id}/erinnerung")
        ->assertOk()
        ->assertJsonPath('legacyReminded', true);
});

it('F5b: rolls back and re-applies the 2-stage reminder migration cleanly with existing cash, paypal and legacy rows', function () {
    [, , , [$rCash, $rPaypal]] = review816Invoice([10_000, 20_000]);
    app(MarkInstallmentPaid::class)($rCash, SettledVia::Cash, today()->toDateString(), 'BAR-1');
    app(MarkInstallmentPaid::class)($rPaypal, SettledVia::Paypal, today()->toDateString(), 'PP-1');

    $path = 'database/migrations/2026_12_29_100000_add_two_stage_reminders_to_payment_installments_table.php';

    Artisan::call('migrate:rollback', ['--path' => $path, '--force' => true]);
    expect($rCash->fresh()->settled_via)->toBe(SettledVia::Manual)
        ->and($rPaypal->fresh()->settled_via)->toBe(SettledVia::Manual);

    Artisan::call('migrate', ['--path' => $path, '--force' => true]);
    expect(DB::getSchemaBuilder()->hasColumns('payment_installments', [
        'first_reminder_sent_at',
        'second_reminder_sent_at',
        'last_reminded_at',
        'reminder_automation_paused_at',
        'reminder_escalated_at',
    ]))->toBeTrue();
});

// --- F6 (Hoch): Kein 404-CTA in PaymentThankYouMail bei deaktiviertem Portal-Zahlungsstatus ---
it('F6: omits the portal invoice CTA in PaymentThankYouMail when portal_payment_status_enabled is disabled', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    StudioSettings::current()->update(['portal_payment_status_enabled' => false]);
    StudioSettings::forgetCurrent();

    [, $contact, $invoice] = review816Invoice([39_000]);

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 39_000,
            'paid_on' => today()->toDateString(),
            'method' => 'transfer',
            'expected_remaining' => 39_000,
            'send_thanks' => true,
        ])
        ->assertRedirect();

    Notification::assertSentTo($contact, PaymentThankYouMail::class, function (PaymentThankYouMail $mail) use ($contact) {
        $rendered = (string) $mail->toMail($contact)->render();

        return ! str_contains($rendered, '/zahlungen/')
            && ! str_contains($rendered, 'Rechnung ansehen');
    });
});

// --- F7 (Hoch): SMTP außerhalb von DB-Transaktion + expected_remaining Pflicht (Zwei-Tab-Rennen) ---
it('F7a: delivers reminder SMTP outside any active DB transaction in both SendFirstPaymentReminder and DraftPaymentReminders', function () {
    $admin = staffMember(StaffRole::Admin);
    [, $contact, $invoice, [$rate]] = review816Invoice([39_000]);

    $baseLevel = DB::transactionLevel();
    $observedLevels = [];
    $this->mock(NotificationService::class, function ($mock) use (&$observedLevels) {
        $mock->shouldReceive('sendNow')->andReturnUsing(function () use (&$observedLevels) {
            $observedLevels[] = DB::transactionLevel();
        });
    });

    app(SendFirstPaymentReminder::class)($invoice, $admin, 'Erinnerung 1', 'Text 1');

    $this->travel(7)->days();
    app(DraftPaymentReminders::class)();

    expect($observedLevels)->toBe([$baseLevel, $baseLevel])
        ->and($rate->fresh()->first_reminder_sent_at)->not->toBeNull()
        ->and($rate->fresh()->second_reminder_sent_at)->not->toBeNull();

    // Neighbor: SMTP failure outside the transaction compensates markers & open legacy draft cleanly.
    [, $contactFail, $invoiceFail, [$rateFail]] = review816Invoice([39_000]);
    $openDraft = AutomationRun::query()->create([
        'idempotency_key' => hash('sha256', 'f7a-smtp-fail-draft'),
        'anchorable_type' => $rateFail->getMorphClass(),
        'anchorable_id' => $rateFail->getKey(),
        'fired_at' => now()->subDay(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Alt',
        'body' => 'Alt',
        'contact_ids' => [$contactFail->id],
    ]);

    $this->mock(NotificationService::class, function ($mock) {
        $mock->shouldReceive('sendNow')->andThrow(new RuntimeException('SMTP down'));
    });

    expect(fn () => app(SendFirstPaymentReminder::class)($invoiceFail, $admin, 'E1', 'T1'))
        ->toThrow(ValidationException::class);

    expect($rateFail->fresh()->first_reminder_sent_at)->toBeNull()
        ->and($rateFail->fresh()->last_reminded_at)->toBeNull()
        ->and($openDraft->fresh()->status)->toBe(AutomationRunStatus::AwaitingApproval);
});

it('F7b: requires expected_remaining on /rechnungen/{invoice}/zahlung and rejects the second tab in a two-tab partial payment race', function () {
    $admin = staffMember(StaffRole::Admin);
    [, , $invoice, [$rate]] = review816Invoice([39_000]);

    // Missing expected_remaining -> 422.
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 15_000,
            'paid_on' => today()->toDateString(),
            'method' => 'transfer',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('expected_remaining');

    // Two tabs both saw 39000 open and submit 15000.
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 15_000,
            'paid_on' => today()->toDateString(),
            'method' => 'transfer',
            'expected_remaining' => 39_000,
        ])
        ->assertRedirect();

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 15_000,
            'paid_on' => today()->toDateString(),
            'method' => 'transfer',
            'expected_remaining' => 39_000,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('amount');

    expect((int) $rate->fresh()->paid_amount)->toBe(15_000);
});

// --- F8 (Mittel): Echter 08-zahlungen-v2.json Fixture-Graph erzeugt keine klaeren-Aufgabe und keine Alt-Mails ---
it('F8: skips klaeren task, bestaetigung mail, and ueberfaellig mail on the real 08-zahlungen-v2.json fixture graph', function () {
    Notification::fake();
    config(['automation.workflow_auto_send' => true]);
    $admin = staffMember(StaffRole::Admin);
    [$project, $contact, $invoice] = review816Invoice([39_000]);

    $fixtures = json_decode(file_get_contents(base_path('tests/Fixtures/workflow-graphs/08-zahlungen-v2.json')), true, 512, JSON_THROW_ON_ERROR);
    $realV2Graph = $fixtures['Zahlungen v2 (vor AURIC-816)'];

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
        'graph' => $realV2Graph,
        'source_template_version' => 2,
        'validated_at' => now(),
        'published_at' => now(),
    ]);

    // 1) Timeout path from bezahlt -> klaeren -> nach_aufgabe -> noch_offen -> ueberfaellig -> erinnert.
    $timeoutRun = WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $project->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => 'klaeren',
        'dedupe_key' => 'f8-real-v2-timeout',
    ]);
    app(AdvanceWorkflowRun::class)($timeoutRun);

    // Advance past nach_aufgabe wait to verify ueberfaellig is skipped too.
    if ($timeoutRun->fresh()->status === WorkflowRunStatus::Waiting) {
        $timeoutRun->update(['status' => WorkflowRunStatus::Running, 'current_node_id' => 'noch_offen', 'wake_at' => null]);
        app(AdvanceWorkflowRun::class)($timeoutRun->fresh());
    }

    expect(Task::query()->where('case_id', $project->id)->where('title', 'Überfällige Rate klären')->count())->toBe(0);
    Notification::assertNotSentTo($contact, AutomationReminder::class);

    // 2) Event path from bezahlt -> bestaetigung -> ende on payment_received.
    $eventRun = WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $project->id,
        'status' => WorkflowRunStatus::Waiting,
        'current_node_id' => 'bezahlt',
        'wait_event' => ['event' => 'payment_received', 'since' => now()->subMinute()->utc()->toIso8601String()],
        'dedupe_key' => 'f8-real-v2-event',
    ]);

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 39_000,
            'paid_on' => today()->toDateString(),
            'method' => 'transfer',
            'expected_remaining' => 39_000,
            'send_thanks' => true,
        ])
        ->assertRedirect();

    foreach (WorkflowEvent::query()->where('type', WorkflowEventType::PaymentReceived)->whereNull('dispatched_at')->get() as $event) {
        app(DeliverWorkflowEvent::class)($event);
    }

    expect($eventRun->fresh()->status)->toBe(WorkflowRunStatus::Done);
    Notification::assertSentToTimes($contact, PaymentThankYouMail::class, 1);
    Notification::assertNotSentTo($contact, AutomationReminder::class);
});

// --- F9 (Mittel): Tageswechsel Europe/Berlin (22:30 UTC = 00:30 CEST nächster Tag) ---
it('F9: evaluates isLate, overdueDays, sentOn, nextReminderOn and 2nd reminder consistently in Europe/Berlin across UTC midnight', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);

    // 2026-07-15 22:30 UTC == 2026-07-16 00:30 Europe/Berlin (CEST).
    $this->travelTo('2026-07-15 22:30:00');
    [, $contact, $invoice, [$rate]] = review816Invoice([39_000], dueDaysOffset: -1); // due_on = 2026-07-15
    $invoice->update(['sent_at' => '2026-07-15 22:15:00']); // 2026-07-16 00:15 Berlin

    expect($rate->fresh()->isLate())->toBeTrue()
        ->and(PaymentInstallment::query()->late()->whereKey($rate->id)->exists())->toBeTrue();

    $rowBefore = InvoiceRowData::fromModel($invoice->fresh(['installments', 'creditNotes', 'contact', 'case', 'views']));
    expect($rowBefore->overdueDays)->toBe(1)
        ->and($rowBefore->sentOn)->toBe('2026-07-16');

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", [
            'subject' => 'Erinnerung',
            'message' => 'Bitte zahlen.',
        ])
        ->assertOk();

    $rowAfter = InvoiceRowData::fromModel($invoice->fresh(['installments', 'creditNotes', 'contact', 'case', 'views']));
    expect($rowAfter->nextReminderOn)->toBe('2026-07-23')
        ->and($rowAfter->escalateOn)->toBe('2026-07-30');

    // 2026-07-22 22:30 UTC == 2026-07-23 00:30 Berlin -> 7 Berlin calendar days later, 2nd mail fires.
    $this->travelTo('2026-07-22 22:30:00');
    app(DraftPaymentReminders::class)();

    Notification::assertSentToTimes($contact, PaymentReminderMail::class, 2);
});

// --- F10 (Mittel): toggleReminderAutomation Zustandswächter + Eager-Loading auf Case/Contact/API ---
it('F10a: rejects toggling reminder automation on unreminded, paid, cancelled, or escalated installments with 422', function () {
    $admin = staffMember(StaffRole::Admin);
    [, , $invoice, [$rate]] = review816Invoice([39_000]);

    // Unreminded -> 422.
    $this->actingAs($admin, 'staff')
        ->patchJson("/raten/{$rate->public_id}/erinnerung-automatik", ['paused' => true])
        ->assertStatus(422);

    // Escalated -> 422.
    $rate->update(['first_reminder_sent_at' => now()->subDays(15), 'second_reminder_sent_at' => now()->subDays(8), 'reminder_escalated_at' => now()->subDay()]);
    $this->actingAs($admin, 'staff')
        ->patchJson("/raten/{$rate->public_id}/erinnerung-automatik", ['paused' => true])
        ->assertStatus(422);

    // Paid -> 422.
    [, , $paidInvoice, [$paidRate]] = review816Invoice([39_000]);
    $paidRate->update(['first_reminder_sent_at' => now()->subDays(2)]);
    app(MarkInstallmentPaid::class)($paidRate->fresh(), SettledVia::Transfer, today()->toDateString(), 'REF');
    $this->actingAs($admin, 'staff')
        ->patchJson("/raten/{$paidRate->public_id}/erinnerung-automatik", ['paused' => true])
        ->assertStatus(422);

    // Cancelled -> 422.
    [, , $cancelledInvoice, [$cancelledRate]] = review816Invoice([39_000]);
    $cancelledRate->update(['first_reminder_sent_at' => now()->subDays(2)]);
    app(CancelInvoice::class)($cancelledInvoice->fresh(), CancellationKind::Void, 'Storno', $admin);
    $this->actingAs($admin, 'staff')
        ->patchJson("/raten/{$cancelledRate->public_id}/erinnerung-automatik", ['paused' => true])
        ->assertStatus(422);
});

it('F10b: eager-loads stripe sessions and settlements on Case, Contact, and API invoice lists without N+1 queries', function () {
    $admin = staffMember(StaffRole::Admin);
    [$project, $contact] = review816Invoice([10_000]);
    // Add 3 more invoices on the same project & contact so any N+1 shows up immediately.
    for ($i = 0; $i < 3; $i++) {
        $inv = Invoice::create([
            'number' => "RE-2026-N1-{$i}",
            'issued_at' => now()->subDays(5),
            'contact_id' => $contact->id,
            'case_id' => $project->id,
        ]);
        PaymentInstallment::factory()->create([
            'payment_plan_id' => $project->paymentPlan->id,
            'invoice_id' => $inv->id,
            'amount' => 10_000,
            'status' => PaymentInstallmentStatus::Invoiced,
            'due_on' => today()->addDays(5)->toDateString(),
        ]);
    }

    $countStripeQueries = function (Closure $run): int {
        $count = 0;
        DB::listen(function ($query) use (&$count) {
            if (str_contains($query->sql, 'stripe_checkout_sessions') || str_contains($query->sql, 'stripe_checkout_settlements')) {
                $count++;
            }
        });
        $run();

        return $count;
    };

    // Each eager-loaded endpoint runs at most 1 query per table (2 total), NOT 2 per invoice (8+).
    $caseQueries = $countStripeQueries(fn () => $this->actingAs($admin, 'staff')->get("/auftraege/{$project->public_id}/rechnungen")->assertOk());
    expect($caseQueries)->toBeLessThanOrEqual(2);

    $contactQueries = $countStripeQueries(fn () => $this->actingAs($admin, 'staff')->get("/kontakte/{$contact->public_id}")->assertOk());
    expect($contactQueries)->toBeLessThanOrEqual(4);

    useSurface(Surface::API);
    $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());
    $apiQueries = $countStripeQueries(fn () => $this->withHeader('Authorization', $bearer)->getJson('/api/invoices')->assertOk());
    useSurface(Surface::ADMIN);

    expect($apiQueries)->toBeLessThanOrEqual(2);
});

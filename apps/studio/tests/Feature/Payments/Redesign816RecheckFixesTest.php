<?php

use App\Automation\Actions\DraftPaymentReminders;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Notifications\PaymentReminderMail;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Documents\Support\DocumentMergeData;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Mcp\Tools\MoneyTools;
use App\Integration\Models\ApiToken;
use App\Models\StudioSettings;
use App\Notifications\NotificationService;
use App\Payments\Actions\CreateInstallmentCheckoutSession;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Actions\RenderInvoicePdf;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Data\InvoiceRowData;
use App\Payments\Data\PortalPaymentPlanData;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Enums\SettledVia;
use App\Payments\Jobs\ProcessStripeWebhookEvent;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Notifications\PaymentThankYouMail;
use App\Payments\Screens\ReadInvoiceReminders;
use App\Privacy\Actions\ExportContactDsgvoData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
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
        'payments_stripe_test_publishable_key' => 'pk_test_recheck',
        'payments_stripe_test_secret_key' => 'sk_test_recheck',
    ]);
    StudioSettings::forgetCurrent();
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

/**
 * @param  list<int>  $amounts
 * @return array{0: ClientCase, 1: Contact, 2: Invoice, 3: list<PaymentInstallment>}
 */
function recheck816Invoice(array $amounts = [39_000], int $dueDaysOffset = -5): array
{
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    $contact = $project->primaryContact();
    $contact->update([
        'name' => 'Hanna Beispiel',
        'email' => 'hanna.'.uniqid().'@example.test',
        'phone' => '+49 170 5554433',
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

// --- H1: Manuelles method=stripe ohne Checkout-Session auf allen Wegen ablehnen ---
it('H1a: rejects manual method=stripe (full and partial) on Studio routes and direct action while keeping automatic Stripe Checkout working', function () {
    $admin = staffMember(StaffRole::Admin);
    [, , $invoice, [$rate]] = recheck816Invoice([39_000]);

    // 1) /raten/{rate}/bezahlt (partial & full) -> 422 on method with clear German message.
    $this->actingAs($admin, 'staff')
        ->postJson("/raten/{$rate->public_id}/bezahlt", [
            'amount' => 15_000,
            'paid_on' => today()->toDateString(),
            'method' => 'stripe',
            'expected_remaining' => 39_000,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('method')
        ->assertJsonPath('errors.method.0', 'Stripe-Zahlungen werden automatisch über Stripe erfasst.');

    $this->actingAs($admin, 'staff')
        ->postJson("/raten/{$rate->public_id}/bezahlt", [
            'paid_on' => today()->toDateString(),
            'method' => 'stripe',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('method');

    // 2) /rechnungen/{invoice}/zahlung (partial) -> 422 on method with clear German message.
    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/zahlung", [
            'amount' => 15_000,
            'paid_on' => today()->toDateString(),
            'method' => 'stripe',
            'expected_remaining' => 39_000,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('method')
        ->assertJsonPath('errors.method.0', 'Stripe-Zahlungen werden automatisch über Stripe erfasst.');

    // 3) Direct MarkInstallmentPaid without checkoutSessionId -> ValidationException on method.
    expect(fn () => app(MarkInstallmentPaid::class)($rate->fresh(), SettledVia::Stripe, today()->toDateString(), 'MAN-STRIPE', actor: $admin))
        ->toThrow(ValidationException::class);

    expect($rate->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and((int) $rate->fresh()->paid_amount)->toBe(0)
        ->and($rate->fresh()->settled_via)->toBeNull();

    // 4) Neighbor: Automatic Stripe Checkout webhook still settles the full invoice cleanly.
    ApiRequestor::setHttpClient(new FakeStripeHttpClient([[
        'status' => 200,
        'body' => [
            'id' => 'cs_h1_auto',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.com/c/pay/cs_h1_auto',
            'status' => 'open',
            'payment_status' => 'unpaid',
            'amount_total' => 39_000,
            'mode' => 'payment',
            'payment_intent' => 'pi_h1_auto',
        ],
    ]]));
    app(CreateInstallmentCheckoutSession::class)($rate->fresh(), 'https://p.test/ok', 'https://p.test/cancel');
    app()->call([new ProcessStripeWebhookEvent([
        'id' => 'evt_h1_auto',
        'type' => 'checkout.session.completed',
        'data' => [
            'object' => [
                'id' => 'cs_h1_auto',
                'payment_status' => 'paid',
                'payment_intent' => 'pi_h1_auto',
                'amount_total' => 39_000,
            ],
        ],
    ]), 'handle']);

    expect($rate->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and($rate->fresh()->settled_via)->toBe(SettledVia::Stripe)
        ->and($rate->fresh()->isStripeCheckoutSettled())->toBeTrue();
});

it('H1b: removes stripe from MCP record_payment schema and rejects method=stripe on API and MCP', function () {
    $def = collect(MoneyTools::definitions())->firstWhere('name', 'record_payment');
    $schema = (new ApiTool($def))->toArray()['inputSchema']['properties']['method']['enum'] ?? [];

    expect($schema)->not->toContain('stripe')
        ->and($schema)->toContain('transfer', 'cash', 'paypal', 'manual');

    [, , , [$rate]] = recheck816Invoice([25_000]);

    useSurface(Surface::API);
    $bearer = 'Bearer '.bearerToken(ApiToken::factory()->withScopes(Capability::ManageContracts)->create());

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'h1b-api-stripe')
        ->postJson("/api/payment-installments/{$rate->public_id}/paid", [
            'paid_on' => today()->toDateString(),
            'method' => 'stripe',
            'amount' => 25_000,
            'expected_remaining' => 25_000,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('method')
        ->assertJsonPath('errors.method.0', 'Stripe-Zahlungen werden automatisch über Stripe erfasst.');

    request()->headers->set('Authorization', $bearer);
    $mcpTool = new ApiTool(collect(CrmServer::definitions())->firstWhere('name', 'record_payment'));
    CrmServer::tool($mcpTool, [
        'installment' => $rate->public_id,
        'paid_on' => today()->toDateString(),
        'method' => 'stripe',
        'amount' => 25_000,
        'expected_remaining' => 25_000,
    ])->assertHasErrors();

    useSurface(Surface::ADMIN);

    expect($rate->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and((int) $rate->fresh()->paid_amount)->toBe(0);
});

// --- H2: Rückgängig auf Mehrraten-Rechnung löscht nie Zahlungen anderer Raten; Studio/Portal/PDF konsistent ---
it('H2: refuses invoice-level undo across multiple paid rates, undoes only the chosen rate, and keeps Studio, Portal, and PDF consistent', function () {
    $admin = staffMember(StaffRole::Admin);
    [$project, $contact, $invoice, [$r1, $r2]] = recheck816Invoice([10_000, 20_000]);

    // Rate 1 was paid earlier; Rate 2 receives an erroneous partial cash payment later.
    app(MarkInstallmentPaid::class)($r1->fresh(), SettledVia::Transfer, today()->subDays(10)->toDateString(), 'UEB-JUNI', actor: $admin);
    app(MarkInstallmentPaid::class)($r2->fresh(), SettledVia::Cash, today()->toDateString(), 'BAR-FEHLER', actor: $admin, amount: 5_000);

    // Invoice-level DELETE must refuse when >1 rate has recorded payments and keep BOTH rates untouched.
    $this->actingAs($admin, 'staff')
        ->deleteJson("/rechnungen/{$invoice->public_id}/zahlung")
        ->assertStatus(422)
        ->assertJsonValidationErrors('installment');

    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $r1->fresh()->paid_amount)->toBe(10_000)
        ->and($r1->fresh()->payment_reference)->toBe('UEB-JUNI')
        ->and($r2->fresh()->status)->toBe(PaymentInstallmentStatus::Partial)
        ->and((int) $r2->fresh()->paid_amount)->toBe(5_000);

    // InvoiceDetailData exposes per-rate undo entries and no single invoice-wide undoablePaymentId.
    $detail = InvoiceDetailData::fromModel($invoice->fresh(['items.installment', 'installments.plan', 'installments.stripeCheckoutSessions', 'installments.stripeCheckoutSettlements', 'creditNotes', 'contact', 'case', 'views']));
    expect($detail->undoablePaymentId)->toBeNull()
        ->and($detail->undoablePayments)->toHaveCount(2)
        ->and(collect($detail->undoablePayments)->pluck('id')->all())->toBe([$r1->public_id, $r2->public_id]);

    // Undo ONLY rate 2 via per-rate endpoint -> rate 1 stays untouched.
    $this->actingAs($admin, 'staff')
        ->delete("/raten/{$r2->public_id}/bezahlt")
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Paid)
        ->and((int) $r1->fresh()->paid_amount)->toBe(10_000)
        ->and($r1->fresh()->payment_reference)->toBe('UEB-JUNI')
        ->and($r2->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and((int) $r2->fresh()->paid_amount)->toBe(0);

    // Studio row, Portal invoice & plan, and rendered PDF all show consistent amounts.
    $freshInvoice = $invoice->fresh(['items.installment', 'installments.plan', 'installments.stripeCheckoutSessions', 'installments.stripeCheckoutSettlements', 'creditNotes', 'contact', 'case', 'views']);
    $row = InvoiceRowData::fromModel($freshInvoice);
    expect($row->status)->toBe('overdue')
        ->and($row->paidAmount)->toBe(10_000)
        ->and($row->openAmount)->toBe(20_000);

    $portalPlan = PortalPaymentPlanData::forCase($project->fresh());
    expect($portalPlan->paidTotal)->toBe(10_000)
        ->and($portalPlan->openTotal)->toBe(20_000);

    useSurface(Surface::PORTAL);
    $portalInvoice = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/zahlungen/{$freshInvoice->public_id}")
        ->assertOk()
        ->viewData('page')['props'];
    useSurface(Surface::ADMIN);

    $pdfHtml = app(RenderInvoicePdf::class)->forInvoice($freshInvoice);
    expect($portalInvoice['invoice']['statusLabel'])->toBe('Überfällig')
        ->and($portalInvoice['invoice']['summaryRows'])->toContain(['Gesamtbetrag', DocumentMergeData::money(30_000), true])
        ->and($pdfHtml)->toContain(DocumentMergeData::money(30_000));

    // Neighbor: when only 1 rate has a payment left, invoice-level undo succeeds on that single rate.
    $this->actingAs($admin, 'staff')
        ->delete("/rechnungen/{$freshInvoice->public_id}/zahlung")
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($r1->fresh()->status)->toBe(PaymentInstallmentStatus::Invoiced)
        ->and((int) $r1->fresh()->paid_amount)->toBe(0);

    // Neighbor: API & MCP expose no invoice-level multi-rate payment undo endpoint/tool.
    $mcpNames = collect(CrmServer::definitions())->pluck('name')->all();
    expect($mcpNames)->not->toContain('undo_payment', 'undo_invoice_payment');
});

// --- M1: Mehr-Empfänger-Alt-Entwürfe auf derselben Rate lassen keine AwaitingApproval-Leichen zurück ---
it('M1: skips sibling AwaitingApproval drafts on the same installment when one Posteingang draft is sent and hides timeline draft link', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [$project, $contact1, $invoice, [$rate]] = recheck816Invoice([39_000]);
    $contact2 = Contact::factory()->create(['email' => 'partner.'.uniqid().'@example.test']);
    $project->attachContact($contact2, CaseContactRole::Partner);

    $draft1 = AutomationRun::query()->create([
        'idempotency_key' => hash('sha256', 'm1-draft-1'),
        'anchorable_type' => $rate->getMorphClass(),
        'anchorable_id' => $rate->getKey(),
        'fired_at' => now()->subDay(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Entwurf 1',
        'body' => 'Text 1',
        'contact_ids' => [$contact1->id],
    ]);

    $draft2 = AutomationRun::query()->create([
        'idempotency_key' => hash('sha256', 'm1-draft-2'),
        'anchorable_type' => $rate->getMorphClass(),
        'anchorable_id' => $rate->getKey(),
        'fired_at' => now()->subDay(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Entwurf 2',
        'body' => 'Text 2',
        'contact_ids' => [$contact2->id],
    ]);

    $this->actingAs($admin, 'staff')
        ->post("/posteingang/entwuerfe/{$draft1->public_id}/versenden", [
            'subject' => 'Entwurf 1',
            'message' => 'Text 1',
        ])
        ->assertRedirect('/posteingang/entwuerfe');

    Notification::assertSentToTimes($contact1, PaymentReminderMail::class, 1);
    Notification::assertNothingSentTo($contact2);

    // Sibling draft is transitioned to Skipped (not deleted, not left as AwaitingApproval zombie).
    expect($draft1->fresh()->status)->toBe(AutomationRunStatus::Sent)
        ->and($draft2->fresh())->not->toBeNull()
        ->and($draft2->fresh()->status)->toBe(AutomationRunStatus::Skipped);

    // Compose page for draft 2 is closed (404) and ReadInvoiceReminders shows no stale reminderDraft link.
    $this->actingAs($admin, 'staff')
        ->get("/posteingang/entwuerfe/{$draft2->public_id}/senden")
        ->assertNotFound();

    $timeline = app(ReadInvoiceReminders::class)($invoice->fresh('installments'));
    expect(collect($timeline)->where('kind', 'reminderDraft')->count())->toBe(0);
});

// --- M2: SMTP-Rollback beim Senden eines Alt-Entwurfs greift auch unter Queue-Betrieb (sendNow) ---
it('M2: delivers Posteingang payment reminder drafts synchronously via sendNow and rolls back drafts and last_reminded_at on SMTP failure even under non-sync queue', function () {
    config(['queue.default' => 'database']);
    $admin = staffMember(StaffRole::Admin);
    [$project, $contact1, , [$rate]] = recheck816Invoice([39_000]);
    $contact2 = Contact::factory()->create(['email' => 'm2partner.'.uniqid().'@example.test']);
    $project->attachContact($contact2, CaseContactRole::Partner);

    $draft1 = AutomationRun::query()->create([
        'idempotency_key' => hash('sha256', 'm2-draft-1'),
        'anchorable_type' => $rate->getMorphClass(),
        'anchorable_id' => $rate->getKey(),
        'fired_at' => now()->subDay(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Alt 1',
        'body' => 'Body 1',
        'contact_ids' => [$contact1->id],
    ]);
    $draft2 = AutomationRun::query()->create([
        'idempotency_key' => hash('sha256', 'm2-draft-2'),
        'anchorable_type' => $rate->getMorphClass(),
        'anchorable_id' => $rate->getKey(),
        'fired_at' => now()->subDay(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Alt 2',
        'body' => 'Body 2',
        'contact_ids' => [$contact2->id],
    ]);

    $this->mock(NotificationService::class, function ($mock) {
        $mock->shouldReceive('sendNow')->once()->andThrow(new RuntimeException('SMTP connection refused'));
        $mock->shouldNotReceive('send');
    });

    $this->actingAs($admin, 'staff')
        ->postJson("/posteingang/entwuerfe/{$draft1->public_id}/versenden", [
            'subject' => 'Alt 1 geändert',
            'message' => 'Body 1 geändert',
        ])
        ->assertStatus(422);

    expect($draft1->fresh()->status)->toBe(AutomationRunStatus::AwaitingApproval)
        ->and($draft1->fresh()->subject)->toBe('Alt 1')
        ->and($draft2->fresh()->status)->toBe(AutomationRunStatus::AwaitingApproval)
        ->and($rate->fresh()->last_reminded_at)->toBeNull();
});

// --- M3: POST /rechnungen/{invoice}/erinnern ohne installment_id überspringt Alt-AutomationRun::Sent-Rate ---
it('M3: selects the unreminded overdue rate 2 when POST /rechnungen/{invoice}/erinnern omits installment_id and rate 1 has a legacy Sent AutomationRun', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [, $contact, $invoice, [$r1, $r2]] = recheck816Invoice([10_000, 20_000], dueDaysOffset: -5);

    // Rate 1 has ONLY a legacy Sent AutomationRun (first_reminder_sent_at = null, last_reminded_at = null).
    AutomationRun::query()->create([
        'idempotency_key' => hash('sha256', 'm3-legacy-sent-r1'),
        'anchorable_type' => $r1->getMorphClass(),
        'anchorable_id' => $r1->getKey(),
        'fired_at' => now()->subDays(4),
        'status' => AutomationRunStatus::Sent,
        'subject' => 'Alt Rate 1',
        'body' => 'Text Rate 1',
        'contact_ids' => [$contact->id],
    ]);

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", [
            'subject' => 'Erinnerung Rate 2',
            'message' => 'Bitte Rate 2 zahlen.',
        ])
        ->assertOk()
        ->assertJsonPath('sent', true)
        ->assertJsonPath('installmentId', $r2->public_id);

    expect($r1->fresh()->first_reminder_sent_at)->toBeNull()
        ->and($r2->fresh()->first_reminder_sent_at)->not->toBeNull();
    Notification::assertSentToTimes($contact, PaymentReminderMail::class, 1);
});

// --- N1: Art.-15-DSGVO-Export enthält Erinnerungs-Audit-Zeilen ohne Klartext-E-Mail ---
it('N1: includes first and second reminder audit log entries in ExportContactDsgvoData without plaintext email', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [, $contact, $invoice] = recheck816Invoice([39_000]);
    $email = $contact->email;

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", [
            'subject' => 'Erinnerung 1',
            'message' => 'Bitte zahlen.',
        ])
        ->assertOk();

    $this->travel(7)->days();
    app(DraftPaymentReminders::class)();

    $export = app(ExportContactDsgvoData::class)($contact->fresh());
    $events = collect($export['audit_log'])->pluck('event')->all();

    expect($events)->toContain('payments.reminder.first_sent', 'payments.reminder.second_sent')
        ->and(json_encode($export['audit_log']))->not->toContain($email);
});

// --- N2: Portal-Wartung unterdrückt Portal-Links + Mehrraten-Zeilenmenü behält Automatik-Rate ---
it('N2a: omits portal links in reminder preview, reminder mail, and payment thank-you mail when portal_maintenance_enabled is true', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    StudioSettings::current()->update(['portal_maintenance_enabled' => true]);
    StudioSettings::forgetCurrent();

    [, $contact, $invoice] = recheck816Invoice([39_000]);

    $preview = $this->actingAs($admin, 'staff')
        ->getJson("/rechnungen/{$invoice->public_id}/erinnerung")
        ->assertOk()
        ->json();

    expect($preview['portalVisible'])->toBeFalse()
        ->and($preview['message'])->not->toContain('/projekte/');

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", [
            'subject' => $preview['subject'],
            'message' => $preview['message']."\n\n".config('portal.url')."/projekte/{$invoice->case->public_id}/zahlungen",
        ])
        ->assertOk();

    expect(ClientDeepLink::count())->toBe(0);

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
            && ! str_contains($rendered, '/link#')
            && ! str_contains($rendered, 'Rechnung ansehen');
    });
});

it('N2b: exposes active reminder automation installment on InvoiceRowData for a 2-rate invoice while rate 2 is still unreminded', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [, , $invoice, [$r1, $r2]] = recheck816Invoice([10_000, 20_000], dueDaysOffset: -5);

    $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$invoice->public_id}/erinnern", [
            'subject' => 'Erinnerung Rate 1',
            'message' => 'Bitte Rate 1 zahlen.',
            'installment_id' => $r1->public_id,
        ])
        ->assertOk();

    $row = InvoiceRowData::fromModel($invoice->fresh(['installments.stripeCheckoutSessions', 'installments.stripeCheckoutSettlements', 'creditNotes', 'contact', 'case', 'views']));

    expect($row->reminderInstallmentId)->toBe($r2->public_id)
        ->and($row->automationInstallmentId)->toBe($r1->public_id)
        ->and($row->automationPausedAt)->toBeNull();
});

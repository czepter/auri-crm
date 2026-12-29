<?php

use App\Automation\Actions\SeedWorkflowTemplates;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Notifications\AutomationReminder;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadStage;
use App\Crm\Enums\ShootStatus;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Documents\Actions\SeedStarterTemplates;
use App\Documents\Support\StarterTemplateCatalog;
use App\Enums\ContractMode;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Notifications\Transports\MailTransport;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Notifications\InvoiceSent;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuotePaymentStage;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\GotenbergClient;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-29 10:00:00');
    Storage::fake('documents');
    Storage::fake('media');

    StudioSettings::query()->update([
        'display_name' => 'Studio Nordlicht',
        'legal_name' => 'Studio Nordlicht GmbH',
        'legal_form' => 'Einzelunternehmen',
        'representative' => 'Christian Beispiel',
        'street' => 'Musterstr. 1',
        'postcode' => '20095',
        'city' => 'Hamburg',
        'tax_number' => '22/123/45678',
        'bank_account_holder' => 'Studio Nordlicht',
        'bank_iban' => 'DE89370400440532013000',
        'vat_mode' => 'standard',
        'vat_rate' => 1900,
        'payment_term_days' => 14,
        'deposit_percentage' => 3000,
        'mail_clients_enabled' => true,
        'portal_accept_quotes_enabled' => true,
        'portal_sign_contracts_enabled' => true,
        'contract_mode' => ContractMode::OnDemand->value,
    ]);
    Cache::store('redis')->flush();
    StudioSettings::forgetCurrent();

    $this->mock(GotenbergClient::class)
        ->shouldReceive('htmlToPdf')
        ->andReturn('%PDF-1.4-test-invoice');
});

/**
 * @param  list<array{percent: int, label: string, minimum?: int}>  $stages
 * @return array{0: ClientCase, 1: Contact, 2: Quote, 3: Shoot}
 */
function acceptedInquiry815(
    int $netCents = 350_000,
    int $vatRate = 1900,
    array $stages = [],
    string $shootDate = '2027-06-12',
    string $name = 'Hochzeit Anna & Ben',
): array {
    app(UpdateStudioSetting::class)('vat_mode', $vatRate === 0 ? 'small_business' : 'standard', null);
    app(UpdateStudioSetting::class)('vat_rate', $vatRate === 0 ? 1900 : $vatRate, null);

    $case = ClientCase::factory()->create(['name' => $name, 'portal_visible' => false]);
    $contact = Contact::factory()->create([
        'name' => 'Anna Beispiel',
        'email' => fake()->unique()->safeEmail(),
    ]);
    $case->attachContact($contact, CaseContactRole::Primary);
    Lead::factory()->for($case, 'case')->atStage(LeadStage::QuoteAccepted)->create();
    $shoot = Shoot::factory()->for($case, 'case')->primary()->create([
        'date' => $shootDate,
        'kind' => 'Hochzeit',
        'status' => ShootStatus::Requested->value,
    ]);

    $quote = Quote::factory()->for($case, 'case')->create([
        'status' => QuoteStatus::Draft,
        'number' => 'AN-'.fake()->unique()->numerify('####'),
        'recipient_contact_id' => $contact->id,
    ]);
    $quote->items()->create([
        'title' => 'Ganztagsbegleitung',
        'quantity' => 1,
        'unit_price' => $netCents,
        'sort_order' => 0,
    ]);

    foreach ($stages as $index => $stage) {
        QuotePaymentStage::factory()->for($quote)->create([
            'percent' => $stage['percent'],
            'label' => $stage['label'],
            'minimum' => $stage['minimum'] ?? 0,
            'sort_order' => $index,
        ]);
    }

    $quote->recalculateTotal();
    $quote->refresh()->snapshotVat();
    $quote->forceFill([
        'status' => QuoteStatus::Accepted,
        'sent_at' => now()->subDays(2),
        'accepted_at' => now()->subHour(),
        'accepted_by_contact_id' => $contact->id,
    ])->save();

    return [$case->fresh(), $contact, $quote->fresh(['items', 'paymentStages']), $shoot->fresh()];
}

function competingInquiry815(string $shootDate = '2027-06-12', string $name = 'Hochzeit Clara & David'): array
{
    $case = ClientCase::factory()->create(['name' => $name]);
    $contact = Contact::factory()->create([
        'name' => 'Clara Konkurrenz',
        'email' => fake()->unique()->safeEmail(),
    ]);
    $case->attachContact($contact, CaseContactRole::Primary);
    $lead = Lead::factory()->for($case, 'case')->atStage(LeadStage::New)->create();
    $shoot = Shoot::factory()->for($case, 'case')->primary()->create([
        'date' => $shootDate,
        'kind' => 'Hochzeit',
        'status' => ShootStatus::Requested->value,
    ]);

    return [$case->fresh(), $contact, $lead->fresh(), $shoot->fresh()];
}

it('815-G1: books accepted 4.165 EUR quote with 30/70 stages, issues deposit invoice, renders PDF before mail, sends confirmation', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [$case, $contact, $quote, $shoot] = acceptedInquiry815(
        netCents: 350_000,
        vatRate: 1900,
        stages: [
            ['percent' => 30, 'label' => 'Anzahlung'],
            ['percent' => 70, 'label' => 'Restbetrag'],
        ],
    );

    expect($quote->gross())->toBe(416_500);

    $response = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => true,
        ]);

    $response->assertOk()
        ->assertJsonPath('booked', true)
        ->assertJsonPath('steps.calendar.status', 'done')
        ->assertJsonPath('steps.deposit.status', 'done')
        ->assertJsonPath('steps.confirmation.status', 'done');

    $case->refresh();
    $plan = $case->paymentPlan()->with('installments')->firstOrFail();
    $amounts = $plan->installments->sortBy('sort_order')->pluck('amount')->map(fn ($v) => (int) $v)->values()->all();

    // Bestehende Geldregel PaymentStageSplitter::ROUNDING = 100 rundet 124.950 ct auf volle Euro -> 125.000 / 291.500 (Summe 416.500).
    expect($case->isBooked())->toBeTrue()
        ->and($shoot->fresh()->status->key)->toBe(ShootStatus::Booked->value)
        ->and($plan->total)->toBe(416_500)
        ->and($amounts)->toBe([125_000, 291_500]);

    $invoice = Invoice::query()->where('case_id', $case->id)->sole();
    expect($invoice->amount())->toBe(125_000)
        ->and($invoice->pdf_path)->not->toBeNull()
        ->and(Storage::disk('documents')->exists($invoice->pdf_path))->toBeTrue()
        ->and($invoice->sent_at)->not->toBeNull();

    Notification::assertSentToTimes($contact, InvoiceSent::class, 1);
});

it('815-G2: books accepted 2.000 EUR quote without stages using studio 30 percent deposit fallback (60000/140000)', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [$case, $contact, $quote] = acceptedInquiry815(
        netCents: 200_000,
        vatRate: 0,
        stages: [],
    );

    expect($quote->gross())->toBe(200_000)
        ->and($quote->paymentStages)->toHaveCount(0);

    $response = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => false,
        ]);

    $response->assertOk()
        ->assertJsonPath('steps.calendar.status', 'done')
        ->assertJsonPath('steps.deposit.status', 'done')
        ->assertJsonPath('steps.deposit.amount', 60_000)
        ->assertJsonPath('steps.confirmation.status', 'done');

    $plan = $case->fresh()->paymentPlan()->with('installments')->firstOrFail();
    $amounts = $plan->installments->sortBy('sort_order')->pluck('amount')->map(fn ($v) => (int) $v)->values()->all();

    expect($plan->total)->toBe(200_000)
        ->and($amounts)->toBe([60_000, 140_000]);

    $invoice = Invoice::query()->where('case_id', $case->id)->sole();
    expect($invoice->amount())->toBe(60_000)
        ->and($invoice->sent_at)->not->toBeNull();

    Notification::assertSentToTimes($contact, InvoiceSent::class, 1);
});

it('815-G3: issues no second invoice when accepted quote is already completely free-invoiced', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [$case, , $quote] = acceptedInquiry815(
        netCents: 200_000,
        vatRate: 0,
        stages: [
            ['percent' => 30, 'label' => 'Anzahlung'],
            ['percent' => 70, 'label' => 'Restbetrag'],
        ],
    );
    $item = $quote->items()->sole();

    $this->actingAs($admin, 'staff')->post('/rechnungen', [
        'case_id' => $case->public_id,
        'contact_id' => $case->primaryContact()->public_id,
        'due_on' => '2027-01-15',
        'items' => [[
            'title' => $item->title,
            'quantity' => 1,
            'unit_price' => $item->unit_price,
            'vat_rate' => 0,
            'quote_item_id' => $item->public_id,
        ]],
    ])->assertSessionHasNoErrors();

    expect(Invoice::query()->where('case_id', $case->id)->count())->toBe(1);

    $response = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'create_deposit' => true,
            'send_confirmation' => false,
            'create_decline_drafts' => false,
        ]);

    $response->assertOk()
        ->assertJsonPath('booked', true)
        ->assertJsonPath('steps.calendar.status', 'done')
        ->assertJsonPath('steps.deposit.status', 'skipped')
        ->assertJsonPath('steps.deposit.reason', 'already_billed');

    expect($case->fresh()->isBooked())->toBeTrue()
        ->and(Invoice::query()->where('case_id', $case->id)->count())->toBe(1)
        ->and(PaymentPlan::query()->where('case_id', $case->id)->count())->toBe(0);
});

it('815-V1: shows partial success on SMTP failure and sends once on retry without duplicating booking, invoice, or drafts', function () {
    $admin = staffMember(StaffRole::Admin);
    [$case, $contact] = acceptedInquiry815(
        netCents: 200_000,
        vatRate: 0,
        stages: [
            ['percent' => 30, 'label' => 'Anzahlung'],
            ['percent' => 70, 'label' => 'Restbetrag'],
        ],
    );
    [$competitor] = competingInquiry815();

    $attempts = 0;
    $sent = [];
    $this->app->instance(MailTransport::class, new class($attempts, $sent) extends MailTransport
    {
        public function __construct(private int &$attempts, private array &$sent) {}

        public function sendNow(mixed $notifiable, BaseNotification $notification): void
        {
            $this->attempts++;
            if ($this->attempts === 1) {
                throw new RuntimeException('SMTP connection refused');
            }
            $this->sent[] = [$notifiable->public_id ?? null, $notification::class];
        }
    });

    // First attempt: SMTP fails, everything else succeeds.
    $first = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => true,
        ]);

    $first->assertOk()
        ->assertJsonPath('booked', true)
        ->assertJsonPath('steps.calendar.status', 'done')
        ->assertJsonPath('steps.deposit.status', 'done')
        ->assertJsonPath('steps.confirmation.status', 'failed')
        ->assertJsonPath('steps.confirmation.retryable', true)
        ->assertJsonPath('steps.declineDrafts.status', 'done')
        ->assertJsonPath('steps.declineDrafts.created', 1);

    $invoice = Invoice::query()->where('case_id', $case->id)->sole();
    expect($invoice->sent_at)->toBeNull()
        ->and($sent)->toHaveCount(0);

    // Retry: SMTP now succeeds, nothing is duplicated.
    $retry = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => true,
        ]);

    $retry->assertOk()
        ->assertJsonPath('steps.calendar.status', 'done')
        ->assertJsonPath('steps.calendar.alreadyDone', true)
        ->assertJsonPath('steps.deposit.status', 'done')
        ->assertJsonPath('steps.deposit.alreadyDone', true)
        ->assertJsonPath('steps.confirmation.status', 'done')
        ->assertJsonPath('steps.confirmation.alreadyDone', false)
        ->assertJsonPath('steps.declineDrafts.created', 0)
        ->assertJsonPath('steps.declineDrafts.existing', 1);

    expect(AuditLog::query()->where('event', 'project.booked')->where('project_id', $case->id)->count())->toBe(1)
        ->and(PaymentPlan::query()->where('case_id', $case->id)->count())->toBe(1)
        ->and(Invoice::query()->where('case_id', $case->id)->count())->toBe(1)
        ->and($invoice->fresh()->sent_at)->not->toBeNull()
        ->and(AutomationRun::query()->whereMorphedTo('anchorable', $competitor)->count())->toBe(1)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->toBe([$contact->public_id, InvoiceSent::class]);
});

it('815-V2: creates exactly one awaiting_approval decline draft per competing inquiry and sending it does not close the competitor', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    app(SeedStarterTemplates::class)(StarterTemplateCatalog::onboardingDefaults(), $admin, 'informal');

    [$case] = acceptedInquiry815(netCents: 200_000, vatRate: 0, shootDate: '2027-06-12');
    [$competitor, $competitorContact, $competitorLead] = competingInquiry815(shootDate: '2027-06-12');
    // Second shoot on the same day for the same competitor must still yield only one draft.
    Shoot::factory()->for($competitor, 'case')->create([
        'date' => '2027-06-12',
        'kind' => 'Getting Ready',
        'status' => ShootStatus::Requested->value,
    ]);

    $response = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'create_deposit' => false,
            'send_confirmation' => false,
            'create_decline_drafts' => true,
        ]);

    $response->assertOk()
        ->assertJsonPath('steps.declineDrafts.status', 'done')
        ->assertJsonPath('steps.declineDrafts.created', 1);

    // No decline mail was sent automatically.
    Notification::assertNothingSent();

    $draft = AutomationRun::query()->whereMorphedTo('anchorable', $competitor)->sole();
    expect($draft->status)->toBe(AutomationRunStatus::AwaitingApproval)
        ->and($draft->idempotency_key)->not->toBeEmpty()
        ->and($draft->contact_ids)->toBe([$competitorContact->id])
        ->and($competitor->fresh()->isClosed())->toBeFalse();

    // Repeat booking call does not create a second draft.
    $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'create_deposit' => false,
            'send_confirmation' => false,
            'create_decline_drafts' => true,
        ])
        ->assertOk()
        ->assertJsonPath('steps.declineDrafts.created', 0)
        ->assertJsonPath('steps.declineDrafts.existing', 1);

    expect(AutomationRun::query()->whereMorphedTo('anchorable', $competitor)->count())->toBe(1);

    // Sending the decline draft from Posteingang sends the mail, but does NOT close the competing inquiry.
    $this->actingAs($admin, 'staff')
        ->post("/posteingang/entwuerfe/{$draft->public_id}/versenden", [
            'subject' => $draft->subject,
            'message' => $draft->body,
        ])
        ->assertRedirect('/posteingang/entwuerfe');

    expect($draft->fresh()->status)->toBe(AutomationRunStatus::Sent)
        ->and($competitor->fresh()->closed_at)->toBeNull()
        ->and($competitorLead->fresh()->isLost())->toBeFalse();
});

it('815-V3: sends no duplicate booking confirmation alongside active workflow node danke', function () {
    config(['automation.workflow_auto_send' => true]);
    Notification::fake();
    app(SeedWorkflowTemplates::class)();
    WorkflowDefinition::query()->where('key', 'buchung')->update(['mode' => WorkflowMode::Automatic->value]);

    $admin = staffMember(StaffRole::Admin);
    [$case, $contact] = acceptedInquiry815(
        netCents: 200_000,
        vatRate: 0,
        stages: [
            ['percent' => 30, 'label' => 'Anzahlung'],
            ['percent' => 70, 'label' => 'Restbetrag'],
        ],
    );

    $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => false,
        ])
        ->assertOk()
        ->assertJsonPath('steps.confirmation.status', 'done');

    // Client received exactly ONE confirmation mail (InvoiceSent), never a second AutomationReminder from node `danke`.
    Notification::assertSentToTimes($contact, InvoiceSent::class, 1);
    expect(Notification::sent($contact, AutomationReminder::class))->toHaveCount(0);

    // The buchung workflow still ran, skipped `danke`, and created the follow-up tasks (`buchen`, `vertrag`).
    $run = WorkflowRun::query()->where('case_id', $case->id)->sole();
    $dankeLog = $run->logs()->where('node_id', 'danke')->sole();
    expect($dankeLog->result)->toBe(WorkflowStepResult::Skipped)
        ->and($case->tasks()->where('title', 'Buchung im Projekt bestätigen')->exists())->toBeTrue();
});

it('815-NO-RULE: disables deposit selection with hint when neither quote stages nor studio percentage exist, while booking still succeeds', function () {
    Notification::fake();
    app(UpdateStudioSetting::class)('deposit_percentage', 0, null);
    $admin = staffMember(StaffRole::Admin);
    [$case] = acceptedInquiry815(netCents: 200_000, vatRate: 0, stages: []);

    $props = $this->actingAs($admin, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['booking']['deposit']['selectable'])->toBeFalse()
        ->and($props['booking']['deposit']['reason'])->toBe('no_deposit_rule');

    $response = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'create_deposit' => true,
            'send_confirmation' => false,
            'create_decline_drafts' => false,
        ]);

    $response->assertOk()
        ->assertJsonPath('booked', true)
        ->assertJsonPath('steps.calendar.status', 'done')
        ->assertJsonPath('steps.deposit.status', 'skipped')
        ->assertJsonPath('steps.deposit.reason', 'no_deposit_rule');

    expect($case->fresh()->isBooked())->toBeTrue()
        ->and(PaymentPlan::query()->where('case_id', $case->id)->count())->toBe(0)
        ->and(Invoice::query()->where('case_id', $case->id)->count())->toBe(0);
});

it('815-IDEMP: creates nothing twice on double click / repeated submit', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [$case, $contact] = acceptedInquiry815(
        netCents: 200_000,
        vatRate: 0,
        stages: [
            ['percent' => 30, 'label' => 'Anzahlung'],
            ['percent' => 70, 'label' => 'Restbetrag'],
        ],
    );
    [$competitor] = competingInquiry815();

    $payload = [
        'create_deposit' => true,
        'send_confirmation' => true,
        'create_decline_drafts' => true,
    ];

    $first = $this->actingAs($admin, 'staff')->postJson("/anfragen/{$case->public_id}/buchen", $payload);
    $second = $this->actingAs($admin, 'staff')->postJson("/anfragen/{$case->public_id}/buchen", $payload);

    $first->assertOk()
        ->assertJsonPath('steps.calendar.status', 'done')
        ->assertJsonPath('steps.deposit.status', 'done')
        ->assertJsonPath('steps.confirmation.status', 'done')
        ->assertJsonPath('steps.declineDrafts.created', 1);

    $second->assertOk()
        ->assertJsonPath('steps.calendar.alreadyDone', true)
        ->assertJsonPath('steps.deposit.alreadyDone', true)
        ->assertJsonPath('steps.confirmation.alreadyDone', true)
        ->assertJsonPath('steps.declineDrafts.created', 0)
        ->assertJsonPath('steps.declineDrafts.existing', 1);

    expect(AuditLog::query()->where('event', 'project.booked')->where('project_id', $case->id)->count())->toBe(1)
        ->and(PaymentPlan::query()->where('case_id', $case->id)->count())->toBe(1)
        ->and(PaymentInstallment::query()->count())->toBe(2)
        ->and(Invoice::query()->where('case_id', $case->id)->count())->toBe(1)
        ->and(AutomationRun::query()->whereMorphedTo('anchorable', $competitor)->count())->toBe(1);

    Notification::assertSentToTimes($contact, InvoiceSent::class, 1);
});

it('815-READINESS: blocks deposit invoice without consuming a number when studio invoice data is missing, while calendar booking succeeds', function () {
    Notification::fake();
    StudioSettings::query()->update(['bank_iban' => null, 'tax_number' => null, 'vat_id' => null]);
    Cache::store('redis')->flush();
    StudioSettings::forgetCurrent();

    $admin = staffMember(StaffRole::Admin);
    [$case] = acceptedInquiry815(
        netCents: 200_000,
        vatRate: 0,
        stages: [
            ['percent' => 30, 'label' => 'Anzahlung'],
            ['percent' => 70, 'label' => 'Restbetrag'],
        ],
    );

    $props = $this->actingAs($admin, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['booking']['deposit']['selectable'])->toBeFalse()
        ->and($props['booking']['deposit']['reason'])->toBe('missing_invoice_data')
        ->and($props['booking']['deposit']['missingInvoiceData'])->toContain('bank_iban', 'tax_number');

    $response = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'create_deposit' => true,
            'send_confirmation' => false,
            'create_decline_drafts' => false,
        ]);

    $response->assertOk()
        ->assertJsonPath('booked', true)
        ->assertJsonPath('steps.calendar.status', 'done')
        ->assertJsonPath('steps.deposit.status', 'blocked')
        ->assertJsonPath('steps.deposit.reason', 'missing_invoice_data');

    expect($case->fresh()->isBooked())->toBeTrue()
        ->and(Invoice::query()->count())->toBe(0);
});

it('815-AUTH: forbids non-admin staff roles from booking via /anfragen/{case}/buchen', function (StaffRole $role) {
    $staff = staffMember($role);
    [$case] = acceptedInquiry815(netCents: 200_000, vatRate: 0);

    $this->actingAs($staff, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => true,
        ])
        ->assertForbidden();

    expect($case->fresh()->isBooked())->toBeFalse()
        ->and(Invoice::query()->count())->toBe(0);
})->with([
    'manager' => StaffRole::Manager,
    'contributor' => StaffRole::Contributor,
    'reader' => StaffRole::Reader,
]);

it('815-CLIENT-ACCEPT: does not auto-book on client acceptance via portal or share link and shows accepted inquiry as open in studio', function (ContractMode $mode) {
    Notification::fake();
    StudioSettings::query()->update(['contract_mode' => $mode->value]);
    Cache::store('redis')->flush();
    StudioSettings::forgetCurrent();

    $case = ClientCase::factory()->create(['portal_visible' => true, 'name' => 'Hochzeit Portal']);
    $contact = Contact::factory()->create(['email' => fake()->unique()->safeEmail()]);
    $case->attachContact($contact, CaseContactRole::Primary);
    Lead::factory()->for($case, 'case')->atStage(LeadStage::QuoteSent)->create();
    Shoot::factory()->for($case, 'case')->primary()->create(['date' => '2027-07-03', 'status' => ShootStatus::Requested->value]);
    $quote = Quote::factory()->for($case, 'case')->create([
        'status' => QuoteStatus::Sent,
        'sent_at' => now(),
        'valid_until' => now()->addDays(14),
        'recipient_contact_id' => $contact->id,
        'net' => 200_000,
        'total' => 200_000,
    ]);

    useSurface(Surface::PORTAL);
    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$case->public_id}/angebot/annehmen", ['signature' => 'Anna Beispiel'])
        ->assertRedirect();

    expect($quote->fresh()->status)->toBe(QuoteStatus::Accepted)
        ->and($case->fresh()->isBooked())->toBeFalse()
        ->and($case->lead->fresh()->stage->key)->toBe(LeadStage::QuoteAccepted->value);

    // Also verify share link acceptance does not auto-book.
    $shareCase = ClientCase::factory()->create(['portal_visible' => false, 'name' => 'Hochzeit Teilen']);
    $shareContact = Contact::factory()->create(['email' => fake()->unique()->safeEmail()]);
    $shareCase->attachContact($shareContact, CaseContactRole::Primary);
    Lead::factory()->for($shareCase, 'case')->atStage(LeadStage::QuoteSent)->create();
    $shareQuote = Quote::factory()->for($shareCase, 'case')->create([
        'status' => QuoteStatus::Sent,
        'sent_at' => now(),
        'valid_until' => now()->addDays(14),
        'recipient_contact_id' => $shareContact->id,
        'net' => 150_000,
        'total' => 150_000,
    ]);

    $this->post("/angebot/{$shareQuote->share_token}/teilen/annehmen", ['signature' => 'Ben Beispiel'])
        ->assertRedirect();

    expect($shareQuote->fresh()->status)->toBe(QuoteStatus::Accepted)
        ->and($shareCase->fresh()->isBooked())->toBeFalse();

    // Visible in studio as open accepted inquiry with booking preview.
    useSurface(Surface::ADMIN);
    $admin = staffMember(StaffRole::Admin);

    $boardProps = $this->actingAs($admin, 'staff')
        ->get('/anfragen')
        ->assertOk()
        ->viewData('page')['props'];

    $acceptedGroup = collect($boardProps['groups'])->firstWhere('key', 'angenommen');
    expect(collect($acceptedGroup['rows'])->pluck('id'))->toContain($case->public_id, $shareCase->public_id);

    $showProps = $this->actingAs($admin, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($showProps['booking']['quoteId'])->toBe($quote->public_id);
})->with([
    'off' => ContractMode::Off,
    'on_demand' => ContractMode::OnDemand,
    'always' => ContractMode::Always,
]);

it('815-PDF-ORDER: never sends deposit mail when PDF rendering fails, and sends after PDF renders on retry', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [$case, $contact] = acceptedInquiry815(
        netCents: 200_000,
        vatRate: 0,
        stages: [
            ['percent' => 30, 'label' => 'Anzahlung'],
            ['percent' => 70, 'label' => 'Restbetrag'],
        ],
    );

    $calls = 0;
    $mock = $this->mock(GotenbergClient::class);
    $mock->shouldReceive('htmlToPdf')->andReturnUsing(function () use (&$calls) {
        $calls++;
        if ($calls <= 2) {
            throw new RuntimeException('Gotenberg unavailable');
        }

        return '%PDF-1.4-rendered-after-retry';
    });

    // First attempt: render fails -> no mail sent!
    $first = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => false,
        ]);

    $first->assertOk()
        ->assertJsonPath('steps.calendar.status', 'done')
        ->assertJsonPath('steps.deposit.status', 'done')
        ->assertJsonPath('steps.confirmation.status', 'failed')
        ->assertJsonPath('steps.confirmation.reason', 'pdf_unavailable')
        ->assertJsonPath('steps.confirmation.retryable', true);

    $invoice = Invoice::query()->where('case_id', $case->id)->sole();
    expect($invoice->sent_at)->toBeNull();
    Notification::assertNothingSent();

    // Retry: Gotenberg succeeds -> PDF written, then mail sent with PDF!
    $retry = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => false,
        ]);

    $retry->assertOk()
        ->assertJsonPath('steps.confirmation.status', 'done');

    $invoice->refresh();
    expect($invoice->pdf_path)->not->toBeNull()
        ->and(Storage::disk('documents')->exists($invoice->pdf_path))->toBeTrue()
        ->and($invoice->sent_at)->not->toBeNull();
    Notification::assertSentToTimes($contact, InvoiceSent::class, 1);
});

it('815-OPTIONAL: keeps calendar mandatory while allowing deposit, confirmation, and decline drafts to be deselected', function () {
    config(['automation.workflow_auto_send' => true]);
    Notification::fake();
    app(SeedWorkflowTemplates::class)();
    WorkflowDefinition::query()->where('key', 'buchung')->update(['mode' => WorkflowMode::Automatic->value]);

    $admin = staffMember(StaffRole::Admin);
    [$case, , , $shoot] = acceptedInquiry815(netCents: 200_000, vatRate: 0, stages: [
        ['percent' => 30, 'label' => 'Anzahlung'],
        ['percent' => 70, 'label' => 'Restbetrag'],
    ]);
    [$competitor] = competingInquiry815();

    $response = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'create_deposit' => false,
            'send_confirmation' => false,
            'create_decline_drafts' => false,
        ]);

    $response->assertOk()
        ->assertJsonPath('booked', true)
        ->assertJsonPath('steps.calendar.status', 'done')
        ->assertJsonPath('steps.deposit.status', 'skipped')
        ->assertJsonPath('steps.deposit.reason', 'deselected')
        ->assertJsonPath('steps.confirmation.status', 'skipped')
        ->assertJsonPath('steps.confirmation.reason', 'deselected')
        ->assertJsonPath('steps.declineDrafts.status', 'skipped')
        ->assertJsonPath('steps.declineDrafts.reason', 'deselected');

    expect($case->fresh()->isBooked())->toBeTrue()
        ->and($shoot->fresh()->status->key)->toBe(ShootStatus::Booked->value)
        ->and(Invoice::query()->count())->toBe(0)
        ->and(AutomationRun::query()->whereMorphedTo('anchorable', $competitor)->count())->toBe(0);

    // No confirmation mail was sent, not even by the active buchung workflow.
    Notification::assertNothingSent();
});

it('815-CONTRACT: handles ContractMode::Always without deadlock and flags contractRequired for post-booking contract creation', function () {
    Notification::fake();
    StudioSettings::query()->update(['contract_mode' => ContractMode::Always->value]);
    Cache::store('redis')->flush();
    StudioSettings::forgetCurrent();

    $admin = staffMember(StaffRole::Admin);
    [$case] = acceptedInquiry815(netCents: 200_000, vatRate: 0);

    $props = $this->actingAs($admin, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['booking']['contractRequired'])->toBeTrue();

    $response = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'create_deposit' => false,
            'send_confirmation' => false,
            'create_decline_drafts' => false,
        ]);

    $response->assertOk()
        ->assertJsonPath('booked', true)
        ->assertJsonPath('contractRequired', true)
        ->assertJsonPath('contractHref', "/auftraege/{$case->public_id}/vertrag");
});

it('815-CONFLICT-PREVIEW: surfaces an already-booked day and competing inquiries in booking preview before booking', function () {
    $admin = staffMember(StaffRole::Admin);
    [$case] = acceptedInquiry815(netCents: 200_000, vatRate: 0, shootDate: '2027-08-14');

    $bookedProject = ClientCase::factory()->booked()->create(['name' => 'Bereits gebuchte Hochzeit']);
    Lead::factory()->for($bookedProject, 'case')->atStage(LeadStage::Booked)->create();
    Shoot::factory()->for($bookedProject, 'case')->primary()->create([
        'date' => '2027-08-14',
        'status' => ShootStatus::Booked->value,
    ]);

    [$competitor] = competingInquiry815(shootDate: '2027-08-14', name: 'Konkurrenz Eva & Finn');

    $props = $this->actingAs($admin, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['booking']['alreadyBookedConflicts'])->toHaveCount(1)
        ->and($props['booking']['alreadyBookedConflicts'][0]['projectId'])->toBe($bookedProject->public_id)
        ->and($props['booking']['competingInquiries'])->toHaveCount(1)
        ->and($props['booking']['competingInquiries'][0]['id'])->toBe($competitor->public_id);
});

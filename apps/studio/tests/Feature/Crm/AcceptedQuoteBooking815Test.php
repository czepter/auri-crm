<?php

use App\Automation\Actions\DraftCompetingInquiryDeclines;
use App\Automation\Actions\SeedWorkflowTemplates;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Automation\Notifications\AutomationReminder;
use App\Crm\Actions\BookCase;
use App\Crm\Enums\BookedVia;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadOutcome;
use App\Crm\Enums\LeadStage;
use App\Crm\Enums\ShootStatus;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Crm\Notifications\BookingConfirmed;
use App\Documents\Actions\SeedStarterTemplates;
use App\Documents\Support\StarterTemplateCatalog;
use App\Enums\Capability;
use App\Enums\ContractMode;
use App\Enums\StaffRole;
use App\Integration\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\User;
use App\Notifications\Transports\MailTransport;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Jobs\RenderInvoiceJob;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Notifications\InvoiceSent;
use App\Payments\Support\InvoicePaymentRule;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Privacy\Actions\ExportContactDsgvoData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuotePaymentStage;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\GotenbergClient;
use App\Support\LiveUpdate;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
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
            'tax_category' => 'zero',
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

    expect(AuditLog::query()->where('event', 'project.booked')->where('case_id', $case->id)->count())->toBe(1)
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

    expect(AuditLog::query()->where('event', 'project.booked')->where('case_id', $case->id)->count())->toBe(1)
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
        if ($calls === 1) {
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

// ---------- Review 815: Blocker / Hoch / Mittel + Nachbarfälle ----------

it('815-F2-MERCURE: preserves partial booking failure and retry options on /auftraege/{case} after Mercure live-reload redirect and non-JSON submit', function () {
    config([
        'services.mercure.url' => 'http://hub/.well-known/mercure',
        'services.mercure.publisher_key' => 'publisher-key',
        'services.mercure.subscriber_key' => 'subscriber-key',
        'services.mercure.public_url' => '/hub',
    ]);
    Http::fake(['http://hub/.well-known/mercure' => Http::response('ok', 200)]);

    $admin = staffMember(StaffRole::Admin);
    [$case, $contact, $quote] = acceptedInquiry815(
        netCents: 200_000,
        vatRate: 0,
        stages: [
            ['percent' => 30, 'label' => 'Anzahlung'],
            ['percent' => 70, 'label' => 'Restbetrag'],
        ],
    );

    $attempts = 0;
    $this->app->instance(MailTransport::class, new class($attempts) extends MailTransport
    {
        public function __construct(private int &$attempts) {}

        public function sendNow(mixed $notifiable, BaseNotification $notification): void
        {
            $this->attempts++;
            if ($this->attempts === 1) {
                throw new RuntimeException('SMTP timeout');
            }
        }
    });

    // Step 3 fails during JSON submit while Mercure is active.
    $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'quote_id' => $quote->public_id,
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => false,
        ])
        ->assertOk()
        ->assertJsonPath('steps.confirmation.status', 'failed')
        ->assertJsonPath('steps.confirmation.retryable', true)
        ->assertJsonPath('options.quote_id', $quote->public_id)
        ->assertJsonPath('options.create_deposit', true)
        ->assertJsonPath('options.send_confirmation', true)
        ->assertJsonPath('options.create_decline_drafts', false);

    Http::assertSent(fn (HttpRequest $req) => $req['topic'] === LiveUpdate::topic());

    // Mercure triggers a reload of /anfragen/{case}, which redirects to /auftraege/{case}.
    $this->actingAs($admin, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertRedirect("/auftraege/{$case->public_id}");

    // On /auftraege/{case}, bookingResult MUST still carry the failed step + retry options.
    $projectPage = $this->actingAs($admin, 'staff')
        ->get("/auftraege/{$case->public_id}")
        ->assertOk()
        ->viewData('page');

    expect($projectPage['props']['bookingResult'])->not->toBeNull()
        ->and($projectPage['props']['bookingResult']['steps']['calendar']['status'])->toBe('done')
        ->and($projectPage['props']['bookingResult']['steps']['deposit']['status'])->toBe('done')
        ->and($projectPage['props']['bookingResult']['steps']['confirmation']['status'])->toBe('failed')
        ->and($projectPage['props']['bookingResult']['steps']['confirmation']['retryable'])->toBeTrue()
        ->and($projectPage['props']['bookingResult']['options']['create_deposit'])->toBeTrue()
        ->and($projectPage['props']['bookingResult']['options']['send_confirmation'])->toBeTrue();

    // Retry succeeds -> clears persisted partial-error state on subsequent page load.
    $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", $projectPage['props']['bookingResult']['options'])
        ->assertOk()
        ->assertJsonPath('steps.confirmation.status', 'done');

    $afterRetry = $this->actingAs($admin, 'staff')
        ->get("/auftraege/{$case->public_id}")
        ->assertOk()
        ->viewData('page');

    expect($afterRetry['props']['bookingResult'])->toBeNull();

    // Non-JSON form POST redirects to /auftraege/{case} and exposes flashed bookingResult.
    [$formCase, , $formQuote] = acceptedInquiry815(netCents: 150_000, vatRate: 0, name: 'Formular-Buchung');
    $this->actingAs($admin, 'staff')
        ->post("/anfragen/{$formCase->public_id}/buchen", [
            'quote_id' => $formQuote->public_id,
            'create_deposit' => false,
            'send_confirmation' => false,
            'create_decline_drafts' => false,
        ])
        ->assertRedirect("/auftraege/{$formCase->public_id}");

    $formProject = $this->actingAs($admin, 'staff')
        ->get("/auftraege/{$formCase->public_id}")
        ->assertOk()
        ->viewData('page');

    expect($formProject['props']['bookingResult']['steps']['calendar']['status'])->toBe('done');
});

it('815-F3-DEPOSIT-BLOCKED: does not send BookingConfirmed when requested deposit is blocked by missing invoice data, and sends InvoiceSent after fixing settings', function () {
    Notification::fake();
    StudioSettings::query()->update(['bank_iban' => null, 'tax_number' => null, 'vat_id' => null]);
    Cache::store('redis')->flush();
    StudioSettings::forgetCurrent();

    $admin = staffMember(StaffRole::Admin);
    [$case, $contact, $quote] = acceptedInquiry815(
        netCents: 200_000,
        vatRate: 0,
        stages: [
            ['percent' => 30, 'label' => 'Anzahlung'],
            ['percent' => 70, 'label' => 'Restbetrag'],
        ],
    );

    $first = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'quote_id' => $quote->public_id,
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => false,
        ]);

    $first->assertOk()
        ->assertJsonPath('steps.calendar.status', 'done')
        ->assertJsonPath('steps.deposit.status', 'blocked')
        ->assertJsonPath('steps.deposit.reason', 'missing_invoice_data')
        ->assertJsonPath('steps.deposit.retryable', false)
        ->assertJsonPath('steps.confirmation.status', 'blocked')
        ->assertJsonPath('steps.confirmation.reason', 'deposit_blocked');

    Notification::assertNothingSent();
    expect(AuditLog::query()->where('case_id', $case->id)->where('event', 'project.booking_confirmation_sent')->exists())->toBeFalse();

    // Admin completes invoice profile settings and retries.
    StudioSettings::query()->update([
        'bank_iban' => 'DE89370400440532013000',
        'tax_number' => '22/123/45678',
    ]);
    Cache::store('redis')->flush();
    StudioSettings::forgetCurrent();

    $retry = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'quote_id' => $quote->public_id,
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => false,
        ]);

    $retry->assertOk()
        ->assertJsonPath('steps.calendar.alreadyDone', true)
        ->assertJsonPath('steps.deposit.status', 'done')
        ->assertJsonPath('steps.deposit.alreadyDone', false)
        ->assertJsonPath('steps.confirmation.status', 'done')
        ->assertJsonPath('steps.confirmation.alreadyDone', false);

    $invoice = Invoice::query()->where('case_id', $case->id)->sole();
    expect($invoice->sent_at)->not->toBeNull();

    Notification::assertSentTo($contact, InvoiceSent::class, function (InvoiceSent $mail) use ($contact) {
        $message = $mail->toMail($contact);

        return count($message->rawAttachments) === 1
            && $message->rawAttachments[0]['data'] === '%PDF-1.4-test-invoice';
    });
    Notification::assertNotSentTo($contact, BookingConfirmed::class);
});

it('815-F3-DEPOSIT-FAILED: marks failed deposit as retryable without sending BookingConfirmed, and sends InvoiceSent on retry', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [$case, $contact, $quote] = acceptedInquiry815(
        netCents: 200_000,
        vatRate: 0,
        stages: [
            ['percent' => 30, 'label' => 'Anzahlung'],
            ['percent' => 70, 'label' => 'Restbetrag'],
        ],
    );

    $realIssueInvoice = app(IssueInvoice::class);
    $failOnce = true;
    $this->app->instance(IssueInvoice::class, new class($realIssueInvoice, $failOnce) extends IssueInvoice
    {
        public function __construct(private readonly IssueInvoice $real, private bool &$failOnce) {}

        public function __invoke(iterable|PaymentInstallment $installments, ?User $actor = null, array $texts = [], bool $dispatchRender = true): Invoice
        {
            if ($this->failOnce) {
                $this->failOnce = false;
                throw new RuntimeException('Transient numbering failure');
            }

            return ($this->real)($installments, $actor, $texts, $dispatchRender);
        }
    });

    $first = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'quote_id' => $quote->public_id,
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => false,
        ]);

    $first->assertOk()
        ->assertJsonPath('steps.calendar.status', 'done')
        ->assertJsonPath('steps.deposit.status', 'failed')
        ->assertJsonPath('steps.deposit.retryable', true)
        ->assertJsonPath('steps.confirmation.status', 'blocked')
        ->assertJsonPath('steps.confirmation.reason', 'deposit_failed');

    Notification::assertNothingSent();
    expect(AuditLog::query()->where('case_id', $case->id)->where('event', 'project.booking_confirmation_sent')->exists())->toBeFalse();

    // Retry delegates to real IssueInvoice.
    $retry = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'quote_id' => $quote->public_id,
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => false,
        ]);

    $retry->assertOk()
        ->assertJsonPath('steps.deposit.status', 'done')
        ->assertJsonPath('steps.confirmation.status', 'done');

    $invoice = Invoice::query()->where('case_id', $case->id)->sole();
    expect($invoice->sent_at)->not->toBeNull();
    Notification::assertSentToTimes($contact, InvoiceSent::class, 1);
    Notification::assertNotSentTo($contact, BookingConfirmed::class);
});

it('815-F4-TOMAIL: executes BookingConfirmed::toMail with starter template and fallback, executes InvoiceSent::toMail with real PDF attachment, and removes dead BookOnClientAcceptance', function () {
    expect(class_exists('App\\Crm\\Actions\\BookOnClientAcceptance'))->toBeFalse();

    Notification::fake();
    $admin = staffMember(StaffRole::Admin);

    // 1. BookingConfirmed without starter template (fallback) + portal_visible = true
    [$caseFallback, $contactFallback, $quoteFallback] = acceptedInquiry815(netCents: 200_000, vatRate: 0, name: 'Hochzeit Fallback');

    $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$caseFallback->public_id}/buchen", [
            'quote_id' => $quoteFallback->public_id,
            'create_deposit' => false,
            'send_confirmation' => true,
            'create_decline_drafts' => false,
        ])
        ->assertOk()
        ->assertJsonPath('steps.confirmation.status', 'done');

    Notification::assertSentTo($contactFallback, BookingConfirmed::class, function (BookingConfirmed $mail) use ($contactFallback, $caseFallback) {
        $message = $mail->toMail($contactFallback);
        $html = (string) $message->render();

        return $message->subject === "Buchungsbestätigung: {$caseFallback->name}"
            && str_contains($html, '12.06.2027')
            && str_contains($html, $caseFallback->name)
            && str_contains($html, "/projekte/{$caseFallback->public_id}");
    });

    // 2. BookingConfirmed with seeded starter template "Buchung bestätigt"
    app(SeedStarterTemplates::class)(StarterTemplateCatalog::onboardingDefaults(), $admin, 'informal');
    [$caseTemplate, $contactTemplate, $quoteTemplate] = acceptedInquiry815(netCents: 200_000, vatRate: 0, name: 'Hochzeit Vorlage');

    $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$caseTemplate->public_id}/buchen", [
            'quote_id' => $quoteTemplate->public_id,
            'create_deposit' => false,
            'send_confirmation' => true,
            'create_decline_drafts' => false,
        ])
        ->assertOk()
        ->assertJsonPath('steps.confirmation.status', 'done');

    Notification::assertSentTo($contactTemplate, BookingConfirmed::class, function (BookingConfirmed $mail) use ($contactTemplate, $caseTemplate) {
        $message = $mail->toMail($contactTemplate);
        $html = (string) $message->render();

        return str_contains($html, 'Vorher melde ich mich rechtzeitig zur Abstimmung.')
            && str_contains($html, $caseTemplate->name);
    });

    // 3. InvoiceSent real toMail() attaches the rendered PDF bytes
    [$caseInvoice, $contactInvoice, $quoteInvoice] = acceptedInquiry815(
        netCents: 200_000,
        vatRate: 0,
        stages: [
            ['percent' => 30, 'label' => 'Anzahlung'],
            ['percent' => 70, 'label' => 'Restbetrag'],
        ],
        name: 'Hochzeit PDF-Mail',
    );

    $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$caseInvoice->public_id}/buchen", [
            'quote_id' => $quoteInvoice->public_id,
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => false,
        ])
        ->assertOk()
        ->assertJsonPath('steps.confirmation.status', 'done');

    Notification::assertSentTo($contactInvoice, InvoiceSent::class, function (InvoiceSent $mail) use ($contactInvoice) {
        $message = $mail->toMail($contactInvoice);
        $html = (string) $message->render();

        return count($message->rawAttachments) === 1
            && $message->rawAttachments[0]['data'] === '%PDF-1.4-test-invoice'
            && str_ends_with($message->rawAttachments[0]['name'], '.pdf')
            && str_contains($html, '600,00');
    });
});

it('815-F7A-DECLINE-FAIL: catches Step 4 exception as retryable partial failure instead of HTTP 500 and creates draft on retry', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [$case, , $quote] = acceptedInquiry815(netCents: 200_000, vatRate: 0, shootDate: '2027-06-12');
    [$competitor] = competingInquiry815(shootDate: '2027-06-12');

    $realDeclines = app(DraftCompetingInquiryDeclines::class);
    $failOnce = true;
    $this->app->instance(DraftCompetingInquiryDeclines::class, new class($realDeclines, $failOnce) extends DraftCompetingInquiryDeclines
    {
        public function __construct(private readonly DraftCompetingInquiryDeclines $real, private bool &$failOnce) {}

        public function __invoke(ClientCase $bookedCase): array
        {
            if ($this->failOnce) {
                $this->failOnce = false;
                throw new RuntimeException('Draft store unavailable');
            }

            return ($this->real)($bookedCase);
        }
    });

    $first = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'quote_id' => $quote->public_id,
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => true,
        ]);

    $first->assertOk()
        ->assertJsonPath('booked', true)
        ->assertJsonPath('steps.calendar.status', 'done')
        ->assertJsonPath('steps.deposit.status', 'done')
        ->assertJsonPath('steps.confirmation.status', 'done')
        ->assertJsonPath('steps.declineDrafts.status', 'failed')
        ->assertJsonPath('steps.declineDrafts.retryable', true);

    expect(AutomationRun::query()->whereMorphedTo('anchorable', $competitor)->count())->toBe(0);

    // Retry delegates to real action -> creates the draft without duplicating earlier steps.
    $retry = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'quote_id' => $quote->public_id,
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => true,
        ]);

    $retry->assertOk()
        ->assertJsonPath('steps.calendar.alreadyDone', true)
        ->assertJsonPath('steps.deposit.alreadyDone', true)
        ->assertJsonPath('steps.confirmation.alreadyDone', true)
        ->assertJsonPath('steps.declineDrafts.status', 'done')
        ->assertJsonPath('steps.declineDrafts.created', 1);

    expect(Invoice::query()->where('case_id', $case->id)->count())->toBe(1)
        ->and(AutomationRun::query()->whereMorphedTo('anchorable', $competitor)->count())->toBe(1);
});

it('815-F7B-SECONDARY-DATE: names the colliding secondary shoot date instead of the free primary date in preview and decline draft', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    app(SeedStarterTemplates::class)(StarterTemplateCatalog::onboardingDefaults(), $admin, 'informal');

    [$case, , $quote] = acceptedInquiry815(netCents: 200_000, vatRate: 0, shootDate: '2027-06-12');
    [$competitor] = competingInquiry815(shootDate: '2027-06-10', name: 'Zweitshooting-Konkurrenz');
    // Secondary shoot collides on 2027-06-12 while primary shoot on 2027-06-10 is free.
    Shoot::factory()->for($competitor, 'case')->create([
        'date' => '2027-06-12',
        'kind' => 'Standesamt',
        'status' => ShootStatus::Requested->value,
    ]);

    $props = $this->actingAs($admin, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['booking']['competingInquiries'][0]['date'])->toBe('2027-06-12');

    $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'quote_id' => $quote->public_id,
            'create_deposit' => false,
            'send_confirmation' => false,
            'create_decline_drafts' => true,
        ])
        ->assertOk()
        ->assertJsonPath('steps.declineDrafts.created', 1);

    $draft = AutomationRun::query()->whereMorphedTo('anchorable', $competitor)->sole();
    expect($draft->subject)->toContain('12.06.2027')
        ->and($draft->subject)->not->toContain('10.06.2027')
        ->and($draft->body)->toContain('12.06.2027')
        ->and($draft->body)->not->toContain('10.06.2027');
});

it('815-F7C-DSGVO: marks deposit unselectable and blocked for DSGVO-erased primary contact, and covers decline drafts in DSGVO export and erasure', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [$case, $contact, $quote] = acceptedInquiry815(
        netCents: 200_000,
        vatRate: 0,
        stages: [
            ['percent' => 30, 'label' => 'Anzahlung'],
            ['percent' => 70, 'label' => 'Restbetrag'],
        ],
        shootDate: '2027-09-18',
    );
    [$competitor, $competitorContact] = competingInquiry815(shootDate: '2027-09-18', name: 'DSGVO-Konkurrenz');

    // Erase primary contact before booking.
    $contact->forceFill(['dsgvo_erased_at' => now(), 'email' => null])->save();

    $props = $this->actingAs($admin, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['booking']['deposit']['selectable'])->toBeFalse()
        ->and($props['booking']['deposit']['reason'])->toBe('recipient_erased')
        ->and($props['booking']['confirmation']['selectable'])->toBeFalse();

    $response = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'quote_id' => $quote->public_id,
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => true,
        ]);

    $response->assertOk()
        ->assertJsonPath('booked', true)
        ->assertJsonPath('steps.calendar.status', 'done')
        ->assertJsonPath('steps.deposit.status', 'blocked')
        ->assertJsonPath('steps.deposit.reason', 'recipient_erased')
        ->assertJsonPath('steps.deposit.retryable', false)
        ->assertJsonPath('steps.confirmation.status', 'blocked')
        ->assertJsonPath('steps.declineDrafts.created', 1);

    expect(Invoice::query()->where('case_id', $case->id)->count())->toBe(0);

    // DSGVO export & erasure of the competing inquiry's contact cover the decline draft.
    $draft = AutomationRun::query()->whereMorphedTo('anchorable', $competitor)->sole();
    $export = app(ExportContactDsgvoData::class)($competitorContact);
    expect(collect($export['automation_runs'])->pluck('status')->all())->toContain(AutomationRunStatus::AwaitingApproval->value);

    app(EraseContactDsgvo::class)($competitorContact, $admin);
    expect($draft->fresh())->toBeNull();
});

it('815-F7D-QUOTE-AND-REDIS: requires matching accepted quote_id and renders PDF only once under QUEUE_CONNECTION=redis', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);

    // 1. Inquiry without accepted quote is refused with 422.
    $noQuoteCase = ClientCase::factory()->create(['name' => 'Ohne Angebot']);
    $noQuoteContact = Contact::factory()->create(['email' => fake()->unique()->safeEmail()]);
    $noQuoteCase->attachContact($noQuoteContact, CaseContactRole::Primary);
    Lead::factory()->for($noQuoteCase, 'case')->atStage(LeadStage::New)->create();

    $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$noQuoteCase->public_id}/buchen", [
            'create_deposit' => false,
            'send_confirmation' => false,
            'create_decline_drafts' => false,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['quote_id']);

    // 2. Mismatched quote_id is refused with 422.
    [$case, $contact, $quote] = acceptedInquiry815(
        netCents: 200_000,
        vatRate: 0,
        stages: [
            ['percent' => 30, 'label' => 'Anzahlung'],
            ['percent' => 70, 'label' => 'Restbetrag'],
        ],
    );

    $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'quote_id' => '000000000000000000000000',
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => false,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['quote_id']);

    // 3. Under redis queue + send_confirmation=true: RenderInvoiceJob is NOT doubly queued and Gotenberg runs once.
    config(['queue.default' => 'redis']);
    $queuedRenderJobs = 0;
    Event::listen(JobQueued::class, function (JobQueued $event) use (&$queuedRenderJobs): void {
        if ($event->job instanceof RenderInvoiceJob) {
            $queuedRenderJobs++;
        }
    });

    $gotenbergCalls = 0;
    $this->mock(GotenbergClient::class)
        ->shouldReceive('htmlToPdf')
        ->andReturnUsing(function () use (&$gotenbergCalls) {
            $gotenbergCalls++;

            return '%PDF-1.4-single-render';
        });

    $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'quote_id' => $quote->public_id,
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => false,
        ])
        ->assertOk()
        ->assertJsonPath('steps.deposit.status', 'done')
        ->assertJsonPath('steps.confirmation.status', 'done');

    expect($queuedRenderJobs)->toBe(0)
        ->and($gotenbergCalls)->toBe(1);
    Notification::assertSentToTimes($contact, InvoiceSent::class, 1);

    // 4. Under redis queue + send_confirmation=false: RenderInvoiceJob IS queued asynchronously once.
    [$asyncCase, , $asyncQuote] = acceptedInquiry815(
        netCents: 200_000,
        vatRate: 0,
        stages: [
            ['percent' => 30, 'label' => 'Anzahlung'],
            ['percent' => 70, 'label' => 'Restbetrag'],
        ],
        name: 'Async Render Fall',
    );

    $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$asyncCase->public_id}/buchen", [
            'quote_id' => $asyncQuote->public_id,
            'create_deposit' => true,
            'send_confirmation' => false,
            'create_decline_drafts' => false,
        ])
        ->assertOk()
        ->assertJsonPath('steps.deposit.status', 'done');

    expect($queuedRenderJobs)->toBe(1)
        ->and($gotenbergCalls)->toBe(1);
});

it('815-CLOSED: forbids booking a closed inquiry via /anfragen/{case}/buchen', function () {
    $admin = staffMember(StaffRole::Admin);
    [$case, , $quote] = acceptedInquiry815(netCents: 200_000, vatRate: 0);
    $case->forceFill(['closed_at' => now(), 'close_outcome' => LeadOutcome::Lost])->save();

    $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'quote_id' => $quote->public_id,
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => true,
        ])
        ->assertForbidden();

    expect($case->fresh()->isBooked())->toBeFalse()
        ->and(Invoice::query()->where('case_id', $case->id)->count())->toBe(0);
});

it('815-CONCURRENCY-AND-API: enforces book_project on API, handles concurrent booking cleanly, and produces Stripe-eligible deposit invoice', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [$case, $contact, $quote] = acceptedInquiry815(
        netCents: 200_000,
        vatRate: 0,
        stages: [
            ['percent' => 30, 'label' => 'Anzahlung'],
            ['percent' => 70, 'label' => 'Restbetrag'],
        ],
    );

    // 1. API token without book_project scope (e.g. Manager capabilities) is forbidden on POST /api/cases/{case}/book.
    useSurface(Surface::API);
    $managerToken = ApiToken::factory()->create([
        'scopes' => array_map(fn (Capability $c) => $c->value, StaffRole::Manager->capabilities()),
    ]);
    $managerPlain = $managerToken->createToken($managerToken->name)->plainTextToken;

    $this->withHeader('Authorization', "Bearer {$managerPlain}")
        ->postJson("/api/cases/{$case->public_id}/book")
        ->assertForbidden();

    // 2. Concurrent booking via BookCase (e.g. API/second tab) right before /anfragen/{case}/buchen.
    useSurface(Surface::ADMIN);
    app(BookCase::class)($case, $admin, BookedVia::Manual);

    $response = $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'quote_id' => $quote->public_id,
            'create_deposit' => true,
            'send_confirmation' => true,
            'create_decline_drafts' => false,
        ]);

    $response->assertOk()
        ->assertJsonPath('booked', true)
        ->assertJsonPath('steps.calendar.status', 'done')
        ->assertJsonPath('steps.calendar.alreadyDone', true)
        ->assertJsonPath('steps.deposit.status', 'done')
        ->assertJsonPath('steps.confirmation.status', 'done');

    $invoice = Invoice::query()->where('case_id', $case->id)->sole();
    $depositInstallment = $invoice->installments()->sole();
    expect(AuditLog::query()->where('event', 'project.booked')->where('case_id', $case->id)->count())->toBe(1)
        ->and($case->fresh()->portal_visible)->toBeTrue()
        ->and(InvoicePaymentRule::allowsStripeCheckout($depositInstallment->fresh(['invoice', 'plan'])))->toBeTrue();
});

it('N-2: forbids booking preview endpoint and omits booking preview prop for crewed Contributor, Reader, and Manager', function (StaffRole $role) {
    [$case] = acceptedInquiry815(netCents: 200_000, vatRate: 0, shootDate: '2027-08-14');
    [$competitor] = acceptedInquiry815(netCents: 150_000, vatRate: 0, shootDate: '2027-08-14');

    $user = staffMember($role);

    if ($role === StaffRole::Contributor) {
        CrewAssignment::create([
            'shoot_id' => $case->primaryShoot->id,
            'user_id' => $user->id,
        ]);
    }

    $this->actingAs($user, 'staff')
        ->getJson("/anfragen/{$case->public_id}/buchung-vorschau")
        ->assertForbidden();

    $props = $this->actingAs($user, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['booking'])->toBeNull()
        ->and(json_encode($props['booking']))->not->toContain($competitor->public_id);
})->with([
    'crewed contributor' => StaffRole::Contributor,
    'reader' => StaffRole::Reader,
    'manager' => StaffRole::Manager,
]);

it('T-F13e: preserves bookingResult on /auftraege/{case} after a successful JSON booking and Mercure redirect from /anfragen/{case}', function () {
    Notification::fake();
    $admin = staffMember(StaffRole::Admin);
    [$case, , $quote] = acceptedInquiry815(netCents: 200_000, vatRate: 0);

    $this->actingAs($admin, 'staff')
        ->postJson("/anfragen/{$case->public_id}/buchen", [
            'quote_id' => $quote->public_id,
            'create_deposit' => false,
            'send_confirmation' => false,
            'create_decline_drafts' => false,
        ])
        ->assertOk()
        ->assertJsonPath('booked', true);

    // Mercure reload hits /anfragen/{case} -> redirects to /auftraege/{case}.
    $this->actingAs($admin, 'staff')
        ->get("/anfragen/{$case->public_id}")
        ->assertRedirect("/auftraege/{$case->public_id}");

    $props = $this->actingAs($admin, 'staff')
        ->get("/auftraege/{$case->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['bookingResult'])->not->toBeNull()
        ->and($props['bookingResult']['booked'])->toBeTrue();
});

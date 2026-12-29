<?php

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Notifications\AutomationReminder;
use App\Automation\Notifications\PaymentReminderMail;
use App\Contracts\Models\Contract;
use App\Contracts\Notifications\ContractSent;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\Shoot;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Notifications\NotificationService;
use App\Notifications\Support\NotificationPreferences;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Payments\Notifications\InvoiceSent;
use App\Payments\Notifications\PaymentReminder;
use App\Quotes\Models\Quote;
use App\Quotes\Notifications\QuoteSent;
use App\Support\LiveUpdate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function draftedReminder(array $roles = [CaseContactRole::Primary], array $installment = []): array
{
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contacts = collect($roles)->map(function (CaseContactRole $role) use ($project) {
        $contact = Contact::factory()->create();
        $project->attachContact($contact, $role);

        return $contact;
    });

    $installment = invoiced(PaymentInstallment::factory()->create([
        'payment_plan_id' => PaymentPlan::factory()->create(['case_id' => markBooked($project)]),
        'due_on' => now()->subDay()->toDateString(),
        ...$installment,
    ]), now()->subDays(2));

    foreach ($contacts as $contact) {
        $draft = (new PaymentReminder($installment))->draft($contact);
        AutomationRun::query()->create([
            'idempotency_key' => hash('sha256', implode('|', ['legacy-payment-reminder', $installment->getKey(), $contact->getKey()])),
            'anchorable_type' => $installment->getMorphClass(),
            'anchorable_id' => $installment->getKey(),
            'fired_at' => now('UTC'),
            'status' => AutomationRunStatus::AwaitingApproval,
            'subject' => $draft['subject'],
            'body' => $draft['body'],
            'contact_ids' => [$contact->id],
        ]);
    }

    return [$project, $installment, $contacts];
}

it('keeps the payment reminder draft from a contributor who may not manage the plan', function () {
    [$project] = draftedReminder();
    $contributor = staffMember(StaffRole::Contributor);
    CrewAssignment::factory()->for(Shoot::factory()->for($project, 'case')->create())->for($contributor)->create();
    $draft = AutomationRun::sole();

    expect(AutomationRun::awaitingFor($contributor))->toHaveCount(0)
        ->and(AutomationRun::awaitingFor(staffMember(StaffRole::Manager)))->toHaveCount(1);

    $this->actingAs($contributor, 'staff')
        ->post("/posteingang/entwuerfe/{$draft->public_id}/versenden", ['subject' => 'Erinnerung', 'message' => 'Text'])
        ->assertForbidden();
});

it('retires the reminder draft once the rate is paid', function () {
    [, $installment] = draftedReminder();
    $manager = staffMember(StaffRole::Manager);
    $draft = AutomationRun::sole();

    $installment->update(['status' => PaymentInstallmentStatus::Paid]);

    expect(AutomationRun::awaitingFor($manager))->toHaveCount(0);

    $this->actingAs($manager, 'staff')
        ->post("/posteingang/entwuerfe/{$draft->public_id}/versenden", ['subject' => 'Erinnerung', 'message' => 'Text'])
        ->assertForbidden();
});

it('keeps existing reminder drafts untouched across daily runs without adding new ones', function () {
    [, $installment] = draftedReminder();

    $this->travel(5)->days();
    Artisan::call('payments:detect-overdue-installments');

    expect(AutomationRun::count())->toBe(1)
        ->and(AutomationRun::sole()->status)->toBe(AutomationRunStatus::AwaitingApproval);
});

it('drafts one reminder per recipient', function () {
    [, , $contacts] = draftedReminder([CaseContactRole::Partner, CaseContactRole::Payer]);

    expect(AutomationRun::all()->map(fn ($run) => $run->contact_ids)->all())
        ->toEqualCanonicalizing([[$contacts[0]->id], [$contacts[1]->id]]);
});

it('attaches the invoice PDF when the reminder draft is sent', function () {
    Notification::fake();
    Storage::fake('documents');
    [$project, $installment, $contacts] = draftedReminder();

    $invoice = Invoice::create([
        'number' => 'RE-2026-0001',
        'issued_at' => now(),
        'contact_id' => $contacts[0]->id,
        'case_id' => $project->id,
        'pdf_path' => 'invoices/re-2026-0001.pdf',
    ]);
    Storage::disk('documents')->put($invoice->pdf_path, 'pdf');
    $installment->update(['invoice_id' => $invoice->id]);

    $this->actingAs(staffMember(StaffRole::Manager), 'staff')
        ->post('/posteingang/entwuerfe/'.AutomationRun::sole()->public_id.'/versenden', ['subject' => 'Erinnerung', 'message' => 'Text']);

    Notification::assertSentTo($contacts[0], PaymentReminderMail::class, fn (PaymentReminderMail $mail) => count($mail->toMail($contacts[0])->rawAttachments) === 1);
});

it('swaps the payments address for the invoice link in the mail only', function () {
    Notification::fake();
    [$project, $installment, $contacts] = draftedReminder();
    StudioSettings::current()->update(['portal_payment_status_enabled' => true]);

    $invoice = Invoice::create(['number' => 'RE-2026-0002', 'issued_at' => now(), 'contact_id' => $contacts[0]->id, 'case_id' => $project->id]);
    $installment->update(['invoice_id' => $invoice->id]);
    $message = "Bitte zahlen:\n\n".config('portal.url')."/projekte/{$project->public_id}/zahlungen";

    $this->actingAs(staffMember(StaffRole::Manager), 'staff')
        ->post('/posteingang/entwuerfe/'.AutomationRun::sole()->public_id.'/versenden', ['subject' => 'Erinnerung', 'message' => $message]);

    Notification::assertSentTo($contacts[0], PaymentReminderMail::class, function (PaymentReminderMail $mail) use ($contacts, $message) {
        $html = implode(' ', array_map('strval', $mail->toMail($contacts[0])->introLines));

        return preg_match('#/link\#[0-9a-f]{64}#', $html) === 1
            && ! str_contains($html, '/zahlungen')
            && $mail->body() === $message;
    });
    expect(ClientDeepLink::where('target', DeepLinkTarget::Invoice->value)->where('target_id', $invoice->public_id)->count())->toBe(1);
});

it('leaves the payments address while the client may not see payments', function () {
    Notification::fake();
    [$project, $installment, $contacts] = draftedReminder();
    StudioSettings::current()->update(['portal_payment_status_enabled' => false]);

    $invoice = Invoice::create(['number' => 'RE-2026-0003', 'issued_at' => now(), 'contact_id' => $contacts[0]->id, 'case_id' => $project->id]);
    $installment->update(['invoice_id' => $invoice->id]);

    $this->actingAs(staffMember(StaffRole::Manager), 'staff')
        ->post('/posteingang/entwuerfe/'.AutomationRun::sole()->public_id.'/versenden', ['subject' => 'Erinnerung', 'message' => config('portal.url')."/projekte/{$project->public_id}/zahlungen"]);

    expect(ClientDeepLink::count())->toBe(0);
});

it('delivers quote, contract, invoice and payment reminder after an unsubscribe', function (Closure $unsubscribe) {
    Notification::fake();
    [$project, , $contacts] = draftedReminder();
    $contact = $contacts[0];
    $unsubscribe($contact);
    $invoice = Invoice::create(['number' => 'RE-2026-0004', 'issued_at' => now(), 'contact_id' => $contact->id, 'case_id' => $project->id]);
    $mails = [
        new QuoteSent(Quote::factory()->for($project, 'case')->create()),
        new ContractSent(Contract::factory()->for($project, 'case')->create(), 'Vertrag', 'Text'),
        new InvoiceSent($invoice, 'Rechnung', 'Text'),
    ];

    useSurface('admin');
    foreach ([...$mails, new AutomationReminder('Alles Liebe', 'Text')] as $mail) {
        app(NotificationService::class)->send($contact, $mail);
    }
    $this->actingAs(staffMember(StaffRole::Manager), 'staff')
        ->post('/posteingang/entwuerfe/'.AutomationRun::sole()->public_id.'/versenden', ['subject' => 'Erinnerung', 'message' => "Bitte zahlen.\n\n{Abmelde-Link}\n\nOder hier: {Abmelde-Link}"]);

    foreach ($mails as $mail) {
        Notification::assertSentTo($contact, $mail::class);
        expect((string) $mail->toMail($contact)->render())->not->toContain('/abmelden/');
    }
    Notification::assertSentTo($contact, PaymentReminderMail::class, function (PaymentReminderMail $mail) use ($contact) {
        $html = (string) $mail->toMail($contact)->render();

        return ! str_contains($html, '/abmelden/') && ! str_contains($html, '{Abmelde-Link}');
    });
    Notification::assertNotSentTo($contact, AutomationReminder::class);
})->with([
    'the link in a mail' => [function (Contact $contact) {
        useSurface('portal');
        test()->post("/abmelden/{$contact->public_id}")->assertRedirect();
    }],
    'a row from before' => [fn (Contact $contact) => app(NotificationPreferences::class)->set($contact, '*', 'mail', false)],
]);

it('rolls the rule column back with drafts that belong to no rule present', function () {
    draftedReminder();
    $migration = '2026_11_25_100000_make_automation_run_rule_nullable';

    Artisan::call('migrate:rollback', ['--path' => "database/migrations/{$migration}.php", '--force' => true]);

    expect(AutomationRun::count())->toBe(0);

    Artisan::call('migrate', ['--path' => "database/migrations/{$migration}.php", '--force' => true]);
});

it('tells the open tabs when a reminder draft is sent or discarded', function (string $action) {
    Notification::fake();
    draftedReminder();
    config(['services.mercure.url' => 'http://hub/.well-known/mercure', 'services.mercure.publisher_key' => 'publisher-key']);
    Http::fake();

    $this->actingAs(staffMember(StaffRole::Manager), 'staff')
        ->post('/posteingang/entwuerfe/'.AutomationRun::sole()->public_id."/{$action}", ['subject' => 'Erinnerung', 'message' => 'Text'])
        ->assertSessionHasNoErrors();

    Http::assertSent(fn (Request $request) => $request['topic'] === LiveUpdate::topic());
})->with(['versenden', 'verwerfen']);

it('answers an action on a reminder decided in another tab with the list', function (string $decided, string $action) {
    Notification::fake();
    [, , $contacts] = draftedReminder([CaseContactRole::Partner, CaseContactRole::Payer]);
    [$draft, $other] = AutomationRun::query()->orderBy('id')->get()->all();
    match ($decided) {
        'sent' => $draft->update(['status' => AutomationRunStatus::Sent]),
        'discarded' => $draft->update(['status' => AutomationRunStatus::Skipped]),
        'deleted' => $draft->delete(),
    };

    $this->actingAs(staffMember(StaffRole::Manager), 'staff')
        ->from('/posteingang/entwuerfe')
        ->post("/posteingang/entwuerfe/{$draft->public_id}/{$action}", ['subject' => 'Erinnerung', 'message' => 'Aus dem alten Tab.'])
        ->assertRedirect('/posteingang/entwuerfe')
        ->assertSessionHasErrors(['draft' => 'Diesen Entwurf gibt es nicht mehr']);

    Notification::assertNotSentTo($contacts, PaymentReminderMail::class);
    Notification::assertNotSentTo($contacts, AutomationReminder::class);
    expect($draft->fresh()?->only(['status', 'body']))->toBe($decided === 'deleted' ? null : $draft->only(['status', 'body']))
        ->and($other->fresh()->only(['status', 'subject', 'body']))->toBe($other->only(['status', 'subject', 'body']));
})->with(['sent', 'discarded', 'deleted'])->with(['versenden', 'verwerfen']);

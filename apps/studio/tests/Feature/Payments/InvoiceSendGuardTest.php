<?php

use App\Enums\StaffRole;
use App\Notifications\NotificationService;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Notifications\InvoiceSent;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\GotenbergClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-08-20 10:00:00');
    Storage::fake('documents');
    Notification::fake();
    Cache::store('redis')->flush();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    $this->mock(GotenbergClient::class)->shouldReceive('htmlToPdf')->andReturn('%PDF-1.4 test');
});

it('tells the user "schon gestellt" when re-issuing an already-issued rate in Studio', function () {
    $installment = invoiceablePlan();
    $admin = staffMember(StaffRole::Admin);

    $this->actingAs($admin, 'staff')
        ->post("/raten/{$installment->public_id}/rechnung")
        ->assertRedirect();

    $this->actingAs($admin, 'staff')
        ->from('/')
        ->post("/raten/{$installment->public_id}/rechnung")
        ->assertSessionHasErrors(['installments' => __('payments.alreadyInvoiced')]);

    expect(__('payments.alreadyInvoiced'))->toContain('schon gestellt');
});

it('shows sentOn on sendView, requires resend confirmation, and sends only one mail on double-click', function () {
    $installment = invoiceablePlan();
    $invoice = app(IssueInvoice::class)($installment)->fresh();

    $admin = staffMember(StaffRole::Admin);

    $firstPage = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}/versenden")
        ->assertOk()
        ->viewData('page')['props'];

    expect($firstPage['invoice']['sentOn'])->toBeNull()
        ->and($firstPage['sendToken'])->toBeString();

    $token = $firstPage['sendToken'];

    $recipient = $invoice->case->primaryContact();

    // Double-click submits the same send_token twice -> exactly 1 mail sent.
    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/versenden", [
            'subject' => 'Rechnung',
            'message' => 'Hallo',
            'send_token' => $token,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/rechnungen');

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/versenden", [
            'subject' => 'Rechnung',
            'message' => 'Hallo',
            'send_token' => $token,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/rechnungen');

    Notification::assertSentToTimes($recipient, InvoiceSent::class, 1);

    // Reopening sendView shows "sentOn" and a new send_token.
    $secondPage = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}/versenden")
        ->assertOk()
        ->viewData('page')['props'];

    expect($secondPage['invoice']['sentOn'])->toBe('20.08.2026');

    // Sending again without resend confirmation is refused and sends no mail.
    $this->actingAs($admin, 'staff')
        ->from("/rechnungen/{$invoice->public_id}/versenden")
        ->post("/rechnungen/{$invoice->public_id}/versenden", [
            'subject' => 'Rechnung',
            'message' => 'Hallo',
        ])
        ->assertSessionHasErrors('resend');

    Notification::assertSentToTimes($recipient, InvoiceSent::class, 1);

    // Sending again WITH confirmation succeeds once even if double-clicked.
    $resendToken = $secondPage['sendToken'];
    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/versenden", [
            'subject' => 'Rechnung',
            'message' => 'Hallo',
            'resend' => true,
            'send_token' => $resendToken,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/rechnungen');

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/versenden", [
            'subject' => 'Rechnung',
            'message' => 'Hallo',
            'resend' => true,
            'send_token' => $resendToken,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/rechnungen');

    Notification::assertSentToTimes($recipient, InvoiceSent::class, 2);
});

it('renders contact names with ampersand cleanly in mail preview without regressing HTML escaping', function () {
    $installment = invoiceablePlan();
    $installment->plan->case->primaryContact()->update(['name' => 'Anna & Ben <script>']);
    $invoice = app(IssueInvoice::class)($installment)->fresh();

    $admin = staffMember(StaffRole::Admin);

    $mailPreview = $this->actingAs($admin, 'staff')
        ->post('/rechnungen/vorschau', [
            'format' => 'mail',
            'contact_id' => $invoice->case->primaryContact()->public_id,
            'case_id' => $invoice->case->public_id,
            'due_on' => '2026-09-01',
            'items' => [['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 10_000]],
        ])
        ->assertOk()
        ->getContent();

    expect($mailPreview)->toContain('Anna &amp; Ben')
        ->and($mailPreview)->not->toContain('&amp;amp;')
        ->and($mailPreview)->not->toContain('<script>');
});

it('rolls back sent_at and releases send_token if mail transport fails so a retry still sends the mail', function () {
    $installment = invoiceablePlan();
    $invoice = app(IssueInvoice::class)($installment)->fresh();
    $admin = staffMember(StaffRole::Admin);

    $token = $this->actingAs($admin, 'staff')
        ->get("/rechnungen/{$invoice->public_id}/versenden")
        ->assertOk()
        ->viewData('page')['props']['sendToken'];

    $this->mock(NotificationService::class)
        ->shouldReceive('send')
        ->once()
        ->andThrow(new RuntimeException('SMTP down'));

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/versenden", [
            'subject' => 'Rechnung',
            'message' => 'Hallo',
            'send_token' => $token,
        ])
        ->assertStatus(500);

    // Must NOT be marked sent and token must be released so retrying with the same form sends the mail.
    expect($invoice->fresh()->sent_at)->toBeNull();

    $this->mock(NotificationService::class)
        ->shouldReceive('send')
        ->once();

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/versenden", [
            'subject' => 'Rechnung',
            'message' => 'Hallo',
            'send_token' => $token,
        ])
        ->assertRedirect('/rechnungen');

    expect($invoice->fresh()->sent_at)->not->toBeNull();
});

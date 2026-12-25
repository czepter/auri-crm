<?php

use App\Crm\Support\CaseActivity;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Enums\StaffRole;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Notifications\InvoiceSent;
use App\Payments\Support\PdfFilename;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\GotenbergClient;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToCheckFileExistence;

uses(RefreshDatabase::class);

beforeEach(function () {
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
});

/** An issued invoice whose PDF is on the faked disk. */
function mailableInvoice()
{
    Storage::fake('documents');

    DocumentTemplate::factory()->create([
        'type' => DocumentTemplateType::Invoice,
        'body' => 'Rechnung {{ invoice.number }}',
    ]);

    test()->mock(GotenbergClient::class)->shouldReceive('htmlToPdf')->andReturn('%PDF-1.4 fake');

    return app(IssueInvoice::class)(invoiceablePlan())->fresh();
}

it('sends the issue button into the compose screen', function () {
    Storage::fake('documents');
    Bus::fake();

    $installment = invoiceablePlan();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post("/raten/{$installment->public_id}/rechnung")
        ->assertRedirect('/rechnungen/'.$installment->fresh()->invoice->public_id.'/versenden');
});

it('renders the compose screen with the recipient and the invoice card data', function () {
    $invoice = mailableInvoice();

    $props = $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->get("/rechnungen/{$invoice->public_id}/versenden")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['invoice']['number'])->toBe($invoice->number)
        ->and($props['invoice']['amount'])->toBe($invoice->amount())
        ->and($props['invoice']['statusLabel'])->toBe(__('payments.invoiceStatus.'.$invoice->status()))
        ->and($props['recipients'][0]['email'])->toBe('lena@example.test')
        ->and($props['mailHtml'])->toContain('%%NACHRICHT%%')
        ->and($props['pdfMissing'])->toBeFalse();
});

it('attaches the PDF to the mail and stamps sent_at once', function () {
    Notification::fake();

    $invoice = mailableInvoice();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post("/rechnungen/{$invoice->public_id}/versenden", [
            'subject' => "Rechnung {$invoice->number}",
            'message' => "Hallo Lena,\n\nanbei die Rechnung.",
        ])
        ->assertRedirect('/rechnungen');

    Notification::assertSentTo(
        $invoice->case->primaryContact(),
        InvoiceSent::class,
        function (InvoiceSent $notification, array $channels, $notifiable) use ($invoice) {
            $mail = $notification->toMail($notifiable);

            expect($mail->rawAttachments[0]['name'])->toBe(PdfFilename::for($invoice))
                ->and($mail->rawAttachments[0]['data'])->toBe('%PDF-1.4 fake');

            return true;
        },
    );

    $sentAt = $invoice->fresh()->sent_at;
    expect($sentAt)->not->toBeNull();

    $this->travel(1)->day();
    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post("/rechnungen/{$invoice->public_id}/versenden", ['subject' => 'Nochmal']);

    expect($invoice->fresh()->sent_at->equalTo($sentAt))->toBeTrue();
});

it('puts each send into the project timeline', function () {
    Notification::fake();

    $invoice = mailableInvoice();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post("/rechnungen/{$invoice->public_id}/versenden", ['subject' => "Rechnung {$invoice->number}"])
        ->assertRedirect('/rechnungen');

    expect(collect(CaseActivity::for($invoice->case))->firstWhere('event', 'payments.invoice.sent'))
        ->label->toBe("Rechnung {$invoice->number} gesendet")
        ->href->toBe("/rechnungen/{$invoice->public_id}");
});

it('starts the compose screen from the studio’s own wording, merge fields resolved', function () {
    $this->travelTo('2026-08-20 10:00:00');
    mailDefault('invoice_sent', 'Rechnung {{ invoice.number }} von {{ studio.name }}', 'Hallo {{ contact.name }}, anbei {{ invoice.gross }}, fällig am {{ invoice.dueOn }}.');

    $invoice = app(IssueInvoice::class)(invoiceablePlan());

    $props = $this->actingAs(staffMember(), 'staff')->get("/rechnungen/{$invoice->public_id}/versenden")
        ->assertOk()->viewData('page')['props'];

    expect($props['subject'])->toStartWith("Rechnung {$invoice->number} von ")
        ->and($props['message'])->toContain('anbei 750,00', 'fällig am 01.09.2026');
});

it('renders a missing PDF on demand for the compose screen and the send', function () {
    Notification::fake();

    $invoice = mailableInvoice();
    Storage::disk('documents')->delete($invoice->pdf_path);

    $admin = staffMember(StaffRole::Admin);

    expect($this->actingAs($admin, 'staff')->get("/rechnungen/{$invoice->public_id}/versenden")
        ->assertOk()->viewData('page')['props']['pdfMissing'])->toBeFalse();

    Storage::disk('documents')->delete($invoice->fresh()->pdf_path);

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/versenden", ['subject' => 'Rechnung'])
        ->assertRedirect('/rechnungen');

    Notification::assertSentTo(
        $invoice->case->primaryContact(),
        InvoiceSent::class,
        fn (InvoiceSent $notification, array $channels, $notifiable) => $notification->toMail($notifiable)->rawAttachments[0]['data'] === '%PDF-1.4 fake',
    );
    expect(Storage::disk('documents')->exists($invoice->fresh()->pdf_path))->toBeTrue();
});

it('blocks the send instead of failing when the store refuses the PDF', function () {
    Notification::fake();

    $invoice = mailableInvoice();
    $path = $invoice->pdf_path;

    $refusing = Mockery::mock(Filesystem::class);
    $refusing->shouldReceive('get', 'exists', 'put')->andThrow(UnableToCheckFileExistence::forLocation($path));
    Storage::shouldReceive('disk')->with('documents')->andReturn($refusing);

    $admin = staffMember(StaffRole::Admin);

    $props = $this->actingAs($admin, 'staff')->get("/rechnungen/{$invoice->public_id}/versenden")
        ->assertOk()->viewData('page')['props'];

    expect($props['pdfMissing'])->toBeTrue()
        ->and($props['mailHtml'])->toContain('%%NACHRICHT%%');

    $this->actingAs($admin, 'staff')
        ->post("/rechnungen/{$invoice->public_id}/versenden", ['subject' => 'Rechnung'])
        ->assertSessionHasErrors('pdf');

    Notification::assertNothingSent();
    expect($invoice->fresh()->sent_at)->toBeNull();
});

it('starts the compose subject with the word Rechnung when no template is chosen', function () {
    $invoice = app(IssueInvoice::class)(invoiceablePlan());

    $this->actingAs(staffMember(), 'staff')->get("/rechnungen/{$invoice->public_id}/versenden")
        ->assertOk()->assertInertia(fn ($page) => $page->where('subject', "Rechnung {$invoice->number}"));
});

it('shows the issue and every send in the project activity', function () {
    Notification::fake();

    $invoice = mailableInvoice();

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->post("/rechnungen/{$invoice->public_id}/versenden", ['subject' => "Rechnung {$invoice->number}"]);

    expect(collect(CaseActivity::for($invoice->case))->pluck('label')->all())
        ->toContain("Rechnung {$invoice->number} ausgestellt", "Rechnung {$invoice->number} gesendet");
});

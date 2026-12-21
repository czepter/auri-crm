<?php

use App\Automation\Actions\FireAutomationRule;
use App\Automation\Actions\SweepDateOffsetAutomationRules;
use App\Automation\Enums\AutomationAnchor;
use App\Automation\Enums\AutomationOffsetDirection;
use App\Automation\Models\AutomationRule;
use App\Automation\Models\AutomationRun;
use App\Crm\Actions\ReadNextAction;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Events\CaseBooked;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Screens\CaseHeaderData;
use App\Crm\Screens\ReadCaseScreen;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Data\InvoiceDetailData;
use App\Payments\Http\Controllers\InvoiceController;
use App\Payments\Listeners\CreatePaymentPlanOnBooking;
use App\Payments\Support\InvoiceFigures;
use App\Quotes\Actions\DeleteImportedQuote;
use App\Quotes\Actions\ImportQuote;
use App\Quotes\Actions\ReadCaseQuote;
use App\Quotes\Actions\UpdateImportedQuote;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Screens\ReadInquiryColumn;
use App\Quotes\Screens\ReadQuoteList;
use App\Quotes\Screens\ReadQuoteWorkspace;
use App\Reporting\Support\CashFlowForecast;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

// Midday keeps UTC and the studio zone on one calendar date; the sweep counts days in the studio zone.
beforeEach(fn () => $this->travelTo(now()->setTime(12, 0)));

beforeEach(fn () => app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null));

/** @param  array<string, mixed>  $override */
function oldImport(ClientCase $project, array $override = []): Quote
{
    return app(ImportQuote::class)([
        'number' => 'ALT-1', 'sent_on' => now()->subDay()->toDateString(), 'status' => 'accepted',
        'accepted_on' => now()->toDateString(), 'total' => 10_700, 'vat_rate' => 700, ...$override,
    ], $project, null)->load('items');
}

it('keeps the VAT of issued invoices when an import is accepted later', function () {
    Storage::fake('s3');
    $installment = invoiceablePlan();
    $invoice = app(IssueInvoice::class)($installment)->fresh();
    $before = InvoiceFigures::forInvoice($invoice);
    $quote = $installment->acceptedQuote();

    oldImport($installment->plan->case, ['accepted_on' => now()->addDay()->toDateString()]);

    expect(InvoiceFigures::forInvoice($invoice->fresh()))->toEqual($before)
        ->and($installment->fresh()->acceptedQuote()->is($quote))->toBeTrue()
        ->and(InvoiceDetailData::fromModel($invoice->fresh())->quoteId)->toBe($quote->public_id);
});

it('builds no plan and no invoice lines from an import', function () {
    $project = bookedContactProject();
    $import = oldImport($project);
    $import->paymentStages()->forceCreate(['quote_id' => $import->id, 'label' => 'Anzahlung', 'percent' => 100, 'sort_order' => 0]);
    $item = $import->items->first();

    app(CreatePaymentPlanOnBooking::class)->handle(new CaseBooked($project));
    expect($project->fresh()->paymentPlan)->toBeNull()
        ->and(fn () => app(CreatePaymentPlan::class)($project, 10_700, ['2026-09-01']))->toThrow(HttpException::class);

    $admin = $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    expect($admin->get('/rechnungen/neu')->assertOk()->viewData('page')['props']['quoteLines'][$project->public_id] ?? [])->toBe([]);

    expect(fn () => InvoiceController::positions(['case_id' => $project->public_id, 'items' => [['quote_item_id' => $item->public_id]]], true))
        ->toThrow(HttpException::class);
});

it('keeps imports out of the relations and off the portal', function () {
    $project = ClientCase::factory()->create();
    $own = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now()->subDays(30)]);
    $import = oldImport($project, ['status' => 'sent', 'accepted_on' => null, 'sent_on' => now()->subDay()->toDateString()]);

    expect($project->latestQuote()->first()->is($own))->toBeTrue()
        ->and($project->currentQuote()->first()->is($own))->toBeTrue()
        ->and($project->fresh()->latestQuote->is($own))->toBeTrue()
        ->and($import->share_token)->toBeNull()
        ->and(fn () => DB::transaction(fn () => DB::table('quotes')->where('id', $import->id)->update(['share_token' => 'abc'])))->toThrow(QueryException::class);

    $onlyImport = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create();
    $onlyImport->attachContact($contact, CaseContactRole::Primary);
    oldImport($onlyImport, ['number' => 'ALT-2']);
    expect($onlyImport->latestQuote()->first())->toBeNull()
        ->and($onlyImport->currentQuote()->first())->toBeNull();

    useSurface(Surface::PORTAL);
    $page = $this->actingAs($contact, 'portal')->get("/projekte/{$onlyImport->public_id}/angebot")->viewData('page')['props'];
    expect($page['quote'] ?? null)->toBeNull();
});

it('keeps imports out of the project screens', function () {
    $project = ClientCase::factory()->create();
    $contact = Contact::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    $own = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Accepted, 'accepted_at' => now()->subWeek(), 'number' => 'Q-OWN']);
    $import = oldImport($project, ['status' => 'sent', 'accepted_on' => null, 'valid_until' => now()->addDays(5)->toDateString()]);

    $empty = ClientCase::factory()->create();
    oldImport($empty, ['number' => 'ALT-2']);

    $mixed = ClientCase::factory()->create();
    Quote::factory()->for($mixed, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now()->subWeek(), 'number' => 'Q-SENT']);
    oldImport($mixed, ['number' => 'ALT-3']);

    $old = ClientCase::factory()->create();
    Quote::factory()->for($old, 'case')->create(['status' => QuoteStatus::Superseded, 'number' => 'Q-OLD']);
    oldImport($old, ['number' => 'ALT-4', 'status' => 'superseded', 'accepted_on' => null]);

    $admin = staffMember(StaffRole::Admin);
    $this->actingAs($admin, 'staff');

    expect(app(ReadNextAction::class)($empty->fresh())['label'])->toBe('quotes.create')
        ->and(app(ReadQuoteList::class)($project)['payments']['number'] ?? null)->toBe('Q-OWN')
        ->and(app(ReadQuoteList::class)($mixed)['payments']['number'] ?? null)->toBe('Q-SENT')
        ->and(app(ReadQuoteList::class)($empty)['payments'])->toBeNull()
        ->and(collect(app(ReadCaseQuote::class)($old)['supersededQuotes'])->pluck('number')->all())->toBe(['Q-OLD'])
        ->and(collect(app(ReadQuoteList::class)($project)['quotes'])->pluck('id')->all())->toContain($import->public_id)
        ->and(app(ReadCaseQuote::class)($project)['quote']->id)->toBe($own->public_id)
        ->and(app(ReadCaseQuote::class)($empty)['quote'])->toBeNull()
        ->and(collect(app(ReadQuoteWorkspace::class)($project, $admin)['quotes'])->pluck('id')->all())->toBe([$own->public_id]);

    expect(app(ReadCaseScreen::class)->scope($empty))->toBe(['items' => [], 'delta' => 0, 'hasDraft' => false]);

    foreach (['projectTabs', 'leadTabs'] as $method) {
        $tabs = (new ReflectionMethod(CaseHeaderData::class, $method))->invoke(null, $project);
        expect(collect($tabs)->firstWhere('key', 'quotes')['count'])->toBe(0);
    }

    $rule = AutomationRule::factory()->dateOffset(AutomationAnchor::QuoteValidity, 5, AutomationOffsetDirection::Before)->create(['key' => 'quote-follow-up']);
    $fire = app(FireAutomationRule::class);
    $fire($rule, $project, '2026-01-01');
    $fire($rule, $project, '2026-01-02');
    expect(AutomationRun::count())->toBe(2)
        ->and(app(ReadInquiryColumn::class)($admin))->toHaveCount(0);
});

it('fires nothing, notifies nobody and writes no quote events for an import', function () {
    Notification::fake();
    $project = ClientCase::factory()->create();
    $project->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    markBooked($project);
    $own = ClientCase::factory()->create();
    markBooked($own);
    Quote::factory()->for($own, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now()->subDays(3), 'valid_until' => now()->addDays(5)->toDateString()]);

    $data = ['status' => 'sent', 'accepted_on' => null, 'sent_on' => now()->subDays(3)->toDateString(), 'valid_until' => now()->addDays(5)->toDateString()];
    $import = oldImport($project, $data);
    app(UpdateImportedQuote::class)($import, [...$data, 'number' => 'ALT-1', 'total' => 20_000, 'vat_rate' => 700], $project, null);
    app(DeleteImportedQuote::class)($import->fresh());
    oldImport($project, $data);

    AutomationRule::factory()->dateOffset(AutomationAnchor::QuoteSent, 3, AutomationOffsetDirection::After)->create();
    AutomationRule::factory()->dateOffset(AutomationAnchor::QuoteValidity, 5, AutomationOffsetDirection::Before)->create();

    expect(app(SweepDateOffsetAutomationRules::class)())->toBe(2)
        ->and(AutomationRun::query()->where('anchorable_id', $project->id)->count())->toBe(0)
        ->and(AutomationRun::query()->where('anchorable_id', $own->id)->count())->toBe(2)
        ->and(AuditLog::whereIn('event', ['quote.created', 'quote.sent', 'quote.accepted'])->count())->toBe(0);
    Notification::assertNothingSent();
});

it('answers 404 on the own-quote endpoints for an import and writes nothing', function (string $status, string $method, string $path) {
    Storage::fake('s3');
    Mail::fake();
    $project = ClientCase::factory()->create();
    $import = oldImport($project, $status === 'sent' ? ['status' => 'sent', 'accepted_on' => null] : []);
    $item = $import->items->first();
    $admin = $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $before = Quote::withoutGlobalScopes()->get()->map->getAttributes()->all();
    $audits = AuditLog::count();
    $url = strtr($path, ['{quote}' => $import->public_id, '{item}' => $item->public_id, '{case}' => $project->public_id]);
    $body = ['title' => 'x', 'status' => 'accepted', 'addendum_to' => $import->public_id];

    $admin->call($method, $url, $body)->assertNotFound();

    expect(Quote::withoutGlobalScopes()->get()->map->getAttributes()->all())->toBe($before)
        ->and(AuditLog::count())->toBe($audits);
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
})->with(['sent', 'accepted'])->with([
    'item image' => ['GET', '/angebote/{quote}/positionen/{item}/bild'],
    'showcase store' => ['POST', '/angebote/{quote}/schaufenster'],
    'showcase' => ['GET', '/angebote/{quote}/schaufenster/0'],
    'showcase destroy' => ['DELETE', '/angebote/{quote}/schaufenster/0'],
    'update' => ['PATCH', '/angebote/{quote}'],
    'preview' => ['POST', '/angebote/{quote}/vorschau'],
    'preview sheet' => ['GET', '/angebote/{quote}/vorschau'],
    'compose' => ['GET', '/angebote/{quote}/senden'],
    'send' => ['POST', '/angebote/{quote}/versenden'],
    'follow-up form' => ['GET', '/angebote/{quote}/nachfassen'],
    'follow-up' => ['POST', '/angebote/{quote}/nachfassen'],
    'mark sent' => ['POST', '/angebote/{quote}/versendet'],
    'mark accepted' => ['POST', '/angebote/{quote}/angenommen'],
    'adopt recipient' => ['POST', '/angebote/{quote}/empfaenger-uebernehmen'],
    'save as package' => ['POST', '/angebote/{quote}/als-paket'],
    'duplicate' => ['POST', '/angebote/{quote}/duplizieren'],
    'destroy' => ['DELETE', '/angebote/{quote}'],
    'addendum' => ['POST', '/auftraege/{case}/angebote'],
]);

it('refuses the send window for an import even when it reads as a draft', function () {
    $import = oldImport(ClientCase::factory()->create());
    DB::statement('alter table quotes drop constraint quotes_import_complete');
    DB::table('quotes')->where('id', $import->id)->update(['status' => 'draft']);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')->get("/angebote/{$import->public_id}/senden")->assertNotFound();
});

it('shows imports in the open quotes of the forecast and on the calendar', function () {
    $project = ClientCase::factory()->create();
    $due = now()->addMonth()->startOfMonth()->addDays(9);
    $import = oldImport($project, ['status' => 'sent', 'accepted_on' => null, 'sent_on' => now()->subDay()->toDateString(), 'valid_until' => $due->toDateString()]);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    expect(CashFlowForecast::build()['quotes'])->toBe(1)
        ->and(json_encode(props('/kalender?monat='.$due->format('Y-m'))))->toContain($project->public_id);

    $this->post('/dokumentvorlagen/email', ['name' => 'Nachfass', 'message' => 'Hallo', 'quote' => $import->public_id])->assertNotFound();
});

it('lists the quotes of a project by their date, drafts first', function () {
    $project = ClientCase::factory()->create();
    $old = oldImport($project, ['number' => 'ALT-1', 'sent_on' => '2019-06-21', 'accepted_on' => null, 'status' => 'sent']);
    $recent = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now()->subMonth(), 'created_at' => now()->subMonth()]);
    $draft = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Draft, 'created_at' => now()->subYear()]);

    expect(collect(app(ReadQuoteList::class)($project)['quotes'])->pluck('id')->all())->toBe([$draft->public_id, $recent->public_id, $old->public_id]);
});

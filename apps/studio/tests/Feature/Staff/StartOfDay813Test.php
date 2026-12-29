<?php

use App\Crm\Actions\CreateTask;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadOutcome;
use App\Crm\Enums\LeadStage;
use App\Crm\Enums\TaskAudience;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\FormInstance;
use App\Crm\Models\InternalNote;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Documents\Models\DocumentView;
use App\Enums\StaffRole;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Media\Enums\AssetStatus;
use App\Media\Models\Asset;
use App\Models\StudioClosure;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Models\PaymentInstallment;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Settings\Actions\UpdateStudioSetting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('documents');
    Storage::fake('media');
    Bus::fake();
    Notification::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    app(UpdateStudioSetting::class)('timezone', 'Europe/Berlin', null);
    Cache::store('redis')->flush();
});

it('813-G1: calculates receivedThisMonth including partial payments and minus credit notes in the current month', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-28 09:00:00', 'Europe/Berlin'));
    $admin = staffMember(StaffRole::Admin);

    $project = bookedContactProject();
    auric444cQuote($project, 250_000, 0);
    $plan = app(CreatePaymentPlan::class)($project, 250_000, ['2026-11-15', '2026-12-10', '2026-12-20']);
    [$ratePrevMonth, $rateFull, $ratePartial] = $plan->installments()->orderBy('sort_order')->get()->all();
    $ratePrevMonth->update(['amount' => 50_000]);
    $rateFull->update(['amount' => 100_000]);
    $ratePartial->update(['amount' => 100_000]);

    $invPrev = app(IssueInvoice::class)($ratePrevMonth->fresh())->fresh();
    $invFull = app(IssueInvoice::class)($rateFull->fresh())->fresh();
    app(IssueInvoice::class)($ratePartial->fresh());

    app(MarkInstallmentPaid::class)($ratePrevMonth->fresh(), SettledVia::Transfer, '2026-11-20', 'PREV-1');
    app(MarkInstallmentPaid::class)($rateFull->fresh(), SettledVia::Transfer, '2026-12-12', 'DEC-FULL');
    app(MarkInstallmentPaid::class)($ratePartial->fresh(), SettledVia::Transfer, '2026-12-18', 'DEC-PART', amount: 40_000);

    // Current-month credit note (subtracted) and previous-month credit note (excluded).
    app(IssueCreditNote::class)($invFull->fresh(), 15_000, 'Nachlass Dezember');
    CreditNote::query()->forceCreate([
        'invoice_id' => $invPrev->id,
        'number' => 'GS-2026-PREV',
        'issued_at' => CarbonImmutable::parse('2026-11-25 14:00:00', 'Europe/Berlin')->utc(),
        'amount' => 20_000,
        'reason' => 'Nachlass November',
    ]);

    $props = $this->actingAs($admin, 'staff')->get('/')->assertOk()->viewData('page')['props'];

    expect($props['kpis']['receivedThisMonth'])->toBe(125_000)
        ->and($props['kpis']['receivedCount'])->toBe(2);
});

it('813-G1-TZ: evaluates month boundaries for receivedThisMonth and credit notes in the studio timezone', function () {
    app(UpdateStudioSetting::class)('timezone', 'Europe/Berlin', null);
    Cache::store('redis')->flush();

    // 2026-11-30 23:15 UTC == 2026-12-01 00:15 Europe/Berlin (already December in studio TZ).
    $this->travelTo(CarbonImmutable::parse('2026-11-30 23:15:00', 'UTC'));
    $admin = staffMember(StaffRole::Admin);

    $project = bookedContactProject();
    auric444cQuote($project, 110_000, 0);
    $plan = app(CreatePaymentPlan::class)($project, 110_000, ['2026-11-20', '2026-12-01']);
    [$rateNov, $rateDec] = $plan->installments()->orderBy('sort_order')->get()->all();
    $rateNov->update(['amount' => 50_000]);
    $rateDec->update(['amount' => 60_000]);

    $invNov = app(IssueInvoice::class)($rateNov->fresh())->fresh();
    $invDec = app(IssueInvoice::class)($rateDec->fresh())->fresh();

    app(MarkInstallmentPaid::class)($rateNov->fresh(), SettledVia::Transfer, '2026-11-30', 'NOV-30');
    app(MarkInstallmentPaid::class)($rateDec->fresh(), SettledVia::Transfer, '2026-12-01', 'DEC-01');

    // 2026-11-30 23:05 UTC == 2026-12-01 00:05 Berlin -> belongs to December (subtracted).
    CreditNote::query()->forceCreate([
        'invoice_id' => $invDec->id,
        'number' => 'GS-TZ-DEC',
        'issued_at' => CarbonImmutable::parse('2026-11-30 23:05:00', 'UTC'),
        'amount' => 10_000,
        'reason' => 'Dezember nach Mitternacht Berlin',
    ]);

    // 2026-11-30 22:55 UTC == 2026-11-30 23:55 Berlin -> belongs to November (ignored).
    CreditNote::query()->forceCreate([
        'invoice_id' => $invNov->id,
        'number' => 'GS-TZ-NOV',
        'issued_at' => CarbonImmutable::parse('2026-11-30 22:55:00', 'UTC'),
        'amount' => 5_000,
        'reason' => 'November vor Mitternacht Berlin',
    ]);

    $props = $this->actingAs($admin, 'staff')->get('/')->assertOk()->viewData('page')['props'];

    expect($props['today'])->toBe('2026-12-01')
        ->and($props['kpis']['receivedThisMonth'])->toBe(50_000)
        ->and($props['kpis']['receivedCount'])->toBe(1);
});

it('813-G2: excludes uninvoiced overdue plan rates already covered by free invoices', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-28 09:00:00', 'Europe/Berlin'));
    $admin = staffMember(StaffRole::Admin);

    // Rate D: invoiced and overdue (39000).
    $projectD = bookedContactProject();
    auric444cQuote($projectD, 39_000, 0);
    $planD = app(CreatePaymentPlan::class)($projectD, 39_000, ['2026-12-20']);
    $rateD = $planD->installments()->sole();
    $invD = app(IssueInvoice::class)($rateD->fresh())->fresh();
    $invD->update(['due_on' => '2026-12-20']);

    // Rate E: uninvoiced with due_on < today, but its quote is fully billed via a free invoice.
    $projectE = ClientCase::factory()->booked()->create(['name' => 'Freie Rechnung Voll']);
    $contactE = Contact::factory()->create(['name' => 'Klara Frei', 'email' => 'klara@example.test']);
    $projectE->attachContact($contactE, CaseContactRole::Primary);
    $quoteE = auric444cQuote($projectE, 80_000, 0);
    $quoteItemE = $quoteE->items()->sole();
    $planE = app(CreatePaymentPlan::class)($projectE, 80_000, ['2026-12-10']);
    $planE->installments()->sole()->update(['quote_id' => $quoteE->id]);

    $freeInvoice = Invoice::query()->forceCreate([
        'number' => 'RE-2026-FREE',
        'case_id' => $projectE->id,
        'contact_id' => $contactE->id,
        'issued_at' => now()->subDays(15),
        'due_on' => '2027-01-15',
    ]);
    $freeInvoice->items()->create([
        'title' => $quoteItemE->title,
        'quantity' => 1,
        'unit_price' => 80_000,
        'sort_order' => 0,
        'quote_item_id' => $quoteItemE->id,
    ]);
    PaymentInstallment::factory()->create([
        'payment_plan_id' => null,
        'invoice_id' => $freeInvoice->id,
        'amount' => 80_000,
        'due_on' => '2027-01-15',
        'status' => 'invoiced',
    ]);

    $props = $this->actingAs($admin, 'staff')->get('/')->assertOk()->viewData('page')['props'];

    expect($props['kpis']['overdue'])->toBe(39_000)
        ->and($props['kpis']['open'])->toBe(119_000);
});

it('813-D1: ranks Heute erledigen in strict priority order, highlights only position 1, shows overdue invoices immediately without 3-day gate, and deduplicates Am Telefon klären task', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-28 09:00:00', 'Europe/Berlin'));
    $admin = staffMember(StaffRole::Admin);

    // 5. Today's task
    $taskCase = ClientCase::factory()->booked()->create(['name' => 'Aufgabenfall']);
    app(CreateTask::class)->forCase($taskCase, [
        'title' => 'Preise für 2027 prüfen',
        'audience' => TaskAudience::Internal,
        'due_on' => '2026-12-28',
    ]);

    // 4. Expiring quote (sent, valid_until in 3 days)
    $expiringCase = ClientCase::factory()->create(['name' => 'Reuter & Sölter']);
    Lead::factory()->for($expiringCase, 'case')->create(['stage' => LeadStage::QuoteSent]);
    $expiringQuote = Quote::factory()->for($expiringCase, 'case')->create([
        'status' => QuoteStatus::Draft,
        'valid_until' => '2026-12-31',
        'number' => 'AN-2026-EXP',
    ]);
    QuoteItem::factory()->for($expiringQuote)->create(['quantity' => 1, 'unit_price' => 248_000]);
    $expiringQuote->recalculateTotal();
    $expiringQuote->forceFill(['status' => QuoteStatus::Sent, 'sent_at' => now()->subDays(5)])->save();

    // 3. Accepted unbooked quote
    $acceptedCase = ClientCase::factory()->create(['name' => 'Angenommen Ungebucht']);
    Lead::factory()->for($acceptedCase, 'case')->create(['stage' => LeadStage::QuoteAccepted]);
    $acceptedQuote = Quote::factory()->for($acceptedCase, 'case')->create([
        'status' => QuoteStatus::Draft,
        'number' => 'AN-2026-ACC',
    ]);
    QuoteItem::factory()->for($acceptedQuote)->create(['quantity' => 1, 'unit_price' => 180_000]);
    $acceptedQuote->recalculateTotal();
    $acceptedQuote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()->subDay()])->save();

    // Booked shoot on 2027-06-12 to cause a conflict on inquiry below.
    $bookedBlocker = ClientCase::factory()->booked()->create(['name' => 'Bestehende Hochzeit']);
    Lead::factory()->for($bookedBlocker, 'case')->create(['stage' => LeadStage::Booked]);
    Shoot::factory()->for($bookedBlocker, 'case')->primary()->create(['date' => '2027-06-12']);

    // 2b. Open inquiry WITHOUT conflict (older: waiting 10 days)
    $openFreeCase = ClientCase::factory()->create(['name' => 'Vehse & Rieck']);
    Lead::factory()->for($openFreeCase, 'case')->create([
        'stage' => LeadStage::New,
        'stage_entered_at' => now()->subDays(10),
        'captured_at' => now()->subDays(10),
    ]);
    Shoot::factory()->for($openFreeCase, 'case')->primary()->create(['date' => '2027-07-04']);

    // 2a. Open inquiry WITH conflict (newer: waiting 2 days, still sorts ahead of non-conflict inquiry)
    $openConflictCase = ClientCase::factory()->create(['name' => 'Konflikt Anfrage']);
    Lead::factory()->for($openConflictCase, 'case')->create([
        'stage' => LeadStage::New,
        'stage_entered_at' => now()->subDays(2),
        'captured_at' => now()->subDays(2),
    ]);
    Shoot::factory()->for($openConflictCase, 'case')->primary()->create(['date' => '2027-06-12']);

    // 1. Overdue invoice: 3 days late, overdue_notified_at = null, 0 reminders.
    $overdueCase = bookedContactProject();
    auric444cQuote($overdueCase, 119_000, 0);
    $plan = app(CreatePaymentPlan::class)($overdueCase, 119_000, ['2026-12-25']);
    $overdueRate = $plan->installments()->sole();
    $overdueInvoice = app(IssueInvoice::class)($overdueRate->fresh())->fresh();
    $overdueInvoice->update(['due_on' => '2026-12-25']);
    $overdueRate->refresh();
    expect($overdueRate->overdue_notified_at)->toBeNull();

    $props = $this->actingAs($admin, 'staff')->get('/')->assertOk()->viewData('page')['props'];
    $todo = $props['todoItems'];

    expect(array_column($todo, 'kind'))->toBe([
        'overdue_invoice',
        'inquiry',
        'inquiry',
        'accepted_quote',
        'expiring_quote',
        'task',
    ])
        ->and(array_column($todo, 'highlighted'))->toBe([true, false, false, false, false, false])
        ->and($todo[0]['reminderState'])->toBe('unreminded')
        ->and($todo[0]['overdueDays'])->toBe(3)
        ->and($todo[1]['caseId'])->toBe($openConflictCase->public_id)
        ->and($todo[1]['hasConflict'])->toBeTrue()
        ->and($todo[2]['caseId'])->toBe($openFreeCase->public_id)
        ->and($todo[2]['hasConflict'])->toBeFalse()
        ->and($todo[3]['caseId'])->toBe($acceptedCase->public_id)
        ->and($todo[4]['quoteId'])->toBe($expiringQuote->public_id);

    // Double-clicking "Am Telefon klären" creates exactly one open call task.
    $first = $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$overdueInvoice->public_id}/telefon-aufgabe")
        ->assertOk()
        ->json();

    $second = $this->actingAs($admin, 'staff')
        ->postJson("/rechnungen/{$overdueInvoice->public_id}/telefon-aufgabe")
        ->assertOk()
        ->json();

    expect($first['created'])->toBeTrue()
        ->and($second['created'])->toBeFalse()
        ->and($second['taskId'])->toBe($first['taskId'])
        ->and(Task::query()->where('case_id', $overdueCase->id)->open()->count())->toBe(1);
});

it('813-D2: aggregates 18 AssetFavorite rows, includes client DocumentView, ignores studio preview views, and includes submitted GalleryList and FormInstance since yesterday', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-28 10:00:00', 'Europe/Berlin'));
    $admin = staffMember(StaffRole::Admin);

    $case = bookedContactProject();
    $contact = $case->primaryContact();

    $gallery = Gallery::factory()->for($case, 'case')->create(['title' => 'Galerie Koch & Frey']);
    $set = $gallery->sets()->first();
    for ($i = 1; $i <= 18; $i++) {
        Asset::factory()->create([
            'gallery_id' => $gallery->id,
            'gallery_set_id' => $set->id,
            'key' => "g/img-{$i}.jpg",
            'filename' => "img-{$i}.jpg",
            'status' => AssetStatus::Ready,
        ]);
    }
    $version = $gallery->fresh()->publish();

    for ($i = 1; $i <= 18; $i++) {
        AssetFavorite::create([
            'gallery_version_id' => $version->id,
            'asset_key' => "g/img-{$i}.jpg",
            'guest_identifier' => 'guest-1',
        ]);
    }

    // Submitted album list since yesterday.
    GalleryList::create([
        'gallery_id' => $gallery->id,
        'contact_id' => $contact->id,
        'name' => 'Album',
        'is_album' => true,
        'sent_at' => now()->subHours(2),
    ]);

    // Submitted questionnaire since yesterday.
    $form = FormInstance::factory()->for($case, 'case')->create(['name' => 'Ablauf Hochzeit']);
    $form->forceFill(['submitted_at' => now()->subHours(3)])->save();

    // Client DocumentView (counts = true) on Quote Y vs Studio preview (counts = false) on Quote Z.
    $caseY = ClientCase::factory()->create(['name' => 'Angebot Y Kunde']);
    $quoteY = Quote::factory()->for($caseY, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now()->subDay()]);
    DocumentView::create(['quote_id' => $quoteY->id, 'via' => 'link', 'counts' => true, 'viewed_at' => now()->subHours(1)]);

    $caseZ = ClientCase::factory()->create(['name' => 'Angebot Z Vorschau']);
    $quoteZ = Quote::factory()->for($caseZ, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now()->subDay()]);
    DocumentView::create(['quote_id' => $quoteZ->id, 'via' => 'link', 'counts' => false, 'viewed_at' => now()->subMinutes(30)]);

    $props = $this->actingAs($admin, 'staff')->get('/')->assertOk()->viewData('page')['props'];
    $items = collect($props['sinceYesterday']);

    $favorites = $items->firstWhere('kind', 'favorites');
    expect($favorites)->not->toBeNull()
        ->and($favorites['count'])->toBe(18)
        ->and($items->where('kind', 'favorites')->count())->toBe(1)
        ->and($items->contains(fn ($row) => $row['kind'] === 'document_view' && $row['subtitle'] === 'Angebot Y Kunde'))->toBeTrue()
        ->and($items->contains(fn ($row) => $row['subtitle'] === 'Angebot Z Vorschau'))->toBeFalse()
        ->and($items->contains(fn ($row) => $row['kind'] === 'selection'))->toBeTrue()
        ->and($items->contains(fn ($row) => $row['kind'] === 'form'))->toBeTrue();
});

it('813-D3: handles Pipeline leer with lastInquiryAt, dormant contacts excluding active and DSGVO-erased contacts, free Saturdays excluding booked and closures, and /kontakte?filter=inaktiv', function () {
    // Monday 2026-12-28 -> next Saturdays are 2027-01-02 (S1), 2027-01-09 (S2), 2027-01-16 (S3), 2027-01-23 (S4), 2027-01-30 (S5).
    $this->travelTo(CarbonImmutable::parse('2026-12-28 09:00:00', 'Europe/Berlin'));
    $admin = staffMember(StaffRole::Admin);

    // Closed historical lead 19 days ago (so OpenLeads = 0, lastInquiryAt = 19 days ago).
    $closedCase = ClientCase::factory()->create(['name' => 'Alte Anfrage']);
    $closedCase->forceFill(['closed_at' => now()->subDays(18), 'close_outcome' => LeadOutcome::Lost])->save();
    Lead::factory()->for($closedCase, 'case')->create([
        'stage' => LeadStage::New,
        'captured_at' => CarbonImmutable::parse('2026-12-09 10:00:00', 'Europe/Berlin'),
    ]);

    // Contact A: last shoot 400 days ago, no active project -> DORMANT.
    $contactA = Contact::factory()->create(['name' => 'Anna Inaktiv', 'email' => 'anna@example.test']);
    $caseA = ClientCase::factory()->booked()->create(['name' => 'Hochzeit Anna 2025']);
    $caseA->attachContact($contactA, CaseContactRole::Primary);
    Shoot::factory()->for($caseA, 'case')->primary()->create(['date' => now()->subDays(400)->toDateString()]);

    // Contact B: last shoot 400 days ago + new booked project -> NOT dormant.
    $contactB = Contact::factory()->create(['name' => 'Berta Aktiv', 'email' => 'berta@example.test']);
    $caseBOld = ClientCase::factory()->booked()->create(['name' => 'Shooting Berta Alt']);
    $caseBOld->attachContact($contactB, CaseContactRole::Primary);
    Shoot::factory()->for($caseBOld, 'case')->primary()->create(['date' => now()->subDays(400)->toDateString()]);
    $caseBNew = ClientCase::factory()->booked()->create(['name' => 'Shooting Berta Neu']);
    Lead::factory()->for($caseBNew, 'case')->create([
        'stage' => LeadStage::Booked,
        'captured_at' => CarbonImmutable::parse('2026-12-01 10:00:00', 'Europe/Berlin'),
    ]);
    $caseBNew->attachContact($contactB, CaseContactRole::Primary);
    Shoot::factory()->for($caseBNew, 'case')->primary()->create(['date' => '2027-01-02']); // Also books S1!

    // Contact C: last shoot 400 days ago, DSGVO-erased -> NOT dormant.
    $contactC = Contact::factory()->create(['name' => 'Gelöscht', 'email' => null]);
    $contactC->forceFill(['dsgvo_erased_at' => now()->subMonth()])->save();
    $caseC = ClientCase::factory()->booked()->create(['name' => 'Alt Gelöscht']);
    $caseC->attachContact($contactC, CaseContactRole::Primary);
    Shoot::factory()->for($caseC, 'case')->primary()->create(['date' => now()->subDays(400)->toDateString()]);

    // S2 (2027-01-09) covered by StudioClosure.
    StudioClosure::create([
        'label' => 'Betriebsferien',
        'starts_on' => '2027-01-08',
        'ends_on' => '2027-01-10',
    ]);

    $props = $this->actingAs($admin, 'staff')->get('/')->assertOk()->viewData('page')['props'];

    expect($props['state'])->toBe('pipeline_empty')
        ->and($props['emptyPipeline']['daysSinceLastInquiry'])->toBe(19)
        ->and($props['emptyPipeline']['dormantContacts']['count'])->toBe(1)
        ->and($props['emptyPipeline']['dormantContacts']['href'])->toBe('/kontakte?filter=inaktiv');

    $saturdayDates = array_column($props['emptyPipeline']['freeSaturdays'], 'date');
    expect($saturdayDates)->not->toContain('2027-01-02')
        ->and($saturdayDates)->not->toContain('2027-01-09')
        ->and($saturdayDates)->toContain('2027-01-16');

    $filteredContacts = $this->actingAs($admin, 'staff')
        ->get('/kontakte?filter=inaktiv')
        ->assertOk()
        ->viewData('page')['props']['contacts'];

    expect(array_column($filteredContacts, 'id'))->toBe([$contactA->public_id]);
});

it('813-D4: enforces role permissions across Admin, Manager, Contributor and Reader', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-28 09:00:00', 'Europe/Berlin'));
    $admin = staffMember(StaffRole::Admin);
    $manager = staffMember(StaffRole::Manager);
    $contributor = staffMember(StaffRole::Contributor);
    $reader = staffMember(StaffRole::Reader);

    // Shoot 1 today: assigned to Contributor.
    $case1 = bookedContactProject();
    $shoot1 = Shoot::factory()->for($case1, 'case')->primary()->create([
        'date' => '2026-12-28',
        'call_time' => '11:00',
        'venue_name' => 'Park Jena',
    ]);
    CrewAssignment::factory()->for($shoot1)->create(['user_id' => $contributor->id]);
    app(CreateTask::class)->forCase($case1, [
        'title' => 'Objektive einpacken',
        'audience' => TaskAudience::Internal,
        'due_on' => '2026-12-28',
    ]);

    // Shoot 2 today: NOT assigned to Contributor, has overdue invoice.
    $case2 = ClientCase::factory()->booked()->create(['name' => 'Fremdes Shooting']);
    $contact2 = Contact::factory()->create(['name' => 'Fremd Kunde', 'email' => 'fremd@example.test']);
    $case2->attachContact($contact2, CaseContactRole::Primary);
    Shoot::factory()->for($case2, 'case')->primary()->create(['date' => '2026-12-28', 'call_time' => '15:00']);
    auric444cQuote($case2, 95_000, 0);
    $plan2 = app(CreatePaymentPlan::class)($case2, 95_000, ['2026-12-20']);
    $inv2 = app(IssueInvoice::class)($plan2->installments()->sole()->fresh())->fresh();
    $inv2->update(['due_on' => '2026-12-20']);
    app(CreateTask::class)->forCase($case2, [
        'title' => 'Fremde Aufgabe',
        'audience' => TaskAudience::Internal,
        'due_on' => '2026-12-28',
    ]);

    // Studio task assigned to Admin (not Contributor).
    app(CreateTask::class)->forStudio([
        'title' => 'Steuerberater anrufen',
        'due_on' => '2026-12-28',
        'assignee' => $admin->public_id,
    ]);

    // Open inquiry & accepted quote.
    $leadCase = ClientCase::factory()->create(['name' => 'Offene Anfrage']);
    Lead::factory()->for($leadCase, 'case')->create(['stage' => LeadStage::New]);
    $acceptedCase = ClientCase::factory()->create(['name' => 'Bereit zum Buchen']);
    Lead::factory()->for($acceptedCase, 'case')->create(['stage' => LeadStage::QuoteAccepted]);
    $accQuote = Quote::factory()->for($acceptedCase, 'case')->create(['status' => QuoteStatus::Draft]);
    QuoteItem::factory()->for($accQuote)->create(['quantity' => 1, 'unit_price' => 100_000]);
    $accQuote->recalculateTotal();
    $accQuote->forceFill(['status' => QuoteStatus::Accepted, 'accepted_at' => now()])->save();

    // Contributor: no KPIs, only Shoot 1 (without paymentSummary), only Shoot 1's task.
    $contribProps = $this->actingAs($contributor, 'staff')->get('/')->assertOk()->viewData('page')['props'];
    expect($contribProps['kpis'])->toBeNull()
        ->and(array_column($contribProps['day']['todayShoots'], 'projectId'))->toBe([$case1->public_id])
        ->and($contribProps['day']['todayShoots'][0]['paymentSummary'])->toBeNull()
        ->and(array_column($contribProps['todoItems'], 'kind'))->toBe(['task'])
        ->and($contribProps['todoItems'][0]['title'])->toBe('Objektive einpacken')
        ->and(integerIdPaths($contribProps))->toBe([]);

    $this->actingAs($contributor, 'staff')->postJson("/rechnungen/{$inv2->public_id}/telefon-aufgabe")->assertForbidden();
    $this->actingAs($contributor, 'staff')->getJson("/anfragen/{$leadCase->public_id}/antwort-vorschau")->assertForbidden();
    $this->actingAs($contributor, 'staff')->getJson("/anfragen/{$acceptedCase->public_id}/buchung-vorschau")->assertForbidden();

    // Reader: no KPIs, sees both shoots without paymentSummary, no overdue invoices, read-only on inquiries/tasks.
    $readerProps = $this->actingAs($reader, 'staff')->get('/')->assertOk()->viewData('page')['props'];
    expect($readerProps['kpis'])->toBeNull()
        ->and(count($readerProps['day']['todayShoots']))->toBe(2)
        ->and($readerProps['day']['todayShoots'][0]['paymentSummary'])->toBeNull()
        ->and(collect($readerProps['todoItems'])->where('kind', 'overdue_invoice')->count())->toBe(0)
        ->and(collect($readerProps['todoItems'])->firstWhere('kind', 'inquiry')['canReply'])->toBeFalse()
        ->and(collect($readerProps['todoItems'])->firstWhere('kind', 'accepted_quote')['canBook'])->toBeFalse()
        ->and(collect($readerProps['todoItems'])->firstWhere('kind', 'task')['canComplete'])->toBeFalse();

    $this->actingAs($reader, 'staff')->postJson("/rechnungen/{$inv2->public_id}/telefon-aufgabe")->assertForbidden();

    // Manager: sees KPIs, overdue invoice, can create call task, cannot book accepted quote.
    $managerProps = $this->actingAs($manager, 'staff')->get('/')->assertOk()->viewData('page')['props'];
    expect($managerProps['kpis'])->not->toBeNull()
        ->and(collect($managerProps['todoItems'])->firstWhere('kind', 'accepted_quote')['canBook'])->toBeFalse()
        ->and(collect($managerProps['todoItems'])->firstWhere('kind', 'overdue_invoice')['canCallTask'])->toBeTrue();

    // Admin: sees KPIs, can book accepted quote, preview endpoints return 200.
    $adminProps = $this->actingAs($admin, 'staff')->get('/')->assertOk()->viewData('page')['props'];
    expect($adminProps['kpis'])->not->toBeNull()
        ->and(collect($adminProps['todoItems'])->firstWhere('kind', 'accepted_quote')['canBook'])->toBeTrue();

    $this->actingAs($admin, 'staff')->getJson("/anfragen/{$leadCase->public_id}/antwort-vorschau")->assertOk();
    $this->actingAs($admin, 'staff')->getJson("/anfragen/{$acceptedCase->public_id}/buchung-vorschau")->assertOk();
});

it('813-STATES & DSGVO: renders full / no_shoot states, hides DSGVO-erased contacts, uses OpenStreetMap link without weather/departure, and shows real gallery image count without target', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-28 09:00:00', 'Europe/Berlin'));
    $admin = staffMember(StaffRole::Admin);

    $case = ClientCase::factory()->booked()->create(['name' => 'Familienshooting Brandt']);
    $erased = Contact::factory()->create(['name' => 'Geloescht Name', 'phone' => '+49 170 0000000']);
    $erased->forceFill(['dsgvo_erased_at' => now()->subDay()])->save();
    $active = Contact::factory()->create(['name' => 'Lisa Brandt', 'phone' => '+49 170 1234567']);
    $case->attachContact($erased, CaseContactRole::Primary);
    $case->attachContact($active, CaseContactRole::Partner);

    InternalNote::factory()->for($case, 'case')->create(['body' => 'Oma kommt erst 11:30']);
    $shoot = Shoot::factory()->for($case, 'case')->primary()->create([
        'date' => '2026-12-28',
        'call_time' => null, // ganztägig
        'venue_name' => 'Paradiespark',
        'venue_city' => 'Jena',
    ]);

    $propsFull = $this->actingAs($admin, 'staff')->get('/')->assertOk()->viewData('page')['props'];
    $todayShoot = $propsFull['day']['todayShoots'][0];

    expect($propsFull['state'])->toBe('full')
        ->and($todayShoot['time'])->toBeNull()
        ->and($todayShoot['mapsUrl'])->toContain('openstreetmap.org')
        ->and($todayShoot)->not->toHaveKeys(['weather', 'departureTime'])
        ->and($todayShoot['people'])->toBe('Lisa Brandt')
        ->and($todayShoot['phone'])->toBe('+49 170 1234567')
        ->and($todayShoot['importantNote'])->toBe('Oma kommt erst 11:30');

    // Move shoot to future -> state becomes no_shoot (with open inquiry so pipeline is not empty).
    $shoot->update(['date' => '2027-01-09', 'call_time' => '14:00']);
    $leadCase = ClientCase::factory()->create(['name' => 'Aktive Anfrage']);
    Lead::factory()->for($leadCase, 'case')->create(['stage' => LeadStage::New]);

    $gallery = Gallery::factory()->for($case, 'case')->create(['title' => 'Galerie Haas']);
    $set = $gallery->sets()->first();
    for ($i = 1; $i <= 3; $i++) {
        Asset::factory()->create([
            'gallery_id' => $gallery->id,
            'gallery_set_id' => $set->id,
            'key' => "draft/img-{$i}.jpg",
            'filename' => "img-{$i}.jpg",
            'status' => AssetStatus::Ready,
        ]);
    }

    $propsNoShoot = $this->actingAs($admin, 'staff')->get('/')->assertOk()->viewData('page')['props'];

    expect($propsNoShoot['state'])->toBe('no_shoot')
        ->and($propsNoShoot['day']['todayShoots'])->toBe([])
        ->and($propsNoShoot['day']['nextShoot']['date'])->toBe('2027-01-09')
        ->and($propsNoShoot['day']['nextShoot']['time'])->toBe('14:00')
        ->and(collect($propsNoShoot['day']['laterWork'])->first()['assetCount'])->toBe(3)
        ->and(collect($propsNoShoot['day']['laterWork'])->first())->not->toHaveKey('targetAssetCount');
});

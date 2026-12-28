<?php

use App\Automation\Actions\AdvanceWorkflowRun;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowRun;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Actions\ImportQuote;
use App\Quotes\Actions\RenderQuotePdf;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    StudioSettings::current()->forceFill(['timezone' => 'Europe/Berlin', 'workflows_paused' => false])->save();
    StudioSettings::forgetCurrent();
});

function sentQuoteWithWorkflow(
    string $validUntil = '2027-01-05',
    WorkflowMode $mode = WorkflowMode::Automatic,
    string $waitNode = 'vor_ablauf',
): array {
    $case = ClientCase::factory()->create();
    $contact = Contact::factory()->create(['email' => fake()->unique()->safeEmail()]);
    $case->attachContact($contact, CaseContactRole::Primary);

    $quote = Quote::factory()->for($case, 'case')->create([
        'status' => QuoteStatus::Sent,
        'number' => 'AN-2026-4',
        'sent_at' => now()->subDay(),
        'valid_until' => $validUntil,
        'total' => 64000,
        'net' => 64000,
        'intro' => '<p>Hallo</p>',
    ]);
    QuoteItem::factory()->for($quote)->create([
        'title' => 'Shooting',
        'quantity' => 1,
        'unit_price' => 64000,
    ]);

    $graph = json_decode((string) file_get_contents(resource_path('workflows/02-angebot.json')), true)['graph'];

    $definition = WorkflowDefinition::create([
        'key' => 'angebot-'.fake()->unique()->numberBetween(1, 99999),
        'name' => 'Angebot',
        'mode' => $mode,
    ]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'published_at' => now(),
        'graph' => $graph,
    ]);

    $run = WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => $waitNode === 'vor_ablauf' ? 'start' : $waitNode,
        'dedupe_key' => fake()->uuid(),
    ]);

    $run = app(AdvanceWorkflowRun::class)($run);

    return [$case, $contact, $quote->fresh(), $run->fresh(), $definition];
}

it('exposes the planned reminder date and expiry on a sent quote according to workflow mode and pause state', function () {
    $this->travelTo('2026-12-28 12:00:00');
    [$case, , $quote, $run, $definition] = sentQuoteWithWorkflow('2027-01-05', WorkflowMode::Automatic);

    $admin = staffMember(StaffRole::Admin);

    $props = $this->actingAs($admin, 'staff')
        ->get("/angebote/{$quote->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect(integerIdPaths($props))->toBe([])
        ->and($props['plannedReminder'])->toBe([
            'at' => $run->wake_at->toIso8601String(),
            'mode' => 'automatic',
        ]);

    $timelineByKind = collect($props['timeline'])->keyBy('kind');
    expect($timelineByKind->has('reminderPlanned'))->toBeTrue()
        ->and($timelineByKind['reminderPlanned']['next'])->toBeTrue()
        ->and($timelineByKind['reminderPlanned']['on'])->toBe($run->wake_at->toIso8601String())
        ->and($timelineByKind->has('expires'))->toBeTrue()
        ->and($timelineByKind['expires']['next'])->toBeTrue()
        ->and($timelineByKind['expires']['on'])->toBe('2027-01-05');

    $definition->update(['mode' => WorkflowMode::Draft]);
    $draftProps = $this->actingAs($admin, 'staff')->get("/angebote/{$quote->public_id}")->assertOk()->viewData('page')['props'];
    expect($draftProps['plannedReminder']['mode'])->toBe('draft');

    $definition->update(['mode' => WorkflowMode::Off]);
    $offProps = $this->actingAs($admin, 'staff')->get("/angebote/{$quote->public_id}")->assertOk()->viewData('page')['props'];
    expect($offProps['plannedReminder'])->toBeNull()
        ->and(collect($offProps['timeline'])->pluck('kind')->all())->not->toContain('reminderPlanned');

    $definition->update(['mode' => WorkflowMode::Automatic]);
    StudioSettings::current()->forceFill(['workflows_paused' => true])->save();
    StudioSettings::forgetCurrent();

    $pausedProps = $this->actingAs($admin, 'staff')->get("/angebote/{$quote->public_id}")->assertOk()->viewData('page')['props'];
    expect($pausedProps['plannedReminder'])->toBeNull()
        ->and(collect($pausedProps['timeline'])->pluck('kind')->all())->not->toContain('reminderPlanned');
});

it('omits planned reminder when workflow waits on a non-message task or quote is no longer sent', function () {
    $this->travelTo('2026-12-28 12:00:00');
    [, , $quote] = sentQuoteWithWorkflow('2027-01-05', WorkflowMode::Automatic, waitNode: 'ablauf');

    $admin = staffMember(StaffRole::Admin);

    $props = $this->actingAs($admin, 'staff')
        ->get("/angebote/{$quote->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['plannedReminder'])->toBeNull()
        ->and(collect($props['timeline'])->pluck('kind')->all())->not->toContain('reminderPlanned');

    [, $contact, $acceptedQuote] = sentQuoteWithWorkflow('2027-01-05', WorkflowMode::Automatic);
    app(AcceptQuote::class)($acceptedQuote, $contact, '127.0.0.1', signature: 'Lena');

    $acceptedProps = $this->actingAs($admin, 'staff')
        ->get("/angebote/{$acceptedQuote->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($acceptedProps['plannedReminder'])->toBeNull()
        ->and(collect($acceptedProps['timeline'])->pluck('kind')->all())->not->toContain('reminderPlanned')
        ->and(collect($acceptedProps['timeline'])->pluck('kind')->all())->not->toContain('expires');
});

it('extends a sent quote validity, reschedules waiting workflow runs, logs audit and sends no client mail', function () {
    $this->travelTo('2026-12-28 12:00:00');
    [$case, $contact, $quote, $run] = sentQuoteWithWorkflow('2027-01-05', WorkflowMode::Automatic);

    expect($run->wake_at->setTimezone('Europe/Berlin')->format('Y-m-d H:i'))->toBe('2027-01-02 09:00');

    $admin = staffMember(StaffRole::Admin);

    $this->actingAs($admin, 'staff')
        ->patch("/angebote/{$quote->public_id}/gueltigkeit", [
            'valid_until' => '2027-01-19',
            'expected_valid_until' => '2027-01-05',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $quote->refresh();
    $run->refresh();

    expect($quote->valid_until->toDateString())->toBe('2027-01-19')
        ->and($quote->status)->toBe(QuoteStatus::Sent)
        ->and($quote->total)->toBe(64000)
        ->and($quote->net)->toBe(64000)
        ->and($quote->intro)->toBe('<p>Hallo</p>')
        ->and($run->wake_at->setTimezone('Europe/Berlin')->format('Y-m-d H:i'))->toBe('2027-01-16 09:00');

    $log = AuditLog::query()->where('event', 'quote.validity_extended')->where('subject', $quote->public_id)->sole();
    expect($log->case_id)->toBe($case->id)
        ->and($log->actor_id)->toBe($admin->id)
        ->and($log->context['from'])->toBe('2027-01-05')
        ->and($log->context['to'])->toBe('2027-01-19');

    Notification::assertNothingSent();

    $props = $this->actingAs($admin, 'staff')
        ->get("/angebote/{$quote->public_id}")
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['quotes'][0]['validUntil'])->toBe('2027-01-19')
        ->and($props['plannedReminder']['at'])->toBe($run->wake_at->toIso8601String());

    $html = app(RenderQuotePdf::class)->html($quote->fresh(['items', 'case', 'paymentStages']));
    expect($html)->toContain('19.01.2027');
});

it('allows setting a future valid_until on a sent quote that had none', function () {
    $this->travelTo('2026-12-28 12:00:00');
    $case = ClientCase::factory()->create();
    $quote = Quote::factory()->for($case, 'case')->create([
        'status' => QuoteStatus::Sent,
        'sent_at' => now()->subDay(),
        'valid_until' => null,
    ]);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch("/angebote/{$quote->public_id}/gueltigkeit", [
            'valid_until' => '2027-01-10',
            'expected_valid_until' => null,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($quote->fresh()->valid_until->toDateString())->toBe('2027-01-10');
});

it('keeps every other field on a sent or expired quote immutable', function () {
    $this->travelTo('2026-12-28 12:00:00');
    [, , $quote] = sentQuoteWithWorkflow('2027-01-05');

    expect(fn () => $quote->update(['valid_until' => '2027-01-19']))->toThrow(RuntimeException::class);
    $quote->refresh();
    expect(fn () => $quote->update(['total' => 50000]))->toThrow(RuntimeException::class);
    $quote->refresh();
    expect(fn () => $quote->update(['intro' => '<p>Geändert</p>']))->toThrow(RuntimeException::class);

    $admin = staffMember(StaffRole::Admin);

    $this->actingAs($admin, 'staff')
        ->patch("/angebote/{$quote->public_id}/gueltigkeit", [
            'valid_until' => '2027-01-19',
            'total' => 100,
            'net' => 100,
            'intro' => '<p>Manipuliert</p>',
            'status' => QuoteStatus::Draft->value,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $quote->refresh();
    expect($quote->valid_until->toDateString())->toBe('2027-01-19')
        ->and($quote->total)->toBe(64000)
        ->and($quote->net)->toBe(64000)
        ->and($quote->intro)->toBe('<p>Hallo</p>')
        ->and($quote->status)->toBe(QuoteStatus::Sent);

    $expired = Quote::factory()->for($quote->case, 'case')->create([
        'status' => QuoteStatus::Expired,
        'valid_until' => '2026-12-20',
        'total' => 50000,
    ]);
    expect(fn () => $expired->update(['total' => 100]))->toThrow(RuntimeException::class);
});

it('rejects extending accepted, expired, superseded, draft, already-past sent, or imported quotes', function () {
    $this->travelTo('2026-12-28 12:00:00');
    $case = ClientCase::factory()->create();
    $admin = staffMember(StaffRole::Admin);

    $cases = [
        Quote::factory()->for($case, 'case')->create(['status' => QuoteStatus::Accepted, 'valid_until' => '2027-01-05']),
        Quote::factory()->for($case, 'case')->create(['status' => QuoteStatus::Expired, 'valid_until' => '2026-12-20']),
        Quote::factory()->for($case, 'case')->create(['status' => QuoteStatus::Superseded, 'valid_until' => '2027-01-05']),
        Quote::factory()->for($case, 'case')->create(['status' => QuoteStatus::Draft, 'valid_until' => '2027-01-05']),
        Quote::factory()->for($case, 'case')->create(['status' => QuoteStatus::Sent, 'valid_until' => '2026-12-27']),
    ];

    foreach ($cases as $quote) {
        $beforeDate = $quote->valid_until->toDateString();
        $beforeStatus = $quote->status;

        $this->actingAs($admin, 'staff')
            ->patch("/angebote/{$quote->public_id}/gueltigkeit", ['valid_until' => '2027-01-20'])
            ->assertSessionHasErrors('valid_until');

        expect($quote->fresh()->valid_until->toDateString())->toBe($beforeDate)
            ->and($quote->fresh()->status)->toBe($beforeStatus);
    }

    $imported = app(ImportQuote::class)([
        'number' => 'A-2019-99',
        'sent_on' => '2019-06-21',
        'status' => 'sent',
        'total' => 119_000,
        'vat_rate' => 1900,
    ], $case, null);

    $this->actingAs($admin, 'staff')
        ->patch("/angebote/{$imported->public_id}/gueltigkeit", ['valid_until' => '2027-01-20'])
        ->assertNotFound();

    expect(AuditLog::where('event', 'quote.validity_extended')->count())->toBe(0);
});

it('rejects past, equal, or earlier target dates when extending validity', function (string $target) {
    $this->travelTo('2026-12-28 12:00:00');
    [, , $quote] = sentQuoteWithWorkflow('2027-01-05');

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch("/angebote/{$quote->public_id}/gueltigkeit", ['valid_until' => $target])
        ->assertSessionHasErrors('valid_until');

    expect($quote->fresh()->valid_until->toDateString())->toBe('2027-01-05');
})->with([
    'in the past' => '2026-12-27',
    'earlier than current' => '2027-01-02',
    'same date' => '2027-01-05',
]);

it('prevents two-tab stale overwrites and races against client acceptance', function () {
    $this->travelTo('2026-12-28 12:00:00');
    [, , $quote] = sentQuoteWithWorkflow('2027-01-05');
    $admin = staffMember(StaffRole::Admin);

    // Tab A extends from 2027-01-05 to 2027-01-20.
    $this->actingAs($admin, 'staff')
        ->patch("/angebote/{$quote->public_id}/gueltigkeit", [
            'valid_until' => '2027-01-20',
            'expected_valid_until' => '2027-01-05',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    // Tab B still carries stale expected_valid_until = 2027-01-05 (even with a later target date).
    $this->actingAs($admin, 'staff')
        ->patch("/angebote/{$quote->public_id}/gueltigkeit", [
            'valid_until' => '2027-01-25',
            'expected_valid_until' => '2027-01-05',
        ])
        ->assertSessionHasErrors('valid_until');

    expect($quote->fresh()->valid_until->toDateString())->toBe('2027-01-20');

    // Tab A loads another sent quote; client accepts it in Tab B before Tab A submits.
    [, $contact, $racedQuote] = sentQuoteWithWorkflow('2027-01-05');
    app(AcceptQuote::class)($racedQuote, $contact, '127.0.0.1', signature: 'Lena');

    $this->actingAs($admin, 'staff')
        ->patch("/angebote/{$racedQuote->public_id}/gueltigkeit", [
            'valid_until' => '2027-01-20',
            'expected_valid_until' => '2027-01-05',
        ])
        ->assertSessionHasErrors('valid_until');

    expect($racedQuote->fresh()->status)->toBe(QuoteStatus::Accepted)
        ->and($racedQuote->fresh()->valid_until->toDateString())->toBe('2027-01-05');
});

it('enforces ManageQuotes authorization, authentication and tenant isolation on validity extension', function () {
    $this->travelTo('2026-12-28 12:00:00');
    [, , $quote] = sentQuoteWithWorkflow('2027-01-05');

    $this->patch("/angebote/{$quote->public_id}/gueltigkeit", ['valid_until' => '2027-01-20'])
        ->assertRedirect('/login');

    $reader = staffMember(StaffRole::Reader);
    $this->actingAs($reader, 'staff')
        ->patch("/angebote/{$quote->public_id}/gueltigkeit", ['valid_until' => '2027-01-20'])
        ->assertForbidden();

    $foreignQuotePublicId = (string) new Cuid2;
    DB::table('quotes')->insert([
        'tenant_id' => '00000000-0000-4000-8000-00000000dead',
        'public_id' => $foreignQuotePublicId,
        'case_id' => $quote->case_id,
        'status' => QuoteStatus::Sent->value,
        'pricing_mode' => 'classic',
        'currency' => 'EUR',
        'valid_until' => '2027-01-05',
        'total' => 1000,
        'discount_amount' => 0,
        'discount_hidden' => false,
        'net' => 1000,
        'time_sort_order' => 0,
        'vat_covers_time' => false,
        'is_addendum' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs(staffMember(StaffRole::Admin), 'staff')
        ->patch("/angebote/{$foreignQuotePublicId}/gueltigkeit", ['valid_until' => '2027-01-20'])
        ->assertNotFound();

    expect(DB::table('quotes')->where('public_id', $foreignQuotePublicId)->value('valid_until'))->toBe('2027-01-05')
        ->and($quote->fresh()->valid_until->toDateString())->toBe('2027-01-05');
});

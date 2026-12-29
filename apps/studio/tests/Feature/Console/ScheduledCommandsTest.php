<?php

use App\Crm\Actions\RemindDueTasks;
use App\Crm\Actions\RemindStalledLeads;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadOutcome;
use App\Crm\Enums\LeadStage;
use App\Crm\Enums\TaskAudience;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Crm\Models\Task;
use App\Crm\Notifications\Studio\LeadStalled;
use App\Crm\Notifications\Studio\TasksDue;
use App\Enums\StaffRole;
use App\Gallery\Actions\RemindGalleryExpiry;
use App\Gallery\Models\Gallery;
use App\Models\StudioSettings;
use App\Models\User;
use App\Notifications\Enums\NotificationMode;
use App\Notifications\NotificationService;
use App\Notifications\Support\NotificationPreferences;
use App\Payments\Actions\DetectOverdueInstallments;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Portal\Actions\RemindClientTasks;
use App\Portal\Notifications\TaskDue;
use App\Staff\Actions\RemindOnboarding;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

it('resolves every scheduled artisan command in Artisan::all()', function () {
    // Trigger Console Kernel schedule boot so both routes/console.php and
    // bootstrap/app.php::withSchedule() events are populated.
    $this->artisan('schedule:list')->assertSuccessful();

    $registered = Artisan::all();
    $events = app(Schedule::class)->events();

    expect($events)->not->toBeEmpty();

    $checked = 0;

    foreach ($events as $event) {
        if ($event->command === null) {
            continue;
        }

        preg_match("/artisan['\"]?\s+([\w:-]+)/", $event->command, $matches);
        $name = $matches[1] ?? null;

        expect($name)->not->toBeNull("Could not parse artisan command from {$event->command}")
            ->and(array_key_exists($name, $registered))->toBeTrue("Scheduled command [{$name}] is not registered in Artisan::all()");

        $checked++;
    }

    expect($checked)->toBeGreaterThan(0);
});

it('registers every Command class under app/ in Artisan::all()', function () {
    $registeredClasses = collect(Artisan::all())
        ->map(fn ($command) => $command::class)
        ->unique()
        ->all();

    $root = app_path();
    $missing = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $source = file_get_contents($file->getPathname());

        if (! preg_match('/^class\s+\w+\s+extends\s+Command\b/m', $source)) {
            continue;
        }

        $relative = substr($file->getPathname(), strlen($root) + 1, -4);
        $class = 'App\\'.str_replace(DIRECTORY_SEPARATOR, '\\', $relative);

        if ((new ReflectionClass($class))->isAbstract()) {
            continue;
        }

        if (! in_array($class, $registeredClasses, true)) {
            $missing[] = $class;
        }
    }

    expect($missing)->toBe([]);
});

it('runs the newly registered scheduled commands directly and via the schedule', function () {
    Notification::fake();
    config(['services.release_log.url' => null]);

    $this->artisan('schedule:list')->assertSuccessful();

    $commands = [
        'workflows:recover-runs' => null,
        'tasks:remind-due' => '06:30',
        'leads:remind-stalled' => '06:30',
        'notifications:send-morning-briefing' => '07:00',
        'releases:fetch' => '04:00',
    ];

    $tz = StudioSettings::current()->localTimezone();
    $events = collect(app(Schedule::class)->events());

    foreach ($commands as $signature => $time) {
        $this->artisan($signature)->assertSuccessful();

        $event = $events->first(fn ($e) => $e->command !== null && str_contains($e->command, $signature));
        expect($event)->not->toBeNull("Missing schedule event for {$signature}");

        if ($time !== null) {
            [$hour, $minute] = array_map('intval', explode(':', $time));
            $this->travelTo(CarbonImmutable::now($tz)->setTime($hour, $minute));
            expect($event->isDue(app()))->toBeTrue("{$signature} should be due at {$time} ({$tz})");
        }
    }
});

it('excludes closed cases and stops after 80 days in RemindClientTasks', function () {
    Notification::fake();

    $openContact = Contact::factory()->create(['email' => 'open@example.test']);
    $openCase = ClientCase::factory()->create(['portal_visible' => true]);
    $openCase->attachContact($openContact, CaseContactRole::Primary);

    $closedContact = Contact::factory()->create(['email' => 'closed@example.test']);
    $closedCase = ClientCase::factory()->create([
        'portal_visible' => true,
        'closed_at' => now()->subDay(),
        'close_outcome' => LeadOutcome::Declined,
    ]);
    $closedCase->attachContact($closedContact, CaseContactRole::Primary);

    $ancientContact = Contact::factory()->create(['email' => 'ancient@example.test']);
    $ancientCase = ClientCase::factory()->create(['portal_visible' => true]);
    $ancientCase->attachContact($ancientContact, CaseContactRole::Primary);

    $openTask = Task::factory()->due(now()->subDays(5)->toDateString())->create([
        'case_id' => $openCase->id,
        'audience' => TaskAudience::Client,
    ]);
    Task::factory()->due(now()->subDays(5)->toDateString())->create([
        'case_id' => $closedCase->id,
        'audience' => TaskAudience::Client,
    ]);
    Task::factory()->due(now()->subDays(85)->toDateString())->create([
        'case_id' => $ancientCase->id,
        'audience' => TaskAudience::Client,
    ]);

    app(RemindClientTasks::class)();

    Notification::assertSentTo($openContact, TaskDue::class);
    Notification::assertNotSentTo($closedContact, TaskDue::class);
    Notification::assertNotSentTo($ancientContact, TaskDue::class);
    expect($openTask->fresh()->client_reminders_sent)->toBe(2);
});

it('advances overdue counters via the data migration so the first scheduled run sends no historic backlog', function () {
    // Freeze inside 23:00-00:00 UTC where Europe/Berlin is already on the next calendar day.
    $this->travelTo('2026-12-28 23:30:00');
    Notification::fake();

    $today = now('Europe/Berlin');
    $staff = staffMember();
    app(NotificationPreferences::class)->setMode($staff, TasksDue::class, NotificationMode::Immediate);
    app(NotificationPreferences::class)->setMode($staff, LeadStalled::class, NotificationMode::Immediate);

    $client = Contact::factory()->create(['email' => 'client@example.test']);
    $openCase = ClientCase::factory()->create(['portal_visible' => true]);
    $openCase->attachContact($client, CaseContactRole::Primary);

    $overdueClientTask = Task::factory()->due($today->copy()->subDays(10)->toDateString())->create([
        'case_id' => $openCase->id,
        'audience' => TaskAudience::Client,
        'client_reminders_sent' => 0,
    ]);
    $ancientClientTask = Task::factory()->due($today->copy()->subDays(90)->toDateString())->create([
        'case_id' => $openCase->id,
        'audience' => TaskAudience::Client,
        'client_reminders_sent' => 0,
    ]);
    $overdueInternalTask = Task::factory()->due($today->copy()->subDays(5)->toDateString())->create([
        'assignee_id' => $staff->id,
        'audience' => TaskAudience::Internal,
        'reminders_sent' => 0,
        'title' => 'Overdue internal task',
    ]);
    $dueTodayInternalTask = Task::factory()->due($today->toDateString())->create([
        'assignee_id' => $staff->id,
        'audience' => TaskAudience::Internal,
        'reminders_sent' => 0,
        'title' => 'Due today internal task',
    ]);

    $stalledLead = Lead::factory()->atStage(LeadStage::Contacted, 10)->create([
        'captured_by_id' => $staff->id,
        'stalled_reminders_sent' => 0,
    ]);
    $ancientLead = Lead::factory()->atStage(LeadStage::Contacted, 90)->create([
        'captured_by_id' => $staff->id,
        'stalled_reminders_sent' => 0,
    ]);

    $migration = require database_path('migrations/2026_12_28_100000_advance_overdue_reminder_counters.php');
    $migration->up();

    expect($overdueClientTask->fresh()->client_reminders_sent)->toBe(3)
        ->and($overdueInternalTask->fresh()->reminders_sent)->toBe(3)
        ->and($dueTodayInternalTask->fresh()->reminders_sent)->toBe(0)
        ->and($stalledLead->fresh()->stalled_reminders_sent)->toBe(3)
        ->and($ancientLead->fresh()->stalled_reminders_sent)->toBe(0);

    // Scheduled run fires at 06:30 Europe/Berlin (05:30 UTC), when UTC and Berlin share the date.
    $this->travelTo('2026-12-29 05:30:00');

    $this->artisan('tasks:remind-due')->assertSuccessful();
    $this->artisan('leads:remind-stalled')->assertSuccessful();

    Notification::assertNotSentTo($client, TaskDue::class);
    Notification::assertNotSentTo($staff, LeadStalled::class);
    Notification::assertSentTo($staff, TasksDue::class);
    expect($dueTodayInternalTask->fresh()->reminders_sent)->toBe(1)
        ->and($overdueInternalTask->fresh()->reminders_sent)->toBe(3)
        ->and($ancientClientTask->fresh()->client_reminders_sent)->toBeGreaterThan(0);
});

it('counts a client reminder before sending and keeps going when one send fails', function () {
    $first = Contact::factory()->create(['email' => 'a@example.test']);
    $second = Contact::factory()->create(['email' => 'b@example.test']);
    $tasks = collect([$first, $second])->map(function (Contact $contact) {
        $case = ClientCase::factory()->create(['portal_visible' => true]);
        $case->attachContact($contact, CaseContactRole::Primary);

        return Task::factory()->due(now()->subDays(5)->toDateString())->create(['case_id' => $case->id, 'audience' => TaskAudience::Client]);
    });

    $sent = [];
    $this->mock(NotificationService::class, function ($mock) use (&$sent, $first) {
        $mock->shouldReceive('send')->andReturnUsing(function ($contact) use (&$sent, $first) {
            if ($contact->is($first)) {
                throw new RuntimeException('smtp down');
            }

            $sent[] = $contact->email;
        });
    });

    app(RemindClientTasks::class)();

    expect($sent)->toBe(['b@example.test'])
        ->and($tasks->map(fn (Task $task) => $task->fresh()->client_reminders_sent)->all())->toBe([2, 2]);
});

it('never sends duplicate studio task, stalled lead, payment or gallery expiry reminders across failures or repeat runs', function () {
    StudioSettings::query()->update(['tax_number' => '22/123/45678']);
    StudioSettings::forgetCurrent();
    $staffA = staffMember();
    $staffB = staffMember();

    $case = bookedContactProject();
    $contact = $case->primaryContact();
    $contact->update(['email' => 'kunde@example.test']);

    $taskA = Task::factory()->due(now()->subDays(3)->toDateString())->create([
        'case_id' => $case->id,
        'audience' => TaskAudience::Internal,
        'assignee_id' => $staffA->id,
    ]);
    $taskB = Task::factory()->due(now()->subDays(3)->toDateString())->create([
        'case_id' => $case->id,
        'audience' => TaskAudience::Internal,
        'assignee_id' => $staffB->id,
    ]);

    $leadCase = ClientCase::factory()->create();
    $lead = Lead::factory()->for($leadCase, 'case')->create([
        'stage' => LeadStage::New->value,
        'stage_entered_at' => now()->subDays(5),
    ]);

    $plan = PaymentPlan::factory()->for($case, 'case')->create(['total' => 50_000]);
    $rate = PaymentInstallment::factory()->for($plan, 'plan')->create([
        'amount' => 50_000,
        'due_on' => now()->addDays(2)->toDateString(),
    ]);
    app(IssueInvoice::class)($rate);

    $gallery = Gallery::factory()->for($case, 'case')->create([
        'expiry_reminder' => true,
        'expires_at' => now()->addDays(5)->toDateString(),
    ]);
    $gallery->publish();

    $attempts = [];
    $this->mock(NotificationService::class, function ($mock) use (&$attempts, $staffA) {
        $mock->shouldReceive('send')->andReturnUsing(function ($recipient, $notification) use (&$attempts, $staffA) {
            $key = get_class($notification).':'.$recipient->getKey();
            $attempts[$key] = ($attempts[$key] ?? 0) + 1;

            if ($recipient->is($staffA) && $attempts[$key] === 1) {
                throw new RuntimeException('transient mail failure');
            }
        });
    });

    // First pass: staffA fails once, staffB succeeds; counters are already claimed before sending.
    app(RemindDueTasks::class)();
    app(RemindStalledLeads::class)();
    app(DetectOverdueInstallments::class)();
    app(RemindGalleryExpiry::class)();

    // Second pass immediately afterwards must send zero duplicate reminders.
    $beforeSecond = $attempts;
    app(RemindDueTasks::class)();
    app(RemindStalledLeads::class)();
    app(DetectOverdueInstallments::class)();
    app(RemindGalleryExpiry::class)();

    expect($attempts)->toBe($beforeSecond)
        ->and($taskA->fresh()->reminders_sent)->toBe(2)
        ->and($taskB->fresh()->reminders_sent)->toBe(2)
        ->and($lead->fresh()->stalled_reminders_sent)->toBe(2)
        ->and($rate->fresh()->before_due_reminder_sent_at)->not->toBeNull()
        ->and($gallery->fresh()->expiry_reminded_at)->not->toBeNull();
});

it('claims onboarding_reminder_sent_at atomically even when StudioSettings cache is stale', function () {
    Notification::fake();

    $owner = User::factory()->create([
        'role' => StaffRole::Admin,
        'created_at' => now()->subDays(3),
    ]);
    $settings = StudioSettings::query()->firstOrFail();
    $settings->update(['onboarding_completed_at' => null, 'onboarding_reminder_sent_at' => null]);
    StudioSettings::forgetCurrent();

    // Prime cache with unsent state, then mark sent directly in DB (simulating concurrent worker).
    StudioSettings::current();
    StudioSettings::query()->whereKey($settings->id)->update(['onboarding_reminder_sent_at' => now()]);

    expect(app(RemindOnboarding::class)())->toBe(0);
    Notification::assertNothingSent();
});

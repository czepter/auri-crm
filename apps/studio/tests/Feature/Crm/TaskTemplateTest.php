<?php

use App\Crm\Actions\ApplyTaskTemplates;
use App\Crm\Actions\BookCase;
use App\Crm\Enums\TaskAudience;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Crm\Models\TaskTemplate;
use App\Models\User;
use App\Settings\Actions\UpdateStudioSetting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(fn () => Cache::store('redis')->flush());

it('anchors each template to its matching shoot date, skips cancelled shoots and inactive templates', function () {
    $project = ClientCase::factory()->create();
    $engagement = Shoot::factory()->for($project, 'case')->on('2026-03-22')->create(['kind' => 'Verlobungsshooting']);
    $wedding = Shoot::factory()->for($project, 'case')->on('2026-06-14')->primary()->create(['kind' => 'Hochzeitstag']);
    Shoot::factory()->for($project, 'case')->cancelled('Abgesagt')->create();

    TaskTemplate::factory()->offset(-1)->create(['title' => 'Crew-Briefing verschicken', 'audience' => TaskAudience::Client]);
    TaskTemplate::factory()->offset(-7)->forKind('hochzeitstag')->create(['title' => 'Familienliste einholen']);
    TaskTemplate::factory()->inactive()->create(['title' => 'Inaktiv']);

    app(ApplyTaskTemplates::class)($project);

    expect(Task::count())->toBe(3)
        ->and(Task::where('shoot_id', $engagement->id)->sole()->due_on->format('Y-m-d'))->toBe('2026-03-21')
        ->and(Task::where('shoot_id', $engagement->id)->sole()->audience)->toBe(TaskAudience::Client)
        ->and(Task::where('title', 'Familienliste einholen')->sole()->shoot_id)->toBe($wedding->id)
        ->and(Task::where('title', 'Familienliste einholen')->sole()->due_on->format('Y-m-d'))->toBe('2026-06-07');
});

it('is idempotent and preserves manual title and due-date edits on re-run', function () {
    $project = ClientCase::factory()->create();
    Shoot::factory()->for($project, 'case')->on('2026-06-14')->create();
    TaskTemplate::factory()->offset(-1)->create(['title' => 'Crew-Briefing verschicken']);

    app(ApplyTaskTemplates::class)($project);
    Task::sole()->update(['title' => 'Briefing mit Nina', 'due_on' => '2026-06-01']);

    app(ApplyTaskTemplates::class)($project);

    $task = Task::sole();
    expect(Task::count())->toBe(1)
        ->and($task->title)->toBe('Briefing mit Nina')
        ->and($task->due_on->format('Y-m-d'))->toBe('2026-06-01');
});

it('rolls due dates landing on non-working days forward to the next configured working day', function () {
    $owner = User::factory()->create();
    app(UpdateStudioSetting::class)('working_days', [1, 2, 3, 4, 5], $owner);

    $project = ClientCase::factory()->create();
    Shoot::factory()->for($project, 'case')->on('2026-06-15')->create(); // Monday
    TaskTemplate::factory()->offset(-2)->create(['title' => 'Technik-Check']); // Saturday -> rolls to Monday
    TaskTemplate::factory()->offset(0)->create(['title' => 'Am Tag']); // Monday -> untouched

    app(ApplyTaskTemplates::class)($project);

    expect(Task::where('title', 'Technik-Check')->sole()->due_on->format('Y-m-d'))->toBe('2026-06-15')
        ->and(Task::where('title', 'Am Tag')->sole()->due_on->format('Y-m-d'))->toBe('2026-06-15');
});

it('previews the same due dates the real booking action produces', function () {
    TaskTemplate::factory()->offset(-1)->create(['title' => 'Crew-Briefing verschicken']);
    TaskTemplate::factory()->offset(-7)->forKind('Hochzeitstag')->create(['title' => 'Familienliste einholen']);
    TaskTemplate::factory()->offset(14)->forKind('Verlobungsshooting')->create(['title' => 'Nicht anwendbar']);

    $preview = app(ApplyTaskTemplates::class)->preview(CarbonImmutable::parse('2026-06-14'), 'Hochzeitstag');

    $project = ClientCase::factory()->create();
    Shoot::factory()->for($project, 'case')->on('2026-06-14')->create(['kind' => 'Hochzeitstag']);
    app(BookCase::class)($project, User::factory()->create());

    $actual = Task::query()->orderBy('title')->get()
        ->map(fn (Task $task) => ['title' => $task->title, 'dueOn' => $task->due_on?->format('Y-m-d')])
        ->values()->all();

    expect(collect($preview)->sortBy('title')->values()->all())->toBe($actual);
});

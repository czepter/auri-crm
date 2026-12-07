<?php

use App\Crm\Enums\TaskAudience;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Task;
use App\Enums\Capability;
use App\Integration\Models\ApiToken;
use App\Models\User;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => useSurface(Surface::API));

// #401: tasks on the api surface, mirroring App\Crm\Http\Controllers\
// TaskController.
it('creates a task on a project with a fixed due date', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageTasks)->create();
    $project = ClientCase::factory()->create();

    $response = $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'task-1')
        ->postJson("/api/cases/{$project->public_id}/tasks", [
            'title' => 'Crew-Briefing verschicken',
            'audience' => 'internal',
            'due_on' => '2019-07-01',
        ]);

    $response->assertCreated();

    expect($response->json('data.title'))->toBe('Crew-Briefing verschicken')
        ->and($response->json('data.dueOn'))->toBe('2019-07-01')
        ->and($response->json('data.projectId'))->toBe($project->public_id)
        ->and(integerIdPaths($response->json()))->toBe([]);
});

it('refuses a task write to a token that does not hold ManageTasks', function () {
    $token = ApiToken::factory()->withScopes(Capability::ViewAllCases)->create();
    $project = ClientCase::factory()->create();

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'task-forbidden')
        ->postJson("/api/cases/{$project->public_id}/tasks", ['title' => 'X', 'audience' => 'internal'])
        ->assertForbidden();
});

it('lists a project’s open tasks', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageTasks)->create();
    $project = ClientCase::factory()->create();
    Task::factory()->for($project, 'case')->create(['title' => 'Offen']);
    Task::factory()->for($project, 'case')->done()->create(['title' => 'Erledigt']);

    $response = $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->getJson("/api/cases/{$project->public_id}/tasks?done=false");

    $response->assertOk();

    expect(collect($response->json('data'))->pluck('title')->all())->toBe(['Offen']);
});

it('completes a task, reopens it, and refuses completion while blocked', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageTasks)->create();
    $project = ClientCase::factory()->create();
    $predecessor = Task::factory()->for($project, 'case')->create();
    $task = Task::factory()->for($project, 'case')->create(['depends_on_task_id' => $predecessor->id]);

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'complete-blocked')
        ->postJson("/api/tasks/{$task->public_id}/complete")
        ->assertUnprocessable();

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'complete-predecessor')
        ->postJson("/api/tasks/{$predecessor->public_id}/complete")
        ->assertOk();

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'complete-task')
        ->postJson("/api/tasks/{$task->public_id}/complete")
        ->assertOk();

    expect($task->fresh()->isDone())->toBeTrue();

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'reopen-task')
        ->postJson("/api/tasks/{$task->public_id}/reopen")
        ->assertOk();

    expect($task->fresh()->isDone())->toBeFalse();
});

it('assigns a task and sets its dependency', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageTasks)->create();
    $project = ClientCase::factory()->create();
    $user = User::factory()->create();
    $predecessor = Task::factory()->for($project, 'case')->create();
    $task = Task::factory()->for($project, 'case')->create();

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'assign-1')
        ->postJson("/api/tasks/{$task->public_id}/assign", ['assignee' => $user->public_id])
        ->assertOk();

    expect($task->fresh()->assignee_id)->toBe($user->id);

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'depend-1')
        ->postJson("/api/tasks/{$task->public_id}/depend", ['depends_on' => $predecessor->public_id])
        ->assertOk();

    expect($task->fresh()->depends_on_task_id)->toBe($predecessor->id);
});

it('refuses a dependency that would cycle', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageTasks)->create();
    $project = ClientCase::factory()->create();
    $a = Task::factory()->for($project, 'case')->create();
    $b = Task::factory()->for($project, 'case')->create(['depends_on_task_id' => $a->id]);

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'depend-cycle')
        ->postJson("/api/tasks/{$a->public_id}/depend", ['depends_on' => $b->public_id])
        ->assertUnprocessable();
});

it('deletes a task', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageTasks)->create();
    $task = Task::factory()->create();

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'delete-task')
        ->deleteJson("/api/tasks/{$task->public_id}")
        ->assertNoContent();

    expect(Task::find($task->id))->toBeNull();
});

it('creates a studio task without a project', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageTasks)->create();
    $contact = Contact::factory()->create();

    $response = $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'studio-task-1')
        ->postJson('/api/tasks', [
            'title' => 'Kooperation anbieten',
            'description' => 'Nach dem Messebesuch nachfassen.',
            'due_on' => '2027-04-06',
            'contact' => $contact->public_id,
        ]);

    $response->assertCreated();

    $task = Task::sole();

    expect($task->case_id)->toBeNull()
        ->and($task->audience)->toBe(TaskAudience::Internal)
        ->and($response->json('data.projectId'))->toBeNull()
        ->and($response->json('data.contactId'))->toBe($contact->public_id)
        ->and($response->json('data.description'))->toBe('Nach dem Messebesuch nachfassen.')
        ->and(ClientCase::count())->toBe(0);
});

it('stores a description on a project task', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageTasks)->create();
    $project = ClientCase::factory()->create();

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'task-description')
        ->postJson("/api/cases/{$project->public_id}/tasks", ['title' => 'X', 'audience' => 'internal', 'description' => 'Details'])
        ->assertCreated()
        ->assertJsonPath('data.description', 'Details');
});

it('refuses what a studio task cannot carry', function (string $field, mixed $value) {
    $token = ApiToken::factory()->withScopes(Capability::ManageTasks)->create();

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'studio-task-'.$field)
        ->postJson('/api/tasks', ['title' => 'X', $field => $value])
        ->assertUnprocessable();

    expect(Task::count())->toBe(0);
})->with([
    'audience' => ['audience', 'client'],
    'anchor' => ['anchor', 'stage:booked'],
    'shoot' => ['shoot', 'x'],
    'depends_on' => ['depends_on', 'x'],
]);

it('refuses the studio task routes to a token without ManageTasks', function () {
    $token = ApiToken::factory()->withScopes(Capability::ViewAllCases)->create();

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'studio-task-forbidden')
        ->postJson('/api/tasks', ['title' => 'X'])
        ->assertForbidden();

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->getJson('/api/tasks')
        ->assertForbidden();
});

it('lists only studio tasks, narrowed by done and contact', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageTasks)->create();
    $contact = Contact::factory()->create();
    Task::factory()->for(ClientCase::factory(), 'case')->create(['title' => 'Projekt']);
    Task::factory()->create(['case_id' => null, 'title' => 'Offen', 'contact_id' => $contact->id]);
    Task::factory()->done()->create(['case_id' => null, 'title' => 'Erledigt']);
    Task::factory()->create(['case_id' => null, 'title' => 'Andere']);

    $titles = fn (string $query) => collect($this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->getJson("/api/tasks{$query}")->assertOk()->json('data'))->pluck('title')->sort()->values()->all();

    expect($titles(''))->toBe(['Andere', 'Erledigt', 'Offen'])
        ->and($titles('?done=false'))->toBe(['Andere', 'Offen'])
        ->and($titles("?contact={$contact->public_id}"))->toBe(['Offen']);
});

it('depends studio tasks on each other but not on a project task', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageTasks)->create();
    $first = Task::factory()->create(['case_id' => null]);
    $second = Task::factory()->create(['case_id' => null]);
    $projectTask = Task::factory()->for(ClientCase::factory(), 'case')->create();

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'studio-depend-ok')
        ->postJson("/api/tasks/{$second->public_id}/depend", ['depends_on' => $first->public_id])
        ->assertOk();

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'studio-depend-project')
        ->postJson("/api/tasks/{$first->public_id}/depend", ['depends_on' => $projectTask->public_id])
        ->assertUnprocessable();
});

it('changes only the fields sent and keeps assignment, dependency and reminders', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageTasks)->create();
    $user = User::factory()->create();
    $predecessor = Task::factory()->create(['case_id' => null]);
    $task = Task::factory()->create([
        'case_id' => null,
        'title' => 'Alt',
        'description' => 'Plan',
        'due_on' => '2027-01-10',
        'assignee_id' => $user->id,
        'depends_on_task_id' => $predecessor->id,
        'reminders_sent' => 2,
    ]);

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'update-due')
        ->patchJson("/api/tasks/{$task->public_id}", ['due_on' => '2027-04-06'])
        ->assertOk()
        ->assertJsonPath('data.dueOn', '2027-04-06');

    expect($task->fresh())
        ->title->toBe('Alt')
        ->description->toBe('Plan')
        ->assignee_id->toBe($user->id)
        ->depends_on_task_id->toBe($predecessor->id)
        ->reminders_sent->toBe(2);

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'update-text')
        ->patchJson("/api/tasks/{$task->public_id}", ['title' => 'Neu', 'description' => null])
        ->assertOk();

    expect($task->fresh())->title->toBe('Neu')->description->toBeNull()->due_on->toDateString()->toBe('2027-04-06');
});

it('replaces an anchor only when the day changes, and clears the date on null', function () {
    $token = ApiToken::factory()->withScopes(Capability::ManageTasks)->create();
    $task = Task::factory()->create(['due_on' => '2027-01-10', 'due_anchor' => 'stage:booked', 'due_offset_days' => 3]);

    $patch = fn (string $key, array $body) => $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', $key)
        ->patchJson("/api/tasks/{$task->public_id}", $body)
        ->assertOk();

    $patch('anchor-same', ['due_on' => '2027-01-10']);
    expect($task->fresh())->due_anchor->toBe('stage:booked')->due_offset_days->toBe(3);

    $patch('anchor-new', ['due_on' => '2027-01-20']);
    expect($task->fresh())->due_anchor->toBeNull()->due_offset_days->toBeNull();

    $patch('anchor-null', ['due_on' => null]);
    expect($task->fresh()->due_on)->toBeNull();
});

it('refuses a task update to a token that does not hold ManageTasks', function () {
    $token = ApiToken::factory()->withScopes(Capability::ViewAllCases)->create();
    $task = Task::factory()->create();

    $this->withHeader('Authorization', 'Bearer '.bearerToken($token))
        ->withHeader('Idempotency-Key', 'update-forbidden')
        ->patchJson("/api/tasks/{$task->public_id}", ['title' => 'X'])
        ->assertForbidden();
});

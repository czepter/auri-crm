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
use App\Crm\Models\Task;
use App\Enums\StaffRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());

function manualSendRun(array $params, WorkflowMode $mode = WorkflowMode::Automatic): WorkflowRun
{
    $definition = WorkflowDefinition::create(['key' => fake()->unique()->slug(2), 'name' => 'Anfrage', 'mode' => $mode]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'graph' => ['schema_version' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'params' => ['kind' => 'event', 'event' => 'inquiry_received', 'filters' => []], 'next' => 'senden'],
            ['id' => 'senden', 'type' => 'action', 'params' => $params, 'next' => 'end'],
            ['id' => 'end', 'type' => 'end', 'params' => []],
        ]],
        'published_at' => now(),
    ]);
    $case = ClientCase::factory()->create();
    $case->attachContact(Contact::factory()->create(['name' => 'Lena Berg', 'phone' => '0171 2345678']), CaseContactRole::Primary);

    return app(AdvanceWorkflowRun::class)(WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'status' => WorkflowRunStatus::Running,
        'current_node_id' => 'start',
        'dedupe_key' => 'inquiry_received:1',
    ]));
}

it('turns a send-by-hand step into a task and logs the tick as sent by hand once', function () {
    $run = manualSendRun(['kind' => 'manual_send', 'channel' => 'sms', 'body' => 'dein Termin steht.']);
    $task = Task::where('workflow_run_id', $run->id)->sole();

    expect($task)->title->toBe('SMS senden')
        ->send_channel->toBe('sms')
        ->description->toBe("Guten Tag Lena Berg,\n\ndein Termin steht.")
        ->and($task->contact->name)->toBe('Lena Berg')
        ->and(Notification::sentNotifications())->toBe([]);

    $admin = staffMember(StaffRole::Admin);
    $this->actingAs($admin, 'staff')->post("/aufgaben/{$task->public_id}/erledigt")->assertRedirect();
    $this->actingAs($admin, 'staff')->post("/aufgaben/{$task->public_id}/wieder-oeffnen");
    $this->actingAs($admin, 'staff')->post("/aufgaben/{$task->public_id}/erledigt");

    expect($run->logs()->where('reason_text', 'Von Hand gesendet')->get())->toHaveCount(1)
        ->and($run->logs()->where('reason_text', 'Von Hand gesendet')->sole()->channel)->toBe('sms');
});

it('falls back to a send-by-hand task for WhatsApp without opt-in', function () {
    $run = manualSendRun(['kind' => 'message', 'channel' => 'whatsapp', 'body' => 'dein Termin steht.', 'stop_on_reply' => false]);

    expect(Task::where('workflow_run_id', $run->id)->sole())
        ->title->toBe('WhatsApp senden')
        ->send_channel->toBe('whatsapp')
        ->and($run->refresh()->status)->toBe(WorkflowRunStatus::Done);
});

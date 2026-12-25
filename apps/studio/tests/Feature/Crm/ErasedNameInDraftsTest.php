<?php

use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Payments\Models\PaymentPlan;
use App\Privacy\Actions\EraseContactDsgvo;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function openDraft(ClientCase $case, array $contacts, string $subject, string $body, string $status = 'open'): WorkflowDraft
{
    $definition = WorkflowDefinition::create(['key' => fake()->unique()->slug(2), 'name' => 'Nachfassen', 'mode' => WorkflowMode::Draft]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'published_at' => now(),
        'graph' => ['schema_version' => 1, 'nodes' => [['id' => 'end', 'type' => 'end', 'params' => []]]],
    ]);
    $run = WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'status' => WorkflowRunStatus::Waiting,
        'current_node_id' => 'end',
        'dedupe_key' => fake()->uuid(),
    ]);

    return WorkflowDraft::create([
        'workflow_run_id' => $run->id,
        'case_id' => $case->id,
        'node_id' => 'a1',
        'effect_key' => fake()->uuid(),
        'channel' => 'mail',
        'subject' => $subject,
        'body' => $body,
        'contact_ids' => collect($contacts)->pluck('id')->all(),
        'missing' => [],
        'status' => $status,
    ]);
}

it('deletes open drafts to or naming an erased contact and keeps the others', function () {
    $lena = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $tom = Contact::factory()->create(['name' => 'Tom Kowalski', 'email' => 'tom@example.test']);
    $shared = ClientCase::factory()->create(['name' => 'Hochzeit']);
    $shared->attachContact($lena, CaseContactRole::Primary);
    $shared->attachContact($tom, CaseContactRole::Partner);
    $booked = ClientCase::factory()->create(['name' => 'Portrait']);
    $booked->attachContact($lena, CaseContactRole::Primary);
    PaymentPlan::factory()->for(markBooked($booked), 'case')->create(['total' => 100000]);
    $elsewhere = ClientCase::factory()->create(['name' => 'Familie']);
    $elsewhere->attachContact($tom, CaseContactRole::Primary);

    $toBoth = openDraft($shared, [$lena, $tom], 'Euer Termin', "Hallo Lena und Tom,\n\nbis bald.");
    $greetsHer = openDraft($shared, [$tom], 'Termin', "Guten Tag Lena Meier,\n\nbis bald.");
    $lastName = openDraft($shared, [$tom], 'Frau Meier', "Hallo Tom,\n\nbis bald.");
    $address = openDraft($shared, [$tom], 'Termin', "Hallo Tom,\n\nKopie an lena@example.test.");
    $toHerOnBooked = openDraft($booked, [$lena], 'Rate', "Hallo,\n\ndie Rate ist fällig.");
    $partnerOnly = openDraft($shared, [$tom], 'Termin', "Hallo Tom,\n\nMagdalena bringt die Ringe.");
    $otherCase = openDraft($elsewhere, [$tom], 'Familie', "Hallo Tom,\n\nbis bald.");
    $decided = openDraft($shared, [$lena, $tom], 'Gesendet', "Hallo Lena und Tom,\n\nbis bald.", 'sent');

    app(EraseContactDsgvo::class)($lena);

    expect(WorkflowDraft::query()->whereKey([$toBoth->id, $greetsHer->id, $lastName->id, $address->id, $toHerOnBooked->id])->exists())->toBeFalse()
        ->and($partnerOnly->fresh()->only(['subject', 'body', 'contact_ids', 'status']))->toBe($partnerOnly->only(['subject', 'body', 'contact_ids', 'status']))
        ->and($otherCase->fresh()->only(['subject', 'body', 'contact_ids', 'status']))->toBe($otherCase->only(['subject', 'body', 'contact_ids', 'status']))
        ->and($decided->fresh())->not->toBeNull();
});

<?php

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GalleryVersion;
use App\Media\Models\DownloadEvent;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Privacy\Actions\ExportContactDsgvoData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('media');
});

function exportedProject(Contact $contact, ?Contact $partner = null): ClientCase
{
    $project = ClientCase::factory()->create(['name' => 'Meier Hochzeit', 'field_values' => ['hochzeitsort' => 'Schloss Eutin'], 'closed_at' => now(), 'close_outcome' => 'lost', 'close_reason' => 'Preis']);
    $project->attachContact($contact, CaseContactRole::Primary);
    if ($partner !== null) {
        $project->attachContact($partner, CaseContactRole::Partner);
    }

    return $project;
}

function exportedTraces(Contact $contact, ClientCase $project): void
{
    $quote = Quote::factory()->create(['case_id' => $project->id, 'status' => QuoteStatus::Draft]);
    $quote->forceFill([
        'status' => QuoteStatus::Accepted,
        'accepted_at' => now(),
        'accepted_ip' => '203.0.113.7',
        'accepted_by_contact_id' => $contact->id,
        'recipient_contact_id' => $contact->id,
        'recipient_street' => 'Hafenstraße 5',
        'recipient_postcode' => '23701',
        'recipient_city' => 'Eutin',
    ])->saveQuietly();

    $gallery = Gallery::factory()->for($project, 'case')->create();
    $version = GalleryVersion::factory()->for($gallery)->create();
    $guest = GalleryGuest::forGallery($gallery, $contact->email, $contact->name);
    DownloadEvent::factory()->create([
        'gallery_version_id' => $version->id,
        'zip_build_id' => null,
        'requester_identifier' => $guest->identifier,
        'ip' => '198.51.100.9',
    ]);

    $definition = WorkflowDefinition::create(['key' => 'nachfassen', 'name' => 'Nachfassen', 'mode' => WorkflowMode::Draft]);
    $workflowVersion = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'published_at' => now(),
        'graph' => ['schema_version' => 1, 'nodes' => [['id' => 'end', 'type' => 'end', 'params' => []]]],
    ]);
    $run = WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $workflowVersion->id,
        'case_id' => $project->id,
        'status' => WorkflowRunStatus::Waiting,
        'current_node_id' => 'end',
        'dedupe_key' => 'k1',
    ]);
    WorkflowDraft::create([
        'workflow_run_id' => $run->id,
        'case_id' => $project->id,
        'node_id' => 'a1',
        'effect_key' => 'e1',
        'channel' => 'mail',
        'subject' => 'Entwurf-Betreff',
        'body' => 'Entwurf-Text',
        'contact_ids' => [$contact->id],
        'missing' => [],
        'status' => 'sent',
    ]);
    AutomationRun::create([
        'anchorable_type' => ClientCase::class,
        'anchorable_id' => $project->id,
        'idempotency_key' => 'r1',
        'fired_at' => now(),
        'status' => AutomationRunStatus::Sent,
        'subject' => 'Lauf-Betreff',
        'body' => 'Lauf-Text',
        'contact_ids' => [$contact->id],
    ]);
}

it('exports what the erasure removes: quote traces, download ip, drafts, runs, close reason and case fields', function () {
    $contact = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $project = exportedProject($contact);
    exportedTraces($contact, $project);

    $json = json_encode((new ExportContactDsgvoData)($contact), JSON_UNESCAPED_UNICODE);

    expect($json)->toContain('203.0.113.7', 'Hafenstraße 5', '198.51.100.9', 'Entwurf-Text', 'Lauf-Text', 'Schloss Eutin', 'Preis');

    app(EraseContactDsgvo::class)($contact->fresh());

    $after = json_encode((new ExportContactDsgvoData)($contact->fresh()), JSON_UNESCAPED_UNICODE);

    expect($after)->not->toContain('203.0.113.7')
        ->not->toContain('Hafenstraße 5')
        ->not->toContain('198.51.100.9')
        ->not->toContain('Entwurf-Text')
        ->not->toContain('Lauf-Text')
        ->not->toContain('Schloss Eutin');
});

it('keeps the close reason and case fields of a shared project out of the export', function () {
    $contact = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $partner = Contact::factory()->create(['name' => 'Tom Meier', 'email' => 'tom@example.test']);
    $project = exportedProject($contact, $partner);

    $json = json_encode((new ExportContactDsgvoData)($contact), JSON_UNESCAPED_UNICODE);

    expect($json)->not->toContain('Schloss Eutin')->not->toContain('Preis');
});

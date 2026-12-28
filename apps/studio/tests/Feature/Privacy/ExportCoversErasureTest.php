<?php

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Contracts\Models\Contract;
use App\Contracts\Models\ContractSigner;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Engagement\Actions\PostMessage;
use App\Engagement\Actions\StartThread;
use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GalleryVersion;
use App\Media\Models\DownloadEvent;
use App\Payments\Models\CreditNoteDraft;
use App\Payments\Models\Invoice;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Privacy\Actions\ExportContactDsgvoData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('media');
    Storage::fake('documents');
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

it('does not leak another contact\'s thread, studio replies, unattributed form answers or project task descriptions on shared projects', function () {
    $lena = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $tom = Contact::factory()->create(['name' => 'Tom Kowalski', 'email' => 'tom@example.test']);
    $project = exportedProject($lena, $tom);
    $staff = staffMember(StaffRole::Admin);

    $tomsThread = app(StartThread::class)($project, $tom, 'Toms privater Betreff', 'Toms private Frage.');
    app(PostMessage::class)($tomsThread, $staff, 'Studio-Antwort nur für Tom.');

    Task::factory()->for($project, 'case')->create([
        'contact_id' => null,
        'title' => 'Allgemeine Projektaufgabe',
        'description' => 'Interne Notiz über Tom Kowalski',
    ]);

    $form = FormInstance::factory()->for($project, 'case')->create(['name' => 'Fragebogen']);
    $field = $form->fields()->create(['label' => 'Freitext', 'type' => 'text']);
    $field->answer('Antwort über Share-Link ohne Konto', null);

    $export = (new ExportContactDsgvoData)($lena);
    $json = json_encode($export, JSON_UNESCAPED_UNICODE);

    expect($export['projects'][0]['threads'])->toBe([])
        ->and($json)->not->toContain('Toms privater Betreff')
        ->not->toContain('Toms private Frage.')
        ->not->toContain('Studio-Antwort nur für Tom.')
        ->not->toContain('Interne Notiz über Tom Kowalski')
        ->not->toContain('Antwort über Share-Link ohne Konto');
});

it('exports portal-client downloads without GalleryGuest, unsigned contracts, signers, credit note drafts, task descriptions, type_other, cancelled_reason and case-bound drafts/runs', function () {
    $contact = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $project = exportedProject($contact);
    $project->forceFill(['type' => 'other', 'type_other' => 'Elopement auf Sylt'])->save();

    $shoot = Shoot::factory()->for($project, 'case')->create(['cancelled_reason' => 'Sturmwarnung am Strand']);
    Task::factory()->for($project, 'case')->create([
        'contact_id' => null,
        'title' => 'Versand-Aufgabe',
        'description' => 'Persönlicher Mailtext für Lena Meier',
        'send_channel' => 'mail',
    ]);

    $contract = Contract::factory()->for($project, 'case')->create(['body' => 'Vertragstext für Lena Meier']);
    ContractSigner::create(['contract_id' => $contract->id, 'contact_id' => $contact->id]);

    $invoice = Invoice::create([
        'case_id' => $project->id,
        'contact_id' => $contact->id,
        'number' => 'RE-2026-900',
        'issued_at' => now(),
    ]);
    CreditNoteDraft::create([
        'invoice_id' => $invoice->id,
        'payload' => ['reason' => 'Kulanz für Lena Meier', 'intro' => 'Hallo Lena Meier', 'outro' => 'Grüße'],
    ]);

    // Portal-client download without any GalleryGuest row.
    $gallery = Gallery::factory()->for($project, 'case')->create();
    $version = GalleryVersion::factory()->for($gallery)->create();
    DownloadEvent::factory()->create([
        'gallery_version_id' => $version->id,
        'zip_build_id' => null,
        'requester_identifier' => GalleryGuest::identifierFor($gallery, $contact->email),
        'ip' => '203.0.113.44',
    ]);

    // Project-bound draft and run with empty contact_ids.
    $definition = WorkflowDefinition::create(['key' => 'projekt-info', 'name' => 'Projekt-Info', 'mode' => WorkflowMode::Draft]);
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
        'dedupe_key' => 'k-sole',
    ]);
    WorkflowDraft::create([
        'workflow_run_id' => $run->id,
        'case_id' => $project->id,
        'node_id' => 'a1',
        'effect_key' => 'e-sole',
        'channel' => 'mail',
        'subject' => 'Projekt-Entwurf',
        'body' => 'Projektgebundener Entwurfstext',
        'contact_ids' => [],
        'missing' => [],
        'status' => 'sent',
    ]);
    AutomationRun::create([
        'anchorable_type' => Shoot::class,
        'anchorable_id' => $shoot->id,
        'idempotency_key' => 'r-sole',
        'fired_at' => now(),
        'status' => AutomationRunStatus::Sent,
        'subject' => 'Shoot-Lauf',
        'body' => 'Shooting-Automations-Text',
        'contact_ids' => [],
    ]);

    $before = json_encode((new ExportContactDsgvoData)($contact), JSON_UNESCAPED_UNICODE);

    expect($before)->toContain(
        '203.0.113.44',
        'Elopement auf Sylt',
        'Sturmwarnung am Strand',
        'Persönlicher Mailtext für Lena Meier',
        'Vertragstext für Lena Meier',
        $contract->public_id,
        'Kulanz für Lena Meier',
        'Projektgebundener Entwurfstext',
        'Shooting-Automations-Text',
    );

    app(EraseContactDsgvo::class)($contact->fresh());

    $after = json_encode((new ExportContactDsgvoData)($contact->fresh()), JSON_UNESCAPED_UNICODE);

    expect($after)
        ->not->toContain('203.0.113.44')
        ->not->toContain('Elopement auf Sylt')
        ->not->toContain('Sturmwarnung am Strand')
        ->not->toContain('Persönlicher Mailtext für Lena Meier')
        ->not->toContain('Vertragstext für Lena Meier')
        ->not->toContain('Kulanz für Lena Meier')
        ->not->toContain('Projektgebundener Entwurfstext')
        ->not->toContain('Shooting-Automations-Text');
});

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
use App\Crm\Actions\RemoveCaseContact;
use App\Crm\Enums\CaptureChannel;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadSource;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Engagement\Actions\PostMessage;
use App\Engagement\Actions\StartThread;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
use App\Enums\StaffRole;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryEmailVerification;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GalleryVersion;
use App\Media\Models\DownloadEvent;
use App\Payments\Models\CreditNoteDraft;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceDraft;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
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

it('exports v0.28 gallery fields, message subjects, all erased automation runs and detached tasks while isolating partner notes and participant gaps', function () {
    $lena = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $tom = Contact::factory()->create(['name' => 'Tom Kowalski', 'email' => 'tom@example.test']);
    $staff = staffMember(StaffRole::Admin);

    // 1. Sole project with gallery, album note, guest comment author_name, email verification pending_name,
    // message subject, lead source_other, and automation_runs anchored to gallery, task and payment installment.
    $sole = ClientCase::factory()->create(['name' => 'Lena Meier — Portrait']);
    $sole->attachContact($lena, CaseContactRole::Primary);
    Lead::factory()->for($sole, 'case')->create([
        'source' => LeadSource::Other,
        'source_other' => 'Empfehlung von Tante Erika',
        'captured_via' => CaptureChannel::Other,
        'captured_via_other' => 'Messe Jena',
    ]);

    $soleGallery = Gallery::factory()->for($sole, 'case')->create();
    $soleVersion = GalleryVersion::factory()->for($soleGallery)->create();
    $soleAlbum = GalleryList::create([
        'gallery_id' => $soleGallery->id,
        'contact_id' => $lena->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
        'sent_at' => now()->subDay(),
        'sent_by_contact_id' => null,
        'submitted_note' => 'Lenas Legacy-Albumnotiz',
        'reopened_at' => now()->subHours(2),
    ]);
    $guest = GalleryGuest::forGallery($soleGallery, 'lena@example.test');
    AssetComment::factory()->for($soleVersion)->create([
        'contact_id' => null,
        'guest_identifier' => $guest->identifier,
        'author_name' => 'Lena Gastname',
        'body' => 'Wunderschönes Licht',
    ]);
    GalleryEmailVerification::create([
        'gallery_id' => $soleGallery->id,
        'email' => 'lena@example.test',
        'pending_name' => 'Lena Wartend',
        'token_hash' => GalleryEmailVerification::hash('tok-pending'),
        'expires_at' => now()->addMinutes(30),
    ]);

    $soleThread = Thread::factory()->for($sole, 'case')->create(['subject' => 'Anfrage-Thread']);
    Message::factory()->for($soleThread)->fromStaff($staff)->create([
        'subject' => 'Persönlicher Nachrichtenbetreff für Lena',
        'body' => 'Hallo Lena',
    ]);

    $soleTask = Task::factory()->for($sole, 'case')->create(['title' => 'Aufgabe']);
    $plan = PaymentPlan::factory()->for(markBooked($sole), 'case')->create(['total' => 50000]);
    $invoice = Invoice::create(['number' => 'RE-2026-0991', 'issued_at' => now(), 'contact_id' => $lena->id, 'case_id' => $sole->id]);
    $installment = PaymentInstallment::factory()->for($plan, 'plan')->create(['amount' => 50000, 'invoice_id' => $invoice->id]);

    AutomationRun::create([
        'anchorable_type' => Gallery::class,
        'anchorable_id' => $soleGallery->id,
        'idempotency_key' => 'run-gallery-sole',
        'fired_at' => now(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Galerie-Erinnerung',
        'body' => 'Galerie-Draft-Text',
        'contact_ids' => [],
    ]);
    AutomationRun::create([
        'anchorable_type' => Task::class,
        'anchorable_id' => $soleTask->id,
        'idempotency_key' => 'run-task-sole',
        'fired_at' => now(),
        'status' => AutomationRunStatus::Sent,
        'subject' => 'Task-Lauf',
        'body' => 'Task-Lauf-Text',
        'contact_ids' => [],
    ]);
    AutomationRun::create([
        'anchorable_type' => PaymentInstallment::class,
        'anchorable_id' => $installment->id,
        'idempotency_key' => 'run-rate-sole',
        'fired_at' => now(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Raten-Mahnung',
        'body' => 'Raten-Mahnung-Text',
        'contact_ids' => [],
    ]);

    // 2. Shared project: Lena owns album, Tom submits it with his note -> Tom sees it, Lena does not see Tom's note or id.
    $shared = ClientCase::factory()->create(['name' => 'Hochzeit Lena & Tom']);
    $shared->attachContact($lena, CaseContactRole::Primary);
    $shared->attachContact($tom, CaseContactRole::Partner);
    $sharedGallery = Gallery::factory()->for($shared, 'case')->create();
    $sharedAlbum = GalleryList::create([
        'gallery_id' => $sharedGallery->id,
        'contact_id' => $lena->id,
        'name' => GalleryList::ALBUM,
        'is_album' => true,
        'sent_at' => now()->subHours(5),
        'sent_by_contact_id' => $tom->id,
        'submitted_note' => 'Toms geheime Albumnotiz',
        'reopened_at' => now()->subHour(),
    ]);
    $sharedAlbum->items()->create(['asset_key' => 'shared-1.jpg', 'position' => 1]);

    // Partner-addressed automation run on shared project must not leak to Lena.
    AutomationRun::create([
        'anchorable_type' => Gallery::class,
        'anchorable_id' => $sharedGallery->id,
        'idempotency_key' => 'run-shared-tom-only',
        'fired_at' => now(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Nur für Tom',
        'body' => 'Toms privater Automationsentwurf',
        'contact_ids' => [$tom->id],
    ]);

    // 3. Thread participant gap & detached task: Tom is removed from shared case.
    $sharedThread = app(StartThread::class)($shared, $tom, 'Gemeinsamer Chat', 'Toms Frage vor Austritt');
    app(RemoveCaseContact::class)($shared, $tom);
    Task::factory()->for($shared, 'case')->create(['contact_id' => $tom->id, 'title' => 'Toms Aufgabe nach Austritt']);
    Message::factory()->for($sharedThread)->fromStaff($staff)->create([
        'subject' => 'Geheimer Betreff während Lücke',
        'body' => 'Vertrauliche Antwort nach Toms Austritt',
    ]);

    $lenaExport = (new ExportContactDsgvoData)($lena);
    $lenaJson = json_encode($lenaExport, JSON_UNESCAPED_UNICODE);

    $lenaSoleAlbum = collect($lenaExport['gallery_lists'])->firstWhere('id', $soleAlbum->public_id);
    $lenaSharedAlbum = collect($lenaExport['gallery_lists'])->firstWhere('id', $sharedAlbum->public_id);

    expect($lenaSoleAlbum['submitted_note'])->toBe('Lenas Legacy-Albumnotiz')
        ->and($lenaSoleAlbum['reopened_at'])->not->toBeNull()
        ->and($lenaSharedAlbum['sent_by'])->toBeNull()
        ->and($lenaSharedAlbum['submitted_note'])->toBeNull()
        ->and($lenaExport['gallery_email_verifications'][0]['pending_name'])->toBe('Lena Wartend')
        ->and($lenaExport['asset_comments'][0]['author_name'])->toBe('Lena Gastname')
        ->and($lenaExport['projects'][0]['threads'][0]['messages'][0]['subject'])->toBe('Persönlicher Nachrichtenbetreff für Lena')
        ->and($lenaExport['projects'][0]['lead']['source_other'])->toBe('Empfehlung von Tante Erika')
        ->and($lenaJson)->toContain('Galerie-Draft-Text', 'Task-Lauf-Text', 'Raten-Mahnung-Text')
        ->not->toContain('Toms geheime Albumnotiz')
        ->not->toContain('Toms privater Automationsentwurf')
        ->not->toContain($tom->public_id)
        ->and(integerIdPaths($lenaExport))->toBe([]);

    $tomExport = (new ExportContactDsgvoData)($tom);
    $tomJson = json_encode($tomExport, JSON_UNESCAPED_UNICODE);
    $tomSharedAlbum = collect($tomExport['gallery_lists'])->firstWhere('id', $sharedAlbum->public_id);

    expect($tomSharedAlbum)->not->toBeNull()
        ->and($tomSharedAlbum['sent_by'])->toBe($tom->public_id)
        ->and($tomSharedAlbum['submitted_note'])->toBe('Toms geheime Albumnotiz')
        ->and($tomSharedAlbum['reopened_at'])->not->toBeNull()
        ->and(collect($tomExport['tasks'])->pluck('title')->all())->toContain('Toms Aufgabe nach Austritt')
        ->and($tomJson)->toContain('Toms Frage vor Austritt')
        ->not->toContain('Geheimer Betreff während Lücke')
        ->not->toContain('Vertrauliche Antwort nach Toms Austritt')
        ->not->toContain($lena->public_id)
        ->and(integerIdPaths($tomExport))->toBe([]);

    // After erasing Lena, none of her new fields or automation runs survive in export.
    app(EraseContactDsgvo::class)($lena->fresh());
    $lenaAfter = json_encode((new ExportContactDsgvoData)($lena->fresh()), JSON_UNESCAPED_UNICODE);

    expect($lenaAfter)
        ->not->toContain('Lenas Legacy-Albumnotiz')
        ->not->toContain('Lena Wartend')
        ->not->toContain('Lena Gastname')
        ->not->toContain('Persönlicher Nachrichtenbetreff für Lena')
        ->not->toContain('Galerie-Draft-Text')
        ->not->toContain('Task-Lauf-Text')
        ->not->toContain('Raten-Mahnung-Text');
});

it('AURIC-618: filters third-party workflow_drafts on sole cases and exports project-bound invoice_drafts without leaking removed co-contacts', function () {
    $lena = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $tom = Contact::factory()->create(['name' => 'Tom Kowalski', 'email' => 'tom@example.test']);

    $case = ClientCase::factory()->create(['name' => 'Projekt Lena & Tom']);
    $case->attachContact($lena, CaseContactRole::Primary);
    $case->attachContact($tom, CaseContactRole::Partner);

    $definition = WorkflowDefinition::create([
        'key' => 'dsgvo-sole-filter-test',
        'name' => 'DSGVO Filter Test',
        'mode' => WorkflowMode::Draft,
    ]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'published_at' => now(),
        'graph' => ['schema_version' => 1, 'nodes' => []],
    ]);
    $run = WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'dedupe_key' => 'dsgvo-sole-filter-run',
        'status' => WorkflowRunStatus::Waiting,
    ]);

    WorkflowDraft::create([
        'workflow_run_id' => $run->id,
        'case_id' => $case->id,
        'node_id' => 'node-tom',
        'effect_key' => 'eff-tom-only',
        'channel' => 'mail',
        'subject' => 'Nur an Tom',
        'body' => 'Toms privater Workflow-Entwurf',
        'contact_ids' => [$tom->id],
        'missing' => [],
        'status' => 'open',
    ]);
    WorkflowDraft::create([
        'workflow_run_id' => $run->id,
        'case_id' => $case->id,
        'node_id' => 'node-all',
        'effect_key' => 'eff-project-wide',
        'channel' => 'mail',
        'subject' => 'Projektinfo',
        'body' => 'Allgemeiner Projekt-Entwurf',
        'contact_ids' => [],
        'missing' => [],
        'status' => 'open',
    ]);

    InvoiceDraft::create([
        'case_id' => $case->id,
        'contact_id' => null,
        'payload' => [
            'intro' => 'Projektgebundener Rechnungsentwurf ohne Kontakt',
            'items' => [],
        ],
    ]);
    InvoiceDraft::create([
        'case_id' => $case->id,
        'contact_id' => $tom->id,
        'payload' => [
            'intro' => 'Toms Rechnungsentwurf nach Austritt',
            'contact' => ['name' => 'Tom', 'email' => 'tom@example.test'],
            'items' => [],
        ],
    ]);

    // Remove Tom so $case now becomes a sole case for Lena.
    app(RemoveCaseContact::class)($case, $tom);

    $lenaExport = (new ExportContactDsgvoData)($lena);
    $lenaJson = json_encode($lenaExport, JSON_UNESCAPED_UNICODE);

    expect($lenaJson)
        ->toContain('Allgemeiner Projekt-Entwurf')
        ->toContain('Projektgebundener Rechnungsentwurf ohne Kontakt')
        ->not->toContain('Toms privater Workflow-Entwurf')
        ->not->toContain('Toms Rechnungsentwurf nach Austritt');

    $tomJson = json_encode((new ExportContactDsgvoData)($tom), JSON_UNESCAPED_UNICODE);
    expect($tomJson)
        ->toContain('Toms privater Workflow-Entwurf')
        ->toContain('Toms Rechnungsentwurf nach Austritt')
        ->not->toContain('Projektgebundener Rechnungsentwurf ohne Kontakt');

    app(EraseContactDsgvo::class)($lena->fresh());
    expect(json_encode((new ExportContactDsgvoData)($lena->fresh()), JSON_UNESCAPED_UNICODE))
        ->not->toContain('Projektgebundener Rechnungsentwurf ohne Kontakt');
});

it('AURIC-618: exports sole-project invoice_drafts without recipient or matching own recipient, but excludes foreign Neuer Kontakt recipients', function () {
    $lena = Contact::factory()->create([
        'name' => 'Lena Meier',
        'email' => 'lena@example.test',
        'street' => 'Hafenstraße 5',
    ]);
    $case = ClientCase::factory()->create(['name' => 'Lena Meier — Portrait']);
    $case->attachContact($lena, CaseContactRole::Primary);

    // 1. Project-bound draft without payload.contact -> exported.
    InvoiceDraft::create([
        'case_id' => $case->id,
        'contact_id' => null,
        'payload' => ['intro' => 'Entwurf ohne Empfänger', 'items' => []],
    ]);

    // 2. Project-bound draft with own inline recipient (matching email) -> exported.
    InvoiceDraft::create([
        'case_id' => $case->id,
        'contact_id' => null,
        'payload' => [
            'intro' => 'Entwurf eigener Empfänger mit Mail',
            'contact' => ['name' => 'Lena Meier', 'email' => 'LENA@EXAMPLE.TEST'],
            'items' => [],
        ],
    ]);

    // 3. Project-bound draft with own inline recipient (matching name, no email) -> exported.
    InvoiceDraft::create([
        'case_id' => $case->id,
        'contact_id' => null,
        'payload' => [
            'intro' => 'Entwurf eigener Empfänger nur Name',
            'contact' => ['name' => 'Lena Meier'],
            'items' => [],
        ],
    ]);

    // 4. Foreign "Neuer Kontakt" recipient with email -> MUST NOT leak.
    InvoiceDraft::create([
        'case_id' => $case->id,
        'contact_id' => null,
        'payload' => [
            'intro' => 'Entwurf externer Zahler mit Mail',
            'contact' => ['name' => 'Externer Zahler GmbH', 'email' => 'zahler@extern.test', 'street' => 'Fremdweg 9'],
            'items' => [],
        ],
    ]);

    // 5. Foreign "Neuer Kontakt" recipient without email (different name) -> MUST NOT leak.
    InvoiceDraft::create([
        'case_id' => $case->id,
        'contact_id' => null,
        'payload' => [
            'intro' => 'Entwurf externer Zahler ohne Mail',
            'contact' => ['name' => 'Mutter Zahler', 'street' => 'Elternstraße 3'],
            'items' => [],
        ],
    ]);

    // 6. Same name as case contact but foreign email -> MUST NOT leak.
    InvoiceDraft::create([
        'case_id' => $case->id,
        'contact_id' => null,
        'payload' => [
            'intro' => 'Entwurf gleicher Name fremde Mail',
            'contact' => ['name' => 'Lena Meier', 'email' => 'fremd@extern.test'],
            'items' => [],
        ],
    ]);

    // 7. Foreign address only -> MUST NOT leak.
    InvoiceDraft::create([
        'case_id' => $case->id,
        'contact_id' => null,
        'payload' => [
            'intro' => 'Entwurf nur fremde Adresse',
            'contact' => ['street' => 'Fremdweg 99'],
            'items' => [],
        ],
    ]);

    $lenaJson = json_encode((new ExportContactDsgvoData)($lena), JSON_UNESCAPED_UNICODE);

    expect($lenaJson)
        ->toContain('Entwurf ohne Empfänger')
        ->toContain('Entwurf eigener Empfänger mit Mail')
        ->toContain('Entwurf eigener Empfänger nur Name')
        ->not->toContain('Entwurf externer Zahler mit Mail')
        ->not->toContain('Externer Zahler GmbH')
        ->not->toContain('zahler@extern.test')
        ->not->toContain('Entwurf externer Zahler ohne Mail')
        ->not->toContain('Mutter Zahler')
        ->not->toContain('Entwurf gleicher Name fremde Mail')
        ->not->toContain('Entwurf nur fremde Adresse');
});

it('M4: excludes sole-project invoice_drafts whose inline recipient shares the contact name without email but carries a foreign address', function () {
    $lena = Contact::factory()->create([
        'name' => 'Lena Meier',
        'email' => 'lena@example.test',
        'street' => 'Hafenstraße 5',
        'postcode' => '20457',
        'city' => 'Hamburg',
    ]);
    $case = ClientCase::factory()->create(['name' => 'Lena Meier — Portrait']);
    $case->attachContact($lena, CaseContactRole::Primary);

    // Same name, no email, foreign street/city -> MUST NOT leak.
    InvoiceDraft::create([
        'case_id' => $case->id,
        'contact_id' => null,
        'payload' => [
            'intro' => 'Entwurf gleicher Name fremde Adresse',
            'contact' => ['name' => 'Lena Meier', 'street' => 'Fremdstraße 99', 'city' => 'München'],
            'items' => [],
        ],
    ]);

    // Same name, no email, matching address -> exported.
    InvoiceDraft::create([
        'case_id' => $case->id,
        'contact_id' => null,
        'payload' => [
            'intro' => 'Entwurf gleicher Name eigene Adresse',
            'contact' => ['name' => 'Lena Meier', 'street' => 'Hafenstraße 5', 'postcode' => '20457', 'city' => 'Hamburg'],
            'items' => [],
        ],
    ]);

    $lenaJson = json_encode((new ExportContactDsgvoData)($lena), JSON_UNESCAPED_UNICODE);

    expect($lenaJson)
        ->toContain('Entwurf gleicher Name eigene Adresse')
        ->not->toContain('Entwurf gleicher Name fremde Adresse')
        ->not->toContain('Fremdstraße 99')
        ->not->toContain('München');
});

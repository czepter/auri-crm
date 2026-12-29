<?php

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Catalog\Models\Package;
use App\Catalog\Models\ServiceSuggestion;
use App\Contracts\Models\Contract;
use App\Contracts\Models\ContractSigner;
use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Actions\NotifyStudio;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Enums\LeadOutcome;
use App\Crm\Enums\TaskAudience;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\FormAnswer;
use App\Crm\Models\FormInstance;
use App\Crm\Models\InternalNote;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Crm\Notifications\Studio\InquiryReceived;
use App\Engagement\Enums\InboundMessageState;
use App\Engagement\Models\InboundMessage;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
use App\Enums\StaffRole;
use App\Gallery\Actions\NotifyStudioOfEngagement;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\AssetHide;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryEmailVerification;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GalleryPrereleaseSignup;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Models\GalleryView;
use App\Gallery\Models\PrivateAsset;
use App\Gallery\Notifications\AssetCommented;
use App\Media\Models\DownloadEvent;
use App\Media\Models\ZipBuild;
use App\Models\User;
use App\Notifications\Enums\TelegramEvent;
use App\Notifications\Models\TelegramPending;
use App\Payments\Models\CreditNoteDraft;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceDraft;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Portal\Models\ClientAccess;
use App\Portal\Models\EmailChange;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Privacy\Data\RetentionPolicyData;
use App\Privacy\Models\DsgvoRequest;
use App\Privacy\Notifications\Studio\DsgvoRequested;
use App\Quotes\Data\QuoteData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteAcceptance;
use App\Support\RecordVisit;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    Storage::fake('media');
    Storage::fake('documents');
});

it('clears recipient contact and address in QuoteData::forPortal and erases recipient fields and accepted_ip without breaking immutability', function () {
    $lena = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $tom = Contact::factory()->create(['name' => 'Tom Kowalski', 'email' => 'tom@example.test']);

    $shared = ClientCase::factory()->create();
    $shared->attachContact($lena, CaseContactRole::Primary);
    $shared->attachContact($tom, CaseContactRole::Partner);

    $lenaAccepted = Quote::factory()->for($shared, 'case')->create([
        'status' => QuoteStatus::Accepted,
        'sent_at' => now()->subDay(),
        'accepted_at' => now(),
        'accepted_by_contact_id' => $lena->id,
        'accepted_ip' => '203.0.113.10',
        'recipient_contact_id' => $lena->id,
        'recipient_street' => 'Lindenweg 4',
        'recipient_postcode' => '07743',
        'recipient_city' => 'Jena',
    ]);

    $tomAccepted = Quote::factory()->for($shared, 'case')->create([
        'status' => QuoteStatus::Accepted,
        'sent_at' => now()->subDay(),
        'accepted_at' => now(),
        'accepted_by_contact_id' => $tom->id,
        'accepted_ip' => '198.51.100.5',
        'recipient_contact_id' => $tom->id,
        'recipient_street' => 'Markt 1',
        'recipient_postcode' => '10115',
        'recipient_city' => 'Berlin',
    ]);

    $portalData = QuoteData::forPortal($lenaAccepted->fresh()->load('recipientContact'));
    expect($portalData->recipientContact)->toBeNull()
        ->and($portalData->recipientStreet)->toBeNull()
        ->and($portalData->recipientPostcode)->toBeNull()
        ->and($portalData->recipientCity)->toBeNull();

    app(EraseContactDsgvo::class)($lena, $this->owner);

    $lenaAccepted->refresh();
    $tomAccepted->refresh();

    expect($lenaAccepted->accepted_ip)->toBeNull()
        ->and($lenaAccepted->recipient_contact_id)->toBeNull()
        ->and($lenaAccepted->recipient_street)->toBeNull()
        ->and($lenaAccepted->recipient_postcode)->toBeNull()
        ->and($lenaAccepted->recipient_city)->toBeNull()
        ->and($tomAccepted->accepted_ip)->toBe('198.51.100.5')
        ->and($tomAccepted->recipient_street)->toBe('Markt 1');

    // Quote immutability lock remains intact for normal updates.
    expect(fn () => $lenaAccepted->update(['total' => 999]))->toThrow(RuntimeException::class);
});

it('deletes open, confirmed and expired email changes on erasure and invalidates old confirmation links', function () {
    $lena = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $other = Contact::factory()->create(['name' => 'Tom Kowalski', 'email' => 'tom@example.test']);

    $openToken = 'open-email-change-token-12345';
    EmailChange::create([
        'contact_id' => $lena->id,
        'new_email' => 'lena-neu@example.test',
        'token_hash' => EmailChange::hash($openToken),
        'expires_at' => now()->addHours(12),
    ]);
    $confirmed = EmailChange::create([
        'contact_id' => $lena->id,
        'new_email' => 'lena-alt@example.test',
        'token_hash' => EmailChange::hash('confirmed-token'),
        'expires_at' => now()->addHours(12),
    ]);
    $confirmed->forceFill(['consumed_at' => now()->subHour()])->save();

    EmailChange::create([
        'contact_id' => $lena->id,
        'new_email' => 'lena-expired@example.test',
        'token_hash' => EmailChange::hash('expired-token'),
        'expires_at' => now()->subHours(2),
    ]);

    $otherChange = EmailChange::create([
        'contact_id' => $other->id,
        'new_email' => 'tom-neu@example.test',
        'token_hash' => EmailChange::hash('other-token'),
        'expires_at' => now()->addHours(12),
    ]);

    app(EraseContactDsgvo::class)($lena, $this->owner);

    expect(EmailChange::where('contact_id', $lena->id)->count())->toBe(0)
        ->and(EmailChange::whereKey($otherChange->id)->exists())->toBeTrue();

    useSurface(Surface::PORTAL);
    $this->get("/e-mail-bestaetigen/{$openToken}")
        ->assertRedirect('/anmelden')
        ->assertSessionHas('status', __('portal.link_dead'));

    expect($lena->fresh()->email)->toBeNull()
        ->and(Contact::where('email', 'lena-neu@example.test')->exists())->toBeFalse();
});

it('erases guest gallery comments, favorites, email verifications and download events by email', function () {
    $lena = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'Lena.Meier@Example.test']);
    $other = Contact::factory()->create(['name' => 'Tom Kowalski', 'email' => 'tom@example.test']);

    $project = ClientCase::factory()->create();
    $project->attachContact($other, CaseContactRole::Primary);
    $gallery = Gallery::factory()->for($project, 'case')->create();
    $version = GalleryVersion::factory()->for($gallery)->create();

    $lenaGuest = GalleryGuest::forGallery($gallery, 'lena.meier@example.test', 'Lena Meier');
    $otherGuest = GalleryGuest::forGallery($gallery, 'tom@example.test', 'Tom Kowalski');

    $lenaComment = AssetComment::factory()->for($version)->create(['contact_id' => null, 'guest_identifier' => $lenaGuest->identifier, 'body' => 'Tolles Bild']);
    $lenaFav = AssetFavorite::factory()->for($version)->create(['contact_id' => null, 'guest_identifier' => $lenaGuest->identifier]);
    $otherComment = AssetComment::factory()->for($version)->create(['contact_id' => null, 'guest_identifier' => $otherGuest->identifier, 'body' => 'Bleibt stehen']);
    $otherFav = AssetFavorite::factory()->for($version)->create(['contact_id' => null, 'guest_identifier' => $otherGuest->identifier]);

    $build = ZipBuild::factory()->for($version)->create();
    $lenaDl = DownloadEvent::factory()->for($version)->for($build)->create(['requester_identifier' => $lenaGuest->identifier, 'ip' => '203.0.113.44']);
    $otherDl = DownloadEvent::factory()->for($version)->for($build)->create(['requester_identifier' => $otherGuest->identifier, 'ip' => '198.51.100.8']);

    GalleryEmailVerification::create([
        'gallery_id' => $gallery->id,
        'email' => '  Lena.Meier@Example.TEST ',
        'token_hash' => GalleryEmailVerification::hash('tok-lena'),
        'expires_at' => now()->addMinutes(30),
    ]);
    $otherVer = GalleryEmailVerification::create([
        'gallery_id' => $gallery->id,
        'email' => 'tom@example.test',
        'token_hash' => GalleryEmailVerification::hash('tok-tom'),
        'expires_at' => now()->addMinutes(30),
    ]);

    app(EraseContactDsgvo::class)($lena, $this->owner);

    expect(AssetComment::whereKey($lenaComment->id)->exists())->toBeFalse()
        ->and(AssetFavorite::whereKey($lenaFav->id)->exists())->toBeFalse()
        ->and(AssetComment::whereKey($otherComment->id)->exists())->toBeTrue()
        ->and(AssetFavorite::whereKey($otherFav->id)->exists())->toBeTrue()
        ->and(GalleryGuest::whereKey($lenaGuest->id)->exists())->toBeFalse()
        ->and(GalleryGuest::whereKey($otherGuest->id)->exists())->toBeTrue()
        ->and(GalleryEmailVerification::count())->toBe(1)
        ->and(GalleryEmailVerification::sole()->id)->toBe($otherVer->id)
        ->and($lenaDl->fresh()->requester_identifier)->toBe('[gelöscht]')
        ->and($lenaDl->fresh()->ip)->toBeNull()
        ->and($otherDl->fresh()->requester_identifier)->toBe($otherGuest->identifier)
        ->and($otherDl->fresh()->ip)->toBe('198.51.100.8');
});

it('scrubs automation runs, manual-send tasks, invoice/credit-note drafts, workflow drafts and workflow logs', function () {
    $lena = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $tom = Contact::factory()->create(['name' => 'Tom Kowalski', 'email' => 'tom@example.test']);

    $shared = ClientCase::factory()->create(['name' => 'Hochzeit']);
    $shared->attachContact($lena, CaseContactRole::Primary);
    $shared->attachContact($tom, CaseContactRole::Partner);

    $plan = PaymentPlan::factory()->for(markBooked($shared), 'case')->create(['total' => 100000]);
    $invoice = Invoice::create(['number' => 'RE-2026-0099', 'issued_at' => now(), 'contact_id' => $lena->id, 'case_id' => $shared->id]);
    $installment = PaymentInstallment::factory()->for($plan, 'plan')->create(['amount' => 50000, 'invoice_id' => $invoice->id]);

    // AutomationRuns: awaiting deleted, sent/skipped scrubbed, unrelated untouched.
    $awaiting = AutomationRun::create([
        'anchorable_type' => PaymentInstallment::class,
        'anchorable_id' => $installment->id,
        'idempotency_key' => 'rem-await',
        'fired_at' => now(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Zahlungserinnerung Lena Meier',
        'body' => 'Hallo Lena Meier, bitte zahlen.',
        'contact_ids' => [$lena->id],
    ]);
    $sentRun = AutomationRun::create([
        'anchorable_type' => PaymentInstallment::class,
        'anchorable_id' => $installment->id,
        'idempotency_key' => 'rem-sent',
        'fired_at' => now(),
        'status' => AutomationRunStatus::Sent,
        'subject' => 'Erinnerung an Lena',
        'body' => 'Hallo Lena und Tom',
        'contact_ids' => [$lena->id, $tom->id],
    ]);
    $tomRun = AutomationRun::create([
        'anchorable_type' => PaymentInstallment::class,
        'anchorable_id' => $installment->id,
        'idempotency_key' => 'rem-tom',
        'fired_at' => now(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => 'Erinnerung Tom',
        'body' => 'Hallo Tom Kowalski',
        'contact_ids' => [$tom->id],
    ]);

    // Workflow with erased name in definition and self-typed subject + sent draft + manual send task.
    $definition = WorkflowDefinition::create(['key' => 'wf-lena', 'name' => 'Nachfassen Lena Meier', 'mode' => WorkflowMode::Draft]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'published_at' => now(),
        'graph' => [
            'schema_version' => 1,
            'nodes' => [
                ['id' => 'm1', 'type' => 'action', 'params' => ['kind' => 'message', 'subject' => 'Hallo Lena Meier persönlich']],
                ['id' => 'wa1', 'type' => 'action', 'params' => ['kind' => 'manual_send', 'channel' => 'whatsapp', 'title' => 'WhatsApp an Lena Meier', 'body' => 'Hi Lena']],
                ['id' => 'end', 'type' => 'end', 'params' => []],
            ],
        ],
    ]);
    $wfRun = WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $shared->id,
        'status' => WorkflowRunStatus::Waiting,
        'current_node_id' => 'end',
        'dedupe_key' => 'wf-lena-1',
    ]);
    $sentDraft = WorkflowDraft::create([
        'workflow_run_id' => $wfRun->id,
        'case_id' => $shared->id,
        'node_id' => 'm1',
        'effect_key' => 'eff-sent-1',
        'channel' => 'mail',
        'subject' => 'Hallo Lena Meier',
        'body' => 'Liebe Lena Meier, hier euer Angebot.',
        'contact_ids' => [$lena->id, $tom->id],
        'missing' => [],
        'status' => 'sent',
    ]);
    $wfRun->log('m1', WorkflowStepResult::Sent, channel: 'mail', effectKey: 'eff-sent-1');

    $openManualTask = Task::factory()->for($shared, 'case')->create([
        'contact_id' => $lena->id,
        'workflow_run_id' => $wfRun->id,
        'workflow_node_id' => 'wa1',
        'send_channel' => 'whatsapp',
        'title' => 'WhatsApp senden',
        'description' => 'Hallo Lena Meier, melde dich!',
        'audience' => TaskAudience::Internal,
    ]);
    $doneManualTask = Task::factory()->for($shared, 'case')->create([
        'contact_id' => $lena->id,
        'send_channel' => 'sms',
        'title' => 'SMS senden',
        'description' => 'Hallo Lena Meier, bis morgen.',
        'completed_at' => now()->subDay(),
        'audience' => TaskAudience::Internal,
    ]);

    // InvoiceDrafts & CreditNoteDraft.
    $draftByContact = InvoiceDraft::create(['contact_id' => $lena->id, 'case_id' => null, 'payload' => ['contact' => ['name' => 'Lena Meier']]]);
    $draftByEmail = InvoiceDraft::create(['contact_id' => null, 'case_id' => $shared->id, 'payload' => ['contact' => ['name' => 'Lena', 'email' => ' LENA@example.test ']]]);
    $draftOther = InvoiceDraft::create(['contact_id' => $tom->id, 'case_id' => $shared->id, 'payload' => ['contact' => ['name' => 'Tom Kowalski', 'email' => 'tom@example.test']]]);
    $cnDraft = CreditNoteDraft::create(['invoice_id' => $invoice->id, 'payload' => ['reason' => 'Storno für Lena Meier (lena@example.test)', 'intro' => 'Hallo Lena,']]);

    app(EraseContactDsgvo::class)($lena, $this->owner);

    expect(AutomationRun::whereKey($awaiting->id)->exists())->toBeFalse()
        ->and(AutomationRun::whereKey($tomRun->id)->exists())->toBeTrue()
        ->and($sentRun->fresh()->subject)->toBeNull()
        ->and($sentRun->fresh()->body)->toBeNull()
        ->and($sentRun->fresh()->contact_ids)->toBe([$tom->id])
        ->and(Task::whereKey($openManualTask->id)->exists())->toBeFalse()
        ->and($doneManualTask->fresh()->description)->toBeNull()
        ->and($doneManualTask->fresh()->contact_id)->toBeNull()
        ->and(InvoiceDraft::whereKey([$draftByContact->id, $draftByEmail->id])->exists())->toBeFalse()
        ->and(InvoiceDraft::whereKey($draftOther->id)->exists())->toBeTrue()
        ->and(json_encode($cnDraft->fresh()->payload))->not->toContain('Lena')->not->toContain('Meier')->not->toContain('lena@example.test')
        ->and($sentDraft->fresh()->subject)->toBeNull()
        ->and($sentDraft->fresh()->body)->toBe('')
        ->and($sentDraft->fresh()->contact_ids)->toBe([$tom->id]);

    $skipLog = $wfRun->logs()->where('node_id', 'wa1')->sole();
    expect($skipLog->result)->toBe(WorkflowStepResult::Skipped)
        ->and($skipLog->reason_code)->toBe(WorkflowReason::ContactErasedUnnamed->value);

    // CaseWorkflowLogController hides workflow name & self-typed subject without mutating workflow_run_logs.
    $workflowsResponse = $this->actingAs($this->owner, 'staff')
        ->withHeader('X-Inertia', 'true')
        ->get("/auftraege/{$shared->public_id}/automationen")
        ->assertOk();

    $pageProps = json_encode([
        'header' => $workflowsResponse->json('props.header'),
        'entries' => $workflowsResponse->json('props.entries'),
        'planned' => $workflowsResponse->json('props.planned'),
    ]);

    expect($pageProps)
        ->not->toContain('Lena')
        ->not->toContain('Meier');
});

it('clears close_reason, cancelled_reason, referrals, hides, private assets, form references and unsigned contract signers', function () {
    $lena = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $other = Contact::factory()->create(['name' => 'Tom Kowalski']);

    $sole = ClientCase::factory()->create(['name' => 'Lena Meier — Portrait']);
    $sole->attachContact($lena, CaseContactRole::Primary);
    $sole->forceFill(['close_outcome' => LeadOutcome::Lost, 'closed_at' => now()->subYear(), 'close_reason' => 'Lena hatte anderes Datum'])->save();
    $shoot = Shoot::factory()->for($sole, 'case')->create(['cancelled_at' => now(), 'cancelled_reason' => 'Lena abgesagt']);
    $task = Task::factory()->create(['case_id' => null, 'contact_id' => $lena->id, 'title' => 'Standalone']);

    $otherProject = ClientCase::factory()->create();
    $otherProject->attachContact($other, CaseContactRole::Primary);
    $referredLead = Lead::factory()->for($otherProject, 'case')->create(['referred_by_contact_id' => $lena->id]);

    $shared = ClientCase::factory()->create();
    $shared->attachContact($lena, CaseContactRole::Primary);
    $shared->attachContact($other, CaseContactRole::Partner);

    $gallery = Gallery::factory()->for($shared, 'case')->create();
    AssetHide::create(['gallery_id' => $gallery->id, 'asset_key' => 'k1.jpg', 'contact_id' => $lena->id]);
    PrivateAsset::create(['gallery_id' => $gallery->id, 'asset_key' => 'k2.jpg', 'set_by' => PrivateAsset::CLIENT, 'contact_id' => $lena->id]);

    $form = FormInstance::factory()->for($shared, 'case')->create();
    $field = $form->fields()->create(['label' => 'Wünsche', 'type' => 'text']);
    $answer = FormAnswer::factory()->for($field)->create(['contact_id' => $lena->id, 'value' => 'Antwort']);
    $fileField = $form->fields()->create(['label' => 'Datei', 'type' => 'file']);
    $file = $fileField->files()->create(['path' => 'form-files/a.pdf', 'name' => 'a.pdf', 'mime' => 'application/pdf', 'size' => 10, 'contact_id' => $lena->id]);

    $unsignedContract = Contract::factory()->for($shared, 'case')->create();
    $unsignedSigner = $unsignedContract->signers()->create(['contact_id' => $lena->id]);
    $signedContract = Contract::factory()->for($shared, 'case')->create();
    $signedSigner = $signedContract->signers()->create(['contact_id' => $lena->id, 'signed_at' => now()]);

    // Retention with name: true, messages: false, order: false must still clear task.contact_id, close_reason & cancelled_reason.
    app(EraseContactDsgvo::class)($lena, $this->owner, new RetentionPolicyData(
        name: true,
        text: false,
        messages: false,
        offers: false,
        galleries: false,
        order: false,
    ));

    expect($sole->fresh()->close_reason)->toBeNull()
        ->and($shoot->fresh()->cancelled_reason)->toBeNull()
        ->and($task->fresh()->contact_id)->toBeNull()
        ->and($referredLead->fresh()->referred_by_contact_id)->toBeNull()
        ->and(AssetHide::where('contact_id', $lena->id)->exists())->toBeFalse()
        ->and(PrivateAsset::where('contact_id', $lena->id)->exists())->toBeFalse()
        ->and($answer->fresh()->contact_id)->toBeNull()
        ->and($file->fresh()->contact_id)->toBeNull()
        ->and(ContractSigner::whereKey($unsignedSigner->id)->exists())->toBeFalse()
        ->and(ContractSigner::whereKey($signedSigner->id)->exists())->toBeTrue();
});

it('leaves zero occurrences of erased contact name or email across all public database tables except audit_logs', function () {
    $sentinelName = 'Zora-Klara Quarzfeld';
    $sentinelEmail = 'zora.quarzfeld@sentinel.test';

    $zora = Contact::factory()->create([
        'name' => $sentinelName,
        'email' => $sentinelEmail,
        'phone' => '+49 170 5550199',
        'street' => 'Quarzfeldallee 7',
        'postcode' => '07743',
        'city' => 'Jena',
        'social_profiles' => [['platform' => 'instagram', 'value' => '@zora_quarzfeld']],
    ]);
    $partner = Contact::factory()->create(['name' => 'Ben Richter', 'email' => 'ben@example.test']);

    // 1. Sole-contact erasable project.
    $sole = ClientCase::factory()->create(['name' => "{$sentinelName} — Portrait", 'type_other' => $sentinelName]);
    $sole->attachContact($zora, CaseContactRole::Primary);
    $sole->forceFill(['close_outcome' => LeadOutcome::Lost, 'closed_at' => now()->subDay(), 'close_reason' => "Grund von {$sentinelName}"])->save();
    Lead::factory()->for($sole, 'case')->create(['inquiry_text' => "Anfrage von {$sentinelName} ({$sentinelEmail})"]);
    Shoot::factory()->for($sole, 'case')->create(['cancelled_reason' => "Absage {$sentinelName}"]);
    $soleGallery = Gallery::factory()->for($sole, 'case')->create(['title' => $sole->name]);
    $soleVersion = GalleryVersion::factory()->for($soleGallery)->create();
    AssetComment::factory()->for($soleVersion)->create(['contact_id' => $zora->id, 'body' => "Kommentar {$sentinelName}"]);
    Quote::factory()->for($sole, 'case')->create(['recipient_contact_id' => $zora->id, 'recipient_street' => 'Quarzfeldallee 7']);
    Contract::factory()->rendered()->for($sole, 'case')->create();
    InternalNote::factory()->for($sole, 'case')->create(['body' => "Notiz {$sentinelName}"]);
    $soleThread = Thread::factory()->for($sole, 'case')->create(['subject' => $sentinelName]);
    Message::factory()->for($soleThread)->create(['contact_id' => $zora->id, 'author_id' => null, 'body' => $sentinelEmail]);
    Task::factory()->for($sole, 'case')->create(['title' => "Task {$sentinelName}"]);

    // 2. Surviving booked sole-contact project (payment plan).
    $booked = ClientCase::factory()->create(['name' => "{$sentinelName} — Hochzeit"]);
    $booked->attachContact($zora, CaseContactRole::Primary);
    $booked->forceFill(['close_outcome' => LeadOutcome::Lost, 'closed_at' => now()->subDay(), 'close_reason' => "Notiz {$sentinelName}"])->save();
    $plan = PaymentPlan::factory()->for(markBooked($booked), 'case')->create(['total' => 100000]);
    $invoice = Invoice::create(['number' => 'RE-2026-0777', 'issued_at' => now(), 'contact_id' => $zora->id, 'case_id' => $booked->id]);
    $installment = PaymentInstallment::factory()->for($plan, 'plan')->create(['amount' => 100000, 'invoice_id' => $invoice->id]);
    CreditNoteDraft::create(['invoice_id' => $invoice->id, 'payload' => ['reason' => "Gutschrift {$sentinelName} {$sentinelEmail}"]]);
    AutomationRun::create([
        'anchorable_type' => PaymentInstallment::class,
        'anchorable_id' => $installment->id,
        'idempotency_key' => 'scan-await',
        'fired_at' => now(),
        'status' => AutomationRunStatus::AwaitingApproval,
        'subject' => "Mahnung {$sentinelName}",
        'body' => "Hallo {$sentinelName} ({$sentinelEmail})",
        'contact_ids' => [$zora->id],
    ]);
    AutomationRun::create([
        'anchorable_type' => PaymentInstallment::class,
        'anchorable_id' => $installment->id,
        'idempotency_key' => 'scan-sent',
        'fired_at' => now(),
        'status' => AutomationRunStatus::Sent,
        'subject' => "Gesendet {$sentinelName}",
        'body' => "Body {$sentinelEmail}",
        'contact_ids' => [$zora->id],
    ]);

    // 3. Shared surviving project.
    $shared = ClientCase::factory()->create(['name' => "{$sentinelName} — Hochzeit", 'type' => 'wedding']);
    $shared->attachContact($zora, CaseContactRole::Primary);
    $shared->attachContact($partner, CaseContactRole::Partner);
    $sharedLead = Lead::factory()->for($shared, 'case')->create();
    $sharedGallery = Gallery::factory()->for($shared, 'case')->create(['title' => $shared->name]);
    $sharedVersion = GalleryVersion::factory()->for($sharedGallery)->create();
    $guest = GalleryGuest::forGallery($sharedGallery, $sentinelEmail, $sentinelName);
    $guestComment = AssetComment::factory()->for($sharedVersion)->create(['contact_id' => null, 'guest_identifier' => $guest->identifier, 'body' => "Gast {$sentinelName}"]);
    AssetFavorite::factory()->for($sharedVersion)->create(['contact_id' => null, 'guest_identifier' => $guest->identifier]);
    AssetHide::create(['gallery_id' => $sharedGallery->id, 'asset_key' => 'a.jpg', 'contact_id' => $zora->id]);
    PrivateAsset::create(['gallery_id' => $sharedGallery->id, 'asset_key' => 'b.jpg', 'set_by' => PrivateAsset::CLIENT, 'contact_id' => $zora->id]);
    GalleryList::create(['gallery_id' => $sharedGallery->id, 'contact_id' => $zora->id, 'name' => "Liste {$sentinelName}"]);
    GalleryView::create(['gallery_id' => $sharedGallery->id, 'contact_id' => $zora->id, 'visitor_identifier' => $guest->identifier, 'viewed_on' => now()->toDateString()]);
    GalleryPrereleaseSignup::create(['gallery_id' => $sharedGallery->id, 'email' => $sentinelEmail]);
    GalleryEmailVerification::create(['gallery_id' => $sharedGallery->id, 'email' => $sentinelEmail, 'token_hash' => GalleryEmailVerification::hash('t1'), 'expires_at' => now()->addMinutes(30)]);
    $zip = ZipBuild::factory()->for($sharedVersion)->create();
    DownloadEvent::factory()->for($sharedVersion)->for($zip)->create(['requester_identifier' => $guest->identifier, 'ip' => '203.0.113.55']);

    $sharedQuote = Quote::factory()->for($shared, 'case')->create([
        'status' => QuoteStatus::Accepted,
        'sent_at' => now()->subDay(),
        'accepted_at' => now(),
        'accepted_by_contact_id' => $zora->id,
        'accepted_ip' => '203.0.113.55',
        'recipient_contact_id' => $zora->id,
        'recipient_street' => 'Quarzfeldallee 7',
    ]);
    QuoteAcceptance::create(['quote_id' => $sharedQuote->id, 'contact_id' => $zora->id, 'accepted_at' => now(), 'ip' => '203.0.113.55', 'user_agent' => 'UA', 'signature_name' => $sentinelName, 'quote_number' => 'AN-77', 'revision' => 1, 'via' => 'sign_in']);

    // Workflow drafts + manual send tasks + notifications + telegram_pending + standalone records.
    $wfDef = WorkflowDefinition::create(['key' => 'scan-wf', 'name' => 'Standard-Workflow', 'mode' => WorkflowMode::Draft]);
    $wfVer = $wfDef->versions()->create(['version' => 1, 'status' => WorkflowVersionStatus::Published, 'published_at' => now(), 'graph' => ['schema_version' => 1, 'nodes' => [['id' => 'end', 'type' => 'end', 'params' => []]]]]);
    $wfRun = WorkflowRun::create(['workflow_definition_id' => $wfDef->id, 'workflow_version_id' => $wfVer->id, 'case_id' => $shared->id, 'status' => WorkflowRunStatus::Waiting, 'current_node_id' => 'end', 'dedupe_key' => 'scan-run']);
    WorkflowDraft::create(['workflow_run_id' => $wfRun->id, 'case_id' => $shared->id, 'node_id' => 'a1', 'effect_key' => 'scan-open', 'channel' => 'mail', 'subject' => $sentinelName, 'body' => $sentinelEmail, 'contact_ids' => [$zora->id], 'missing' => [], 'status' => 'open']);
    WorkflowDraft::create(['workflow_run_id' => $wfRun->id, 'case_id' => $shared->id, 'node_id' => 'a2', 'effect_key' => 'scan-sent', 'channel' => 'mail', 'subject' => $sentinelName, 'body' => $sentinelEmail, 'contact_ids' => [$zora->id], 'missing' => [], 'status' => 'sent']);
    Task::factory()->for($shared, 'case')->create(['contact_id' => $zora->id, 'send_channel' => 'whatsapp', 'title' => 'WhatsApp senden', 'description' => "Hallo {$sentinelName}"]);
    Task::factory()->for($shared, 'case')->create(['contact_id' => $zora->id, 'send_channel' => 'instagram', 'title' => 'Instagram senden', 'description' => "Hallo {$sentinelEmail}", 'completed_at' => now()]);

    InvoiceDraft::create(['contact_id' => $zora->id, 'payload' => ['contact' => ['name' => $sentinelName, 'email' => $sentinelEmail]]]);
    InboundMessage::create(['from_address' => $sentinelEmail, 'to_address' => 'studio@example.test', 'subject' => $sentinelName, 'body' => $sentinelName, 'state' => InboundMessageState::Triage, 'contact_id' => $zora->id]);
    ServiceSuggestion::create(['contact_id' => $zora->id, 'package_id' => Package::factory()->create()->id, 'note' => "Idee für {$sentinelName}"]);
    ClientAccess::create(['contact_id' => $zora->id, 'token_hash' => ClientAccess::hash('acc'), 'expires_at' => now()->addMinutes(15)]);
    app(IssueClientDeepLink::class)($zora, $shared, DeepLinkTarget::Quote);
    EmailChange::create(['contact_id' => $zora->id, 'new_email' => $sentinelEmail, 'token_hash' => EmailChange::hash('ec'), 'expires_at' => now()->addDay()]);
    $dsgvo = DsgvoRequest::create(['contact_id' => $zora->id, 'kind' => DsgvoRequest::ERASURE]);

    app(NotifyStudioOfEngagement::class)(new AssetCommented($sharedGallery, $guestComment));
    app(NotifyStudio::class)(new InquiryReceived($sharedLead));
    app(NotifyStudio::class)(new DsgvoRequested($dsgvo));
    TelegramPending::create(['user_id' => $this->owner->id, 'event' => TelegramEvent::Drafts->value, 'title' => 'Entwurf', 'line' => $sentinelName, 'url' => "/kontakte/{$zora->public_id}", 'count' => 1]);

    $this->actingAs($this->owner, 'staff');
    RecordVisit::record('kontakt', $zora->public_id, $sentinelName);

    app(EraseContactDsgvo::class)($zora, $this->owner);

    // Explicitly documented exceptions: audit_logs [AURIC-352].
    $documentedExceptions = ['audit_logs'];
    $needles = ['quarzfeld', 'zora-klara', $sentinelEmail];
    $hits = [];

    foreach (Schema::getTables('public') as $tableInfo) {
        $table = $tableInfo['name'];

        if (in_array($table, $documentedExceptions, true)) {
            continue;
        }

        $columns = collect(Schema::getColumns($table))
            ->filter(fn (array $col) => in_array($col['type_name'], ['text', 'varchar', 'bpchar', 'json', 'jsonb'], true))
            ->pluck('name')
            ->all();

        if ($columns === []) {
            continue;
        }

        foreach (DB::table($table)->get($columns) as $row) {
            foreach ($columns as $column) {
                $raw = $row->{$column};

                if ($raw === null) {
                    continue;
                }

                $lower = mb_strtolower((string) $raw);

                foreach ($needles as $needle) {
                    if (str_contains($lower, $needle)) {
                        $hits[] = "{$table}.{$column}: {$raw}";
                    }
                }
            }
        }
    }

    expect($hits)->toBe([]);
});

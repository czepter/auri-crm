<?php

use App\Contracts\Models\Contract;
use App\Contracts\Models\ContractSignature;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadOutcome;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Documents\Enums\LegacyDocumentType;
use App\Documents\Models\LegacyDocument;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Models\PaymentPlan;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Privacy\Data\RetentionPolicyData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    Storage::fake('media');
    Storage::fake('documents');
});

it('purges unsigned contract PDFs and rows on DSGVO erasure when project is deleted', function () {
    $contact = Contact::factory()->create(['name' => 'Lena Meier']);
    $project = ClientCase::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);

    $unsigned = Contract::factory()->rendered()->for($project, 'case')->create();
    Storage::disk('documents')->put($unsigned->artifact_path, 'unsigned-pdf');

    app(EraseContactDsgvo::class)($contact, $this->owner);

    expect(Contract::whereKey($unsigned->id)->exists())->toBeFalse()
        ->and(ClientCase::whereKey($project->id)->exists())->toBeFalse();
    Storage::disk('documents')->assertMissing($unsigned->artifact_path);
});

it('purges unsigned contract PDFs on DSGVO erasure even when project survives while keeping signed contracts and uploaded contracts', function () {
    $contact = Contact::factory()->create(['name' => 'Lena Meier']);
    $project = ClientCase::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    PaymentPlan::factory()->for(markBooked($project), 'case')->create(['total' => 100000]);

    $signed = Contract::factory()->rendered()->for($project, 'case')->create(['version' => 1]);
    Storage::disk('documents')->put($signed->artifact_path, 'signed-pdf');
    ContractSignature::factory()->for($signed)->create(['contact_id' => $contact->id]);

    $unsignedDraft = Contract::factory()->rendered()->for($project, 'case')->create(['version' => 2]);
    Storage::disk('documents')->put($unsignedDraft->artifact_path, 'unsigned-draft-pdf');

    $uploaded = LegacyDocument::factory()->create([
        'type' => LegacyDocumentType::Contract,
        'contact_id' => $contact->id,
        'case_id' => $project->id,
        'file_path' => 'legacy-documents/t/uploaded-contract.pdf',
    ]);
    Storage::disk('documents')->put($uploaded->file_path, 'uploaded-pdf');

    app(EraseContactDsgvo::class)($contact, $this->owner);

    expect(Contract::whereKey($unsignedDraft->id)->exists())->toBeFalse()
        ->and(Contract::whereKey($signed->id)->exists())->toBeTrue()
        ->and(LegacyDocument::whereKey($uploaded->id)->exists())->toBeTrue();

    Storage::disk('documents')->assertMissing($unsignedDraft->artifact_path);
    Storage::disk('documents')->assertExists([$signed->artifact_path, $uploaded->file_path]);
});

it('purges unsigned contract PDFs and rows during retention:erase', function () {
    StudioSettings::query()->update([
        'retention_months' => 12,
        'retention_policy' => RetentionPolicyData::anonymize()->removed(),
    ]);
    StudioSettings::forgetCurrent();

    $contact = Contact::factory()->create(['name' => 'Mara Lindner']);
    $project = ClientCase::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    $lead = Lead::factory()->for($project, 'case')->create();
    $project->forceFill(['close_outcome' => LeadOutcome::Lost, 'closed_at' => now()->subMonths(14)])->save();
    DB::table('leads')->where('id', $lead->id)->update(['updated_at' => now()->subMonths(14)]);

    $unsigned = Contract::factory()->rendered()->for($project, 'case')->create();
    Storage::disk('documents')->put($unsigned->artifact_path, 'unsigned-retention-pdf');

    $this->artisan('retention:erase')->assertSuccessful();

    expect(Contract::whereKey($unsigned->id)->exists())->toBeFalse()
        ->and($project->fresh()->name)->toBe('[gelöscht]');
    Storage::disk('documents')->assertMissing($unsigned->artifact_path);
});

it('lists orphaned contract PDFs older than 24h in storage:orphans without ever auto-deleting them', function () {
    $owned = Contract::factory()->rendered()->create();
    $ownedPath = "contracts/{$owned->tenant_id}/{$owned->public_id}.pdf";
    $orphanPath = "contracts/{$owned->tenant_id}/orphancontractpublicid01.pdf";
    $freshPath = "contracts/{$owned->tenant_id}/freshcontractpublicid002.pdf";
    $unknownPath = "contracts/{$owned->tenant_id}/notes.txt";

    $disk = Storage::disk('documents');
    foreach ([$ownedPath, $orphanPath, $freshPath, $unknownPath] as $path) {
        $disk->put($path, 'pdf-bytes');
    }

    $oldTime = now()->subHours(25)->getTimestamp();
    foreach ([$ownedPath, $orphanPath, $unknownPath] as $path) {
        touch($disk->path($path), $oldTime);
    }

    $this->artisan('storage:orphans')
        ->expectsOutputToContain("orphan: {$orphanPath}")
        ->expectsOutputToContain("unknown: {$unknownPath}")
        ->expectsOutputToContain('contracts/ 1 orphans')
        ->doesntExpectOutputToContain($ownedPath)
        ->doesntExpectOutputToContain($freshPath)
        ->assertSuccessful();

    // Even with --delete, orphaned contract PDFs are only listed and never deleted.
    $this->artisan('storage:orphans', ['--delete' => true])
        ->expectsOutputToContain("orphan: {$orphanPath}")
        ->doesntExpectOutputToContain("deleted: {$orphanPath}")
        ->assertSuccessful();

    $disk->assertExists([$ownedPath, $orphanPath, $freshPath, $unknownPath]);
});

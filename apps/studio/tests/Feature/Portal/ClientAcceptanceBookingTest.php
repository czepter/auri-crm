<?php

use App\Contracts\Models\Contract;
use App\Crm\Enums\BookedVia;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Models\DocumentTemplate;
use App\Enums\ContractMode;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::PORTAL);
    Cache::store('redis')->flush();
    StudioSettings::query()->update([
        'portal_accept_quotes_enabled' => true,
        'portal_sign_contracts_enabled' => true,
    ]);
});

function acceptableProject(): array
{
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    $quote = Quote::factory()->for($project, 'case')->create([
        'status' => QuoteStatus::Sent,
        'sent_at' => now(),
        'valid_until' => now()->addDays(14),
        'recipient_contact_id' => $contact->id,
    ]);

    return [$project, $contact, $quote];
}

it('does not auto-book the project when the client accepts in the portal', function () {
    [$project, $contact] = acceptableProject();

    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/angebot/annehmen", ['signature' => 'Anna Beispiel'])
        ->assertRedirect();

    $project->refresh();
    expect($project->isBooked())->toBeFalse()
        ->and($project->booked_by_id)->toBeNull()
        ->and($project->booked_via)->toBeNull();
});

it('does not auto-book the project when the quote is accepted through its share link', function () {
    [$project, , $quote] = acceptableProject();

    $this->post("/angebot/{$quote->share_token}/teilen/annehmen", ['signature' => 'Anna Beispiel'])->assertRedirect();

    expect($project->fresh()->isBooked())->toBeFalse()
        ->and($project->fresh()->booked_via)->toBeNull();
});

it('writes no booking audit log when the client accepts twice', function () {
    [$project, , $quote] = acceptableProject();

    $this->post("/angebot/{$quote->share_token}/teilen/annehmen", ['signature' => 'Anna Beispiel'])->assertRedirect();
    $this->post("/angebot/{$quote->share_token}/teilen/annehmen", ['signature' => 'Anna Beispiel'])->assertRedirect();

    expect(AuditLog::where('event', 'project.booked')->where('subject', $project->public_id)->count())->toBe(0);
});

it('still books on contract signature when the project has a contract', function () {
    Storage::fake('documents');
    [$project, $contact] = acceptableProject();
    renderedContract($project);

    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/angebot/annehmen", ['signature' => 'Anna Beispiel'])
        ->assertRedirect();

    expect($project->fresh()->isBooked())->toBeFalse();

    $this->post("/projekte/{$project->public_id}/vertrag/unterschreiben", ['typedName' => 'Lena Meier', 'consent' => true])
        ->assertRedirect();

    $project->refresh();
    expect($project->booked_via)->toBe(BookedVia::Contract)
        ->and($project->booked_by_id)->toBeNull();
});

it('does not book a project whose contract is still a draft', function () {
    [$project, , $quote] = acceptableProject();
    Contract::factory()->for($project, 'case')->for(DocumentTemplate::factory(), 'template')->create();

    $this->post("/angebot/{$quote->share_token}/teilen/annehmen", ['signature' => 'Anna Beispiel'])->assertRedirect();

    expect($project->fresh()->isBooked())->toBeFalse();
});

it('does not book on acceptance when every project needs a contract', function () {
    StudioSettings::query()->update(['contract_mode' => ContractMode::Always->value]);
    [$project, , $quote] = acceptableProject();

    $this->post("/angebot/{$quote->share_token}/teilen/annehmen", ['signature' => 'Anna Beispiel'])->assertRedirect();

    expect($project->fresh()->isBooked())->toBeFalse();
});

it('does not auto-book on acceptance even when contracts are off', function () {
    StudioSettings::query()->update(['contract_mode' => ContractMode::Off->value]);
    [$project, , $quote] = acceptableProject();
    Contract::factory()->for($project, 'case')->for(DocumentTemplate::factory(), 'template')->create();

    $this->post("/angebot/{$quote->share_token}/teilen/annehmen", ['signature' => 'Anna Beispiel'])->assertRedirect();

    expect($project->fresh()->isBooked())->toBeFalse()
        ->and($project->fresh()->booked_via)->toBeNull();
});

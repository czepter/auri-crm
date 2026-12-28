<?php

use App\Crm\Actions\IssueClientDeepLink;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Enums\LeadOutcome;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Crm\Models\Lead;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\User;
use App\Notifications\Models\InAppNotification;
use App\Portal\Models\EmailChange;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Privacy\Data\RetentionPolicyData;
use App\Privacy\Notifications\Studio\ShareLinksInvalidated;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
});

function expiredSharedProject(): array
{
    $leaving = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $staying = Contact::factory()->create(['name' => 'Tom Kowalski', 'email' => 'tom@example.test']);
    $project = ClientCase::factory()->create(['name' => 'Lena Meier — Hochzeit', 'type' => 'wedding', 'portal_visible' => false]);
    $project->attachContact($leaving, CaseContactRole::Primary);
    $project->attachContact($staying, CaseContactRole::Partner);

    $lead = Lead::factory()->for($project, 'case')->create(['inquiry_text' => 'Hochzeit im Sommer']);
    $project->forceFill(['close_outcome' => LeadOutcome::Lost, 'closed_at' => now()->subMonths(14)])->save();
    DB::table('leads')->where('id', $lead->id)->update(['updated_at' => now()->subMonths(14)]);

    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now()]);
    $form = FormInstance::factory()->for($project, 'case')->create(['shared_at' => now()]);

    return [$project, $leaving, $staying, $quote, $form];
}

it('rotates share tokens on surviving projects during retention erasure, keeps case_contacts, audits and notifies studio in-app only', function () {
    Mail::fake();
    StudioSettings::query()->update([
        'retention_months' => 12,
        'retention_policy' => RetentionPolicyData::anonymize()->removed(),
    ]);
    StudioSettings::forgetCurrent();

    [$project, $leaving, $staying, $quote, $form] = expiredSharedProject();
    $oldQuoteToken = $quote->share_token;
    $oldFormToken = $form->share_token;

    // Issue a mail deep link for the remaining contact while portal_visible is false.
    $stayingLink = app(IssueClientDeepLink::class)($staying, $project, DeepLinkTarget::Quote);

    // Only $leaving is due (attach $staying to an open project so retention skips $staying).
    $openProject = ClientCase::factory()->create();
    $openProject->attachContact($staying, CaseContactRole::Primary);

    $this->artisan('retention:erase')->assertSuccessful();

    // case_contacts stays intact when policy->order is false (preserves RevenueReport).
    expect($project->contacts()->whereKey($leaving->id)->exists())->toBeTrue()
        ->and($leaving->fresh()->isDsgvoErased())->toBeTrue()
        ->and($quote->fresh()->share_token)->toHaveLength(40)->not->toBe($oldQuoteToken)
        ->and($form->fresh()->share_token)->toHaveLength(40)->not->toBe($oldFormToken);

    $audit = AuditLog::query()->where('event', 'project.share_links_rotated')->sole();
    expect($audit->subject)->toBe($project->public_id)
        ->and($audit->case_id)->toBe($project->id)
        ->and(json_encode($audit->context))->not->toContain('Lena')
        ->and(__('activity.project.share_links_rotated'))->toBe('Freigabe-Links erneuert');

    $notice = InAppNotification::query()
        ->where('notifiable_type', User::class)
        ->where('notifiable_id', $this->owner->id)
        ->where('type', ShareLinksInvalidated::class)
        ->sole();
    expect($notice->case_id)->toBe($project->id)
        ->and($notice->data['url'])->toBe("/anfragen/{$project->public_id}")
        ->and($notice->data['body'])->not->toContain('Lena Meier');
    Mail::assertNothingSent();

    // Old share URLs return the AURIC-407 404 Error page on the portal surface.
    useSurface(Surface::PORTAL);
    foreach (["/angebot/{$oldQuoteToken}/teilen", "/fragebogen/{$oldFormToken}"] as $oldUrl) {
        $this->get($oldUrl)
            ->assertNotFound()
            ->assertViewHas('page', fn (array $page) => $page['component'] === 'Error' && $page['props']['status'] === 404);
    }

    // Remaining contact's mail link still works even with portal_visible = false.
    $token = str($stayingLink->url)->after('#')->toString();
    $redeem = $this->withHeader('X-Inertia', 'true')->post('/link', ['token' => $token]);
    $location = $redeem->headers->get('X-Inertia-Location');
    expect($location)->not->toBeNull()->not->toBe('/link/abgelaufen');
    $this->get($location)->assertOk();
});

it('rotates share tokens on a surviving sole-contact project when offers stay under retention', function () {
    StudioSettings::query()->update([
        'retention_months' => 12,
        'retention_policy' => (new RetentionPolicyData(name: true, text: false, messages: false, offers: false, galleries: false, order: false))->removed(),
    ]);
    StudioSettings::forgetCurrent();

    $contact = Contact::factory()->create(['name' => 'Klara Voigt']);
    $project = ClientCase::factory()->create(['name' => 'Klara Voigt — Portrait']);
    $project->attachContact($contact, CaseContactRole::Primary);
    $lead = Lead::factory()->for($project, 'case')->create();
    $project->forceFill(['close_outcome' => LeadOutcome::Lost, 'closed_at' => now()->subMonths(14)])->save();
    DB::table('leads')->where('id', $lead->id)->update(['updated_at' => now()->subMonths(14)]);

    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now()]);
    $form = FormInstance::factory()->for($project, 'case')->create(['shared_at' => now()]);
    $oldQuoteToken = $quote->share_token;
    $oldFormToken = $form->share_token;

    $this->artisan('retention:erase')->assertSuccessful();

    expect($quote->fresh()->share_token)->toHaveLength(40)->not->toBe($oldQuoteToken)
        ->and($form->fresh()->share_token)->toHaveLength(40)->not->toBe($oldFormToken)
        ->and(AuditLog::query()->where('event', 'project.share_links_rotated')->where('subject', $project->public_id)->exists())->toBeTrue();

    useSurface(Surface::PORTAL);
    $this->get("/angebot/{$oldQuoteToken}/teilen")->assertNotFound()
        ->assertViewHas('page', fn (array $page) => $page['component'] === 'Error' && $page['props']['status'] === 404);
    $this->get("/fragebogen/{$oldFormToken}")->assertNotFound()
        ->assertViewHas('page', fn (array $page) => $page['component'] === 'Error' && $page['props']['status'] === 404);
});

it('rolls back share token rotation per contact on failure without blocking other contacts', function () {
    Exceptions::fake();
    StudioSettings::query()->update([
        'retention_months' => 12,
        'retention_policy' => (new RetentionPolicyData(name: true, text: false, messages: false, offers: false, galleries: false, order: false))->removed(),
    ]);
    StudioSettings::forgetCurrent();

    $makeDue = function (string $name): array {
        $contact = Contact::factory()->create(['name' => $name]);
        $project = ClientCase::factory()->create(['name' => $name]);
        $project->attachContact($contact, CaseContactRole::Primary);
        $lead = Lead::factory()->for($project, 'case')->create();
        $project->forceFill(['close_outcome' => LeadOutcome::Lost, 'closed_at' => now()->subMonths(14)])->save();
        DB::table('leads')->where('id', $lead->id)->update(['updated_at' => now()->subMonths(14)]);
        $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now()]);

        return [$contact, $project, $quote, $quote->share_token];
    };

    [$failing, $failingProject, $failingQuote, $failingOldToken] = $makeDue('Failing Contact');
    [$passing, $passingProject, $passingQuote, $passingOldToken] = $makeDue('Passing Contact');

    Contact::updating(fn (Contact $updated) => $updated->is($failing) ? throw new RuntimeException('boom') : null);

    $this->artisan('retention:erase')->expectsOutputToContain('1 bearbeitet.')->assertSuccessful();

    expect($failing->fresh()->isDsgvoErased())->toBeFalse()
        ->and($failingQuote->fresh()->share_token)->toBe($failingOldToken)
        ->and(AuditLog::where('event', 'project.share_links_rotated')->where('subject', $failingProject->public_id)->exists())->toBeFalse()
        ->and($passing->fresh()->isDsgvoErased())->toBeTrue()
        ->and($passingQuote->fresh()->share_token)->not->toBe($passingOldToken)
        ->and(AuditLog::where('event', 'project.share_links_rotated')->where('subject', $passingProject->public_id)->exists())->toBeTrue();
});

it('leaves full sole-contact project deletion unchanged when policy->order is true', function () {
    $contact = Contact::factory()->create(['name' => 'Solo Contact']);
    $project = ClientCase::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    $quote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now()]);

    app(EraseContactDsgvo::class)($contact, $this->owner, RetentionPolicyData::everything());

    expect(ClientCase::whereKey($project->id)->exists())->toBeFalse()
        ->and(Quote::whereKey($quote->id)->exists())->toBeFalse()
        ->and(AuditLog::where('event', 'project.share_links_rotated')->exists())->toBeFalse()
        ->and(InAppNotification::where('type', ShareLinksInvalidated::class)->exists())->toBeFalse();
});

it('rotates tokens without notifying the studio when no quote or form was ever shared', function () {
    $leaving = Contact::factory()->create(['name' => 'Lena Meier']);
    $staying = Contact::factory()->create(['name' => 'Tom Kowalski']);
    $project = ClientCase::factory()->create(['name' => 'Hochzeit']);
    $project->attachContact($leaving, CaseContactRole::Primary);
    $project->attachContact($staying, CaseContactRole::Partner);

    $draftQuote = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Draft, 'sent_at' => null]);
    $unsharedForm = FormInstance::factory()->for($project, 'case')->create(['shared_at' => null]);
    $oldQuoteToken = $draftQuote->share_token;
    $oldFormToken = $unsharedForm->share_token;

    app(EraseContactDsgvo::class)($leaving, $this->owner);

    expect($draftQuote->fresh()->share_token)->not->toBe($oldQuoteToken)
        ->and($unsharedForm->fresh()->share_token)->not->toBe($oldFormToken)
        ->and(AuditLog::where('event', 'project.share_links_rotated')->exists())->toBeFalse()
        ->and(InAppNotification::where('type', ShareLinksInvalidated::class)->exists())->toBeFalse();
});

it('refuses to confirm a pending email change once the contact was DSGVO-erased', function () {
    $contact = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $rawToken = 'confirm-after-erasure-token';
    EmailChange::create([
        'contact_id' => $contact->id,
        'new_email' => 'lena-neu@example.test',
        'token_hash' => hash('sha256', $rawToken),
        'expires_at' => now()->addHour(),
    ]);

    app(EraseContactDsgvo::class)($contact, $this->owner);

    // Even if a stale row survived or raced with erasure, confirming an erased contact must fail.
    EmailChange::create([
        'contact_id' => $contact->id,
        'new_email' => 'lena-neu@example.test',
        'token_hash' => hash('sha256', $rawToken),
        'expires_at' => now()->addHour(),
    ]);

    useSurface(Surface::PORTAL);
    $this->get("/e-mail-bestaetigen/{$rawToken}")
        ->assertRedirect('/anmelden')
        ->assertSessionHas('status', __('portal.link_dead'));

    expect($contact->fresh()->email)->toBeNull();
});

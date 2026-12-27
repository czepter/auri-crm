<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\InternalNote;
use App\Crm\Models\Shoot;
use App\Crm\Models\TimelineEntry;
use App\Engagement\Actions\StartThread;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Actions\ReviseQuote;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

it('exposes the signed-in user as a public id without integer ids or mfa secret', function () {
    $user = User::factory()->withMfa()->create();

    $props = $this->actingAs($user, 'staff')->get('/')->assertOk()->viewData('page')['props'];

    expect(integerIdPaths($props))->toBe([])
        ->and($props['auth']['user']['id'])->toBe($user->public_id)
        ->and($props['auth']['user'])->not->toHaveKey('mfa_secret');
});

it('never puts an integer identifier into a populated project page', function (string $suffix) {
    $user = User::factory()->withMfa()->create();
    $project = ClientCase::factory()->create();
    $shoot = Shoot::factory()->for($project, 'case')->primary()->create();
    CrewAssignment::factory()->for($shoot)->create();
    TimelineEntry::factory()->for($shoot)->create();
    InternalNote::factory()->for($project, 'case')->create();
    markBooked($project);
    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 200]);
    PaymentInstallment::factory()->for($plan, 'plan')->create(['amount' => 200, 'sort_order' => 0]);

    $props = $this->actingAs($user, 'staff')
        ->get("/auftraege/{$project->public_id}{$suffix}")
        ->assertOk()
        ->viewData('page')['props'];

    expect(integerIdPaths($props))->toBe([]);
})->with(['', '/shootings']);

it('never puts an integer identifier into a project\'s quotes page once revised', function () {
    $user = User::factory()->withMfa()->create();
    $project = ClientCase::factory()->create();
    $predecessor = Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Sent, 'number' => 'AN-2026-1']);
    QuoteItem::factory()->for($predecessor)->create();
    app(ReviseQuote::class)($predecessor);

    $props = $this->actingAs($user, 'staff')
        ->get("/auftraege/{$project->public_id}/angebote")
        ->assertOk()
        ->viewData('page')['props'];

    expect(integerIdPaths($props))->toBe([]);
});

it('detects an integer id when one is present', function () {
    expect(integerIdPaths(['data' => ['id' => 7, 'name' => 'x']]))->toBe(['$.data.id']);
    expect(integerIdPaths(['data' => ['id' => 'abc', 'name' => 'x']]))->toBe([]);
    expect(integerIdPaths(['caseId' => 1, 'case_id' => 2, 'tagIds' => 3, 'counts' => ['l5knf8w4r6lbnlluj6zzeqid' => 4]]))->toBe(['$.caseId', '$.case_id', '$.tagIds']);
});

it('never puts an integer identifier into portal project, messages, or accepted quote screens', function () {
    useSurface(Surface::PORTAL);
    Cache::store('redis')->flush();
    StudioSettings::query()->update([
        'portal_messaging_mode' => 'any',
        'portal_accept_quotes_enabled' => true,
    ]);

    $contact = Contact::factory()->create();
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $project->attachContact($contact, CaseContactRole::Primary);
    Shoot::factory()->for($project, 'case')->primary()->create();
    app(StartThread::class)($project, $contact, 'Thema', 'Nachricht.');

    $quote = Quote::factory()->for($project, 'case')->create([
        'status' => QuoteStatus::Sent,
        'number' => 'AN-2026-1',
        'sent_at' => now(),
    ]);
    QuoteItem::factory()->for($quote)->create();

    $this->actingAs($contact, 'portal')
        ->post("/projekte/{$project->public_id}/angebot/annehmen", ['signature' => 'Anna Beispiel'])
        ->assertRedirect();

    foreach (["/projekte/{$project->public_id}", '/nachrichten', "/projekte/{$project->public_id}/angebot"] as $path) {
        $props = $this->actingAs($contact, 'portal')->get($path)->assertOk()->viewData('page')['props'];
        expect(integerIdPaths($props))->toBe([]);
    }
});

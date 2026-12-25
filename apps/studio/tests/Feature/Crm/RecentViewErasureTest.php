<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Models\RecentView;
use App\Models\User;
use App\Payments\Models\PaymentPlan;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Privacy\Data\RetentionPolicyData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('media');
    Storage::fake('documents');
    $this->owner = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $this->colleague = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
});

/** Both users open the contact, the project and its gallery. */
function openedByBoth(Contact $contact, ClientCase $project, Gallery $gallery): void
{
    foreach ([test()->owner, test()->colleague] as $user) {
        test()->actingAs($user, 'staff');
        test()->get("/kontakte/{$contact->public_id}")->assertOk();
        test()->get("/auftraege/{$project->public_id}")->assertOk();
        test()->get("/galerien/{$gallery->public_id}")->assertOk();
    }
}

function annasProject(): array
{
    $anna = Contact::factory()->create(['name' => 'TEST Anna Lindqvist', 'email' => 'anna@example.test']);
    $project = ClientCase::factory()->create(['name' => 'TEST Anna Lindqvist — Hochzeit']);
    $project->attachContact($anna, CaseContactRole::Primary);
    $gallery = Gallery::factory()->for($project, 'case')->create(['title' => 'TEST Anna Lindqvist — Hochzeit']);

    return [$anna, $project, $gallery];
}

/** @return list<string> */
function recentTitles(User $user): array
{
    return RecentView::query()->where('user_id', $user->id)->pluck('title')->all();
}

it('takes an erased person out of every user\'s recent list and out of search', function () {
    [$anna, $project, $gallery] = annasProject();
    openedByBoth($anna, $project, $gallery);

    $this->actingAs($this->owner, 'staff')->post("/kontakte/{$anna->public_id}/dsgvo/loeschen")->assertRedirect('/kontakte');

    foreach ([$this->owner, $this->colleague] as $user) {
        expect(recentTitles($user))->toBe(['[gelöscht]']);
        $this->actingAs($user, 'staff');
        expect(props('/')['recent'])->toHaveCount(1)
            ->and(json_encode(props('/')['recent']))->not->toContain('Lindqvist')
            ->and($this->getJson('/suche?q=Lindqvist')->json('results'))->toBe([]);
    }
});

it('shows [gelöscht] for a project kept for its invoices, without opening it again', function () {
    [$anna, $project, $gallery] = annasProject();
    PaymentPlan::factory()->for(markBooked($project), 'case')->create(['total' => 100000]);
    openedByBoth($anna, $project, $gallery);

    app(EraseContactDsgvo::class)($anna, $this->owner);

    expect(RecentView::query()->where('subject_id', $project->public_id)->pluck('title')->all())->toBe(['[gelöscht]', '[gelöscht]'])
        ->and(RecentView::query()->where('subject_id', $gallery->public_id)->exists())->toBeFalse();
});

it('does the same for the retention run', function () {
    [$anna, $project, $gallery] = annasProject();
    openedByBoth($anna, $project, $gallery);

    app(EraseContactDsgvo::class)($anna, null, RetentionPolicyData::anonymize());

    expect(RecentView::query()->where('subject_id', $gallery->public_id)->exists())->toBeFalse()
        ->and(RecentView::query()->pluck('title')->unique()->all())->toBe(['[gelöscht]']);
});

it('forgets a deleted gallery for everyone who opened it', function () {
    [$anna, $project, $gallery] = annasProject();
    openedByBoth($anna, $project, $gallery);

    $this->actingAs($this->owner, 'staff')->delete("/galerien/{$gallery->public_id}", ['title' => $gallery->title])->assertRedirect();

    expect(RecentView::query()->where('subject_id', $gallery->public_id)->exists())->toBeFalse()
        ->and(RecentView::query()->count())->toBe(4);
});

it('forgets a project deleted outside the admin screen too', function () {
    $project = ClientCase::factory()->create();
    $this->actingAs($this->owner, 'staff')->get("/auftraege/{$project->public_id}")->assertOk();

    $project->delete();

    expect(RecentView::query()->exists())->toBeFalse();
});

it('leaves another studio\'s rows alone', function () {
    [$anna, $project, $gallery] = annasProject();
    openedByBoth($anna, $project, $gallery);
    $own = config('tenancy.tenant_id');
    config(['tenancy.tenant_id' => '00000000-0000-4000-8000-00000000beef']);
    $other = User::factory()->withMfa()->create();
    RecentView::query()->create(['user_id' => $other->id, 'kind' => 'galerie', 'subject_id' => $gallery->public_id, 'title' => 'TEST Fremd', 'viewed_at' => now()]);
    config(['tenancy.tenant_id' => $own]);

    app(EraseContactDsgvo::class)($anna, $this->owner);

    expect(RecentView::query()->withoutGlobalScopes()->where('user_id', $other->id)->pluck('title')->all())->toBe(['TEST Fremd']);
});

it('cleans up rows left behind before this, per studio and more than once', function () {
    [$anna, $project, $gallery] = annasProject();
    openedByBoth($anna, $project, $gallery);
    $anna->forceFill(['name' => '[gelöscht]'])->saveQuietly();
    $project->forceFill(['name' => '[gelöscht]'])->saveQuietly();
    Gallery::query()->whereKey($gallery->id)->delete();
    $kept = ClientCase::factory()->create(['name' => 'TEST Bleibt']);
    $this->actingAs($this->owner, 'staff')->get("/auftraege/{$kept->public_id}")->assertOk();
    $own = config('tenancy.tenant_id');
    config(['tenancy.tenant_id' => '00000000-0000-4000-8000-00000000beef']);
    $foreign = ClientCase::factory()->create(['name' => 'TEST Fremd']);
    RecentView::query()->create(['user_id' => $this->owner->id, 'kind' => 'projekt', 'subject_id' => $foreign->public_id, 'title' => 'TEST Fremd', 'viewed_at' => now()]);
    config(['tenancy.tenant_id' => $own]);
    $migration = require database_path('migrations/2026_12_25_100000_scrub_erased_names_from_recent_views.php');

    $migration->up();
    $migration->up();

    expect(recentTitles($this->owner))->toEqualCanonicalizing(['[gelöscht]', '[gelöscht]', 'TEST Bleibt'])
        ->and(recentTitles($this->colleague))->toEqualCanonicalizing(['[gelöscht]', '[gelöscht]'])
        ->and(RecentView::query()->withoutGlobalScopes()->where('subject_id', $foreign->public_id)->value('title'))->toBe('TEST Fremd')
        ->and(Contact::query()->count())->toBe(1)
        ->and(ClientCase::query()->count())->toBe(2);
});

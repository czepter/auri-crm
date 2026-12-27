<?php

use App\Crm\Actions\BookCase;
use App\Crm\Actions\UnbookCase;
use App\Crm\Enums\BookedVia;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\ShootStatus;
use App\Crm\Events\CaseBooked;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Shoot;
use App\Enums\StaffRole;
use App\Enums\WorkflowEventType;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\WorkflowEvent;
use App\Payments\Models\PaymentPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

it('books requested shoots while leaving delivered and cancelled shoots untouched, and books newly added shoots', function () {
    $actor = User::factory()->create();
    $project = ClientCase::factory()->create();
    $requested = Shoot::factory()->for($project, 'case')->primary()->create();
    $delivered = Shoot::factory()->for($project, 'case')->atStatus(ShootStatus::Delivered)->create();
    $cancelled = Shoot::factory()->for($project, 'case')->cancelled('Abgesagt')->create();

    app(BookCase::class)($project, $actor, BookedVia::Contract);

    expect($project->fresh()->isBooked())->toBeTrue()
        ->and($project->fresh()->booked_by_id)->toBe($actor->id)
        ->and($project->fresh()->booked_via)->toBe(BookedVia::Contract)
        ->and($requested->fresh()->status->key)->toBe(ShootStatus::Booked->value)
        ->and($delivered->fresh()->status->key)->toBe(ShootStatus::Delivered->value)
        ->and($cancelled->fresh()->status->key)->toBe(ShootStatus::Requested->value);

    $this->actingAs(User::factory()->withMfa()->create(), 'staff')
        ->post("/auftraege/{$project->public_id}/shootings", ['kind' => 'Feier'])
        ->assertRedirect();

    expect($project->shoots()->where('kind', 'Feier')->sole()->status->key)->toBe(ShootStatus::Booked->value);
});

it('shows a booked project in the portal unless its contact is held back', function () {
    $open = ClientCase::factory()->create();
    $open->attachContact(Contact::factory()->create(), CaseContactRole::Primary);
    $held = ClientCase::factory()->create();
    $held->attachContact(Contact::factory()->create(['portal_overrides' => ['portal_visible' => false]]), CaseContactRole::Primary);

    app(BookCase::class)($open);
    app(BookCase::class)($held);

    expect($open->fresh()->portal_visible)->toBeTrue()
        ->and($held->fresh()->portal_visible)->toBeFalse();
});

it('is idempotent on repeat booking, emits one event and workflow event, and keeps null actor despite active session', function () {
    Event::fake([CaseBooked::class]);
    $staff = User::factory()->create();
    $this->actingAs($staff, 'staff');
    $project = ClientCase::factory()->create();

    app(BookCase::class)($project, null, BookedVia::Contract);
    $second = app(BookCase::class)(ClientCase::find($project->id), $staff, BookedVia::Manual);

    Event::assertDispatchedTimes(CaseBooked::class, 1);
    expect($second)->toBeNull()
        ->and($project->fresh()->booked_by_id)->toBeNull()
        ->and($project->fresh()->booked_via)->toBe(BookedVia::Contract)
        ->and(AuditLog::where('event', 'project.booked')->count())->toBe(1)
        ->and(WorkflowEvent::where('case_id', $project->id)->where('type', WorkflowEventType::CaseBooked)->sole()->payload)
        ->toBe(['via' => BookedVia::Contract->value]);
});

it('unbooks a project unless a payment plan exists or the actor lacks booking rights', function () {
    $project = markBooked(ClientCase::factory()->create());

    expect(fn () => app(UnbookCase::class)($project, staffMember(StaffRole::Manager)))->toThrow(DomainException::class);

    PaymentPlan::factory()->for($project, 'case')->create();
    expect(fn () => app(UnbookCase::class)($project, User::factory()->create()))->toThrow(DomainException::class);
    expect($project->fresh()->isBooked())->toBeTrue();

    $plain = markBooked(ClientCase::factory()->create());
    app(UnbookCase::class)($plain, User::factory()->create());
    expect($plain->fresh()->isBooked())->toBeFalse()
        ->and($plain->fresh()->booked_by_id)->toBeNull();
});

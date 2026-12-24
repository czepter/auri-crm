<?php

use App\Crm\Actions\AdvanceShootStatus;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\FormFieldType;
use App\Crm\Enums\ShootStatus;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Crm\Models\Shoot;
use App\Enums\WorkflowEventType;
use App\Gallery\Actions\SendGalleryList;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Models\WorkflowEvent;
use App\Payments\Actions\CreatePaymentPlan;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\UpdatePaymentPlan;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Bus::fake();
    Storage::fake('documents');
});

/** The change inside a transaction that then fails: neither the change nor its event may survive. */
function rolledBack(Closure $change): void
{
    rescue(fn () => DB::transaction(function () use ($change) {
        $change();

        throw new RuntimeException('rollback');
    }), report: false);
}

function eventsOf(WorkflowEventType $type)
{
    return WorkflowEvent::query()->where('type', $type)->get();
}

it('records installment_created for plan rows, plan edits and free invoice positions', function () {
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    $project = bookedContactProject();
    Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Accepted, 'accepted_at' => now(), ...Quote::computeVat(0)]);

    rolledBack(fn () => app(CreatePaymentPlan::class)($project, 100_000, ['2027-01-01']));
    expect(eventsOf(WorkflowEventType::InstallmentCreated))->toHaveCount(0)
        ->and(PaymentPlan::query()->count())->toBe(0);

    $plan = app(CreatePaymentPlan::class)($project, 100_000, ['2027-01-01', '2027-02-01']);

    expect(eventsOf(WorkflowEventType::InstallmentCreated)->pluck('case_id')->all())->toBe([$project->id, $project->id]);

    $kept = $plan->installments()->orderBy('sort_order')->first();
    app(UpdatePaymentPlan::class)($plan, 100_000, [
        ['public_id' => $kept->public_id, 'amount' => 50_000, 'due_on' => '2027-01-01'],
        ['amount' => 30_000, 'due_on' => '2027-02-01'],
        ['amount' => 20_000, 'due_on' => '2027-03-01'],
    ]);

    expect(eventsOf(WorkflowEventType::InstallmentCreated))->toHaveCount(4);

    app(IssueInvoice::class)->positions(
        Contact::factory()->create(),
        $project,
        [['title' => 'Abzüge', 'quantity' => 1, 'unit_price' => 1_000, 'vat_rate' => 1900]],
        '2027-04-01',
    );

    expect(eventsOf(WorkflowEventType::InstallmentCreated))->toHaveCount(5);
});

it('records shoot_scheduled when a date appears, shoot_rescheduled when it moves', function () {
    rolledBack(fn () => Shoot::factory()->on('2027-06-12')->create());
    expect(WorkflowEvent::query()->count())->toBe(0)
        ->and(Shoot::query()->count())->toBe(0);

    $shoot = Shoot::factory()->on(null)->create();
    expect(WorkflowEvent::query()->count())->toBe(0);

    $shoot->update(['date' => '2027-06-12']);
    $scheduled = eventsOf(WorkflowEventType::ShootScheduled)->sole();

    expect($scheduled->case_id)->toBe($shoot->case_id)
        ->and($scheduled->payload)->toMatchArray(['shoot' => $shoot->public_id, 'date' => '2027-06-12']);

    $shoot->update(['date' => '2027-07-03']);

    expect(eventsOf(WorkflowEventType::ShootScheduled))->toHaveCount(1)
        ->and(eventsOf(WorkflowEventType::ShootRescheduled)->sole()->payload)->toMatchArray(['from' => '2027-06-12', 'to' => '2027-07-03']);
});

it('records shoot_completed once, when the shoot reaches Fotografiert', function () {
    $shoot = Shoot::factory()->atStatus(ShootStatus::Booked)->on(now()->subDay()->toDateString())->create();
    $advance = app(AdvanceShootStatus::class);

    rolledBack(fn () => $advance($shoot, stage(ShootStatus::Shot)));
    expect(eventsOf(WorkflowEventType::ShootCompleted))->toHaveCount(0)
        ->and($shoot->fresh()->status->key)->toBe(ShootStatus::Booked->value);

    $advance($shoot->fresh(), stage(ShootStatus::Shot));
    $advance($shoot->fresh(), stage(ShootStatus::Delivered));

    expect(eventsOf(WorkflowEventType::ShootCompleted)->sole())
        ->case_id->toBe($shoot->case_id)
        ->payload->toMatchArray(['shoot' => $shoot->public_id]);
});

it('records album_ordered when the couple sends the album', function () {
    $contact = Contact::factory()->create();
    $gallery = Gallery::factory()->create();
    $list = GalleryList::create(['gallery_id' => $gallery->id, 'contact_id' => $contact->id, 'name' => 'Album']);
    $list->forceFill(['is_album' => true])->save();

    rolledBack(fn () => app(SendGalleryList::class)($list->fresh(), $contact));
    expect(eventsOf(WorkflowEventType::AlbumOrdered))->toHaveCount(0)
        ->and($list->fresh()->sent_at)->toBeNull();

    app(SendGalleryList::class)($list->fresh(), $contact);
    app(SendGalleryList::class)($list->fresh(), $contact);

    expect(eventsOf(WorkflowEventType::AlbumOrdered)->sole())
        ->case_id->toBe($gallery->case_id)
        ->payload->toMatchArray(['list' => $list->public_id]);
});

it('records questionnaire_submitted on the first submit only', function () {
    useSurface(Surface::PORTAL);
    $project = ClientCase::factory()->create(['portal_visible' => true]);
    $contact = Contact::factory()->create();
    $project->attachContact($contact, CaseContactRole::Primary);
    $instance = FormInstance::factory()->for($project, 'case')->create(['shared_at' => now()]);
    $first = FormInstanceField::factory()->for($instance)->create(['type' => FormFieldType::ShortText, 'required' => false, 'sort_order' => 0]);
    $url = "/projekte/{$project->public_id}/fragebogen/{$instance->public_id}";

    rolledBack(fn () => test()->actingAs($contact, 'portal')->patch($url, ['answers' => [$first->public_id => 'Perfect']]));
    expect(eventsOf(WorkflowEventType::QuestionnaireSubmitted))->toHaveCount(0)
        ->and($instance->fresh()->submitted_at)->toBeNull();

    test()->actingAs($contact, 'portal')->patch($url, ['answers' => [$first->public_id => 'Perfect']]);
    test()->actingAs($contact, 'portal')->patch($url, ['answers' => [$first->public_id => 'Thinking Out Loud']]);

    expect(eventsOf(WorkflowEventType::QuestionnaireSubmitted)->sole())
        ->case_id->toBe($project->id)
        ->payload->toMatchArray(['questionnaire' => $instance->public_id])
        ->and($instance->fresh()->submitted_at)->not->toBeNull();
});

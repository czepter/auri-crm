<?php

use App\Crm\Enums\LeadOutcome;
use App\Crm\Models\ClientCase;
use App\Crm\Models\CrewAssignment;
use App\Crm\Models\Task;
use App\Engagement\Models\Thread;
use App\Gallery\Models\Gallery;
use App\Media\Enums\AssetStatus;
use App\Media\Models\Asset;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Models\CreditNote;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceDraft;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Carbon\Carbon;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    Storage::fake('media');
    StudioSettings::query()->update(['onboarding_completed_at' => null]);
    Cache::store('redis')->flush();
});

it('seeds nothing without the demo flag', function () {
    config(['app.demo_seed' => false]);

    $this->seed(DemoContentSeeder::class);

    expect(ClientCase::count())->toBe(0);
});

it('covers every pipeline state the screens render', function () {
    config(['app.demo_seed' => true]);

    $this->seed(DemoContentSeeder::class);

    $stages = ClientCase::query()->with('lead')->get()->reject(fn ($case) => $case->lead->isLost())
        ->map(fn ($case) => $case->lead->stage->key)->unique();
    expect($stages->all())->toContain('new', 'contacted', 'quote_sent', 'quote_accepted', 'booked');

    $outcomes = ClientCase::query()->whereNotNull('close_outcome')->pluck('close_outcome')->map(fn ($o) => $o->value);
    expect($outcomes->all())->toContain(LeadOutcome::Lost->value, LeadOutcome::Declined->value);

    $shootStatuses = ClientCase::query()->with('primaryShoot')->get()->map(fn ($case) => $case->primaryShoot?->status->key)->filter()->unique();
    expect($shootStatuses->all())->toContain('shot', 'editing', 'ready', 'delivered', 'archived');

    expect(Quote::query()->where('status', QuoteStatus::Expired)->exists())->toBeTrue();

    $states = Invoice::query()->with(['installments', 'creditNotes'])->get()->map(fn (Invoice $invoice) => $invoice->status());
    expect($states->unique()->all())->toContain('open', 'partial', 'overdue', 'paid', 'cancelled');
    expect(CreditNote::count())->toBeGreaterThan(0);
    expect(InvoiceDraft::count())->toBeGreaterThan(0);

    expect(CrewAssignment::count())->toBeGreaterThan(0);
    expect(Task::query()->whereNotNull('completed_at')->exists())->toBeTrue();
    expect(Task::query()->whereNull('completed_at')->whereDate('due_on', '<', today())->exists())->toBeTrue();
    expect(Task::query()->whereNull('completed_at')->whereDate('due_on', '>=', today())->exists())->toBeTrue();

    $threads = Thread::query()->with('messages')->get();
    expect($threads->contains(fn (Thread $thread) => $thread->messages->sortBy('id')->last()->contact_id !== null))->toBeTrue();
    expect($threads->contains(fn (Thread $thread) => $thread->messages->sortBy('id')->last()->author_id !== null))->toBeTrue();
});

it('seeds galleries across their lifecycle with bytes on the disk', function () {
    config(['app.demo_seed' => true]);

    $this->seed(DemoContentSeeder::class);

    $lifecycles = Gallery::query()->get()->map(fn (Gallery $gallery) => $gallery->lifecycle());
    expect($lifecycles->all())->toContain('published', 'draft', 'expired');
    expect(Gallery::count())->toBeGreaterThanOrEqual(4);
    expect(Gallery::query()->whereNotNull('view_password')->exists())->toBeTrue();

    $ready = Asset::query()->where('status', AssetStatus::Ready)->get();
    expect($ready)->not->toBeEmpty();
    $ready->each(fn (Asset $asset) => expect(Storage::disk('media')->exists($asset->key))->toBeTrue());
    expect(Asset::query()->where('status', AssetStatus::Failed)->exists())->toBeTrue();
});

it('changes nothing on a second run', function () {
    config(['app.demo_seed' => true]);

    $counts = fn () => [ClientCase::count(), Quote::count(), Invoice::count(), Asset::count(), Gallery::count(), User::count()];

    $this->seed(DemoContentSeeder::class);
    $first = $counts();

    $this->seed(DemoContentSeeder::class);

    expect($counts())->toBe($first);
});

it('leaves a database that already has a user alone', function () {
    config(['app.demo_seed' => true]);
    User::factory()->create();

    $this->seed(DemoContentSeeder::class);

    expect(ClientCase::count())->toBe(0)->and(User::count())->toBe(1);
});

it('dates the Meier quote before its engagement shoot was delivered', function () {
    config(['app.demo_seed' => true]);

    $this->seed(DemoContentSeeder::class);

    $meier = ClientCase::query()->where('name', 'Meier & Kowalski')->firstOrFail();
    $sent = Quote::query()->where('case_id', $meier->id)->whereNotNull('sent_at')->min('sent_at');
    $delivered = $meier->shoots()->where('label', 'Verlobungsshooting')->firstOrFail()->status_entered_at;

    expect(Carbon::parse($sent)->lt($delivered))->toBeTrue()
        ->and($meier->lead()->firstOrFail()->captured_at->lt(Carbon::parse($sent)))->toBeTrue();
});

it('keeps factories and faker off the demo path', function () {
    foreach (['DemoContentSeeder', 'DemoCrmSeeder', 'DemoFillSeeder'] as $file) {
        $source = file_get_contents(database_path("seeders/{$file}.php"));

        expect($source)->not->toContain('::factory(')->not->toContain('fake(');
    }
});

<?php

use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Crm\Models\Task;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Media\Models\Asset;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Actions\IssueCreditNote;
use App\Payments\Models\Invoice;
use App\Privacy\Actions\DeleteTenant;
use App\Privacy\Actions\StudioDeletionConfirmation;
use App\Privacy\Models\StudioExport;
use App\Privacy\Notifications\Studio\StudioDeletionCode;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Settings\Enums\StudioExportKind;
use App\Support\AuditLogger;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

const CODE_PATH = '/einstellungen/studio-loeschen';

beforeEach(function () {
    Notification::fake();
    Storage::fake('media');
    Storage::fake('documents');
});

/** @return list<string> */
function tenantTables(): array
{
    return collect(Schema::getTables())->pluck('name')
        ->filter(fn (string $table) => Schema::hasColumn($table, 'tenant_id'))
        ->values()->all();
}

function mailedCode(User $owner): string
{
    $code = null;

    Notification::assertSentTo($owner, StudioDeletionCode::class, function (StudioDeletionCode $mail) use (&$code) {
        $code = (fn () => $this->code)->call($mail);

        return true;
    });

    return $code;
}

it('leaves no row in any table with a tenant_id', function () {
    Queue::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    $owner = staffMember(StaffRole::Admin);
    $installment = creditableInstallment();
    $project = $installment->invoice->case;
    app(IssueCreditNote::class)($installment->invoice, 25_000, 'Nachlass');

    $first = Quote::factory()->for($project, 'case')->create();
    Quote::factory()->for($project, 'case')->create(['predecessor_id' => $first->id]);
    Message::factory()->for(Thread::factory()->for($project, 'case'))->create();
    Task::factory()->create();
    renderedContract($project);
    Asset::factory()->for(Gallery::factory())->create();
    StudioExport::create(['kind' => StudioExportKind::Daten, 'status' => 'ready']);
    AuditLogger::record('contact.created', $owner);

    $filled = collect(tenantTables())->filter(fn (string $table) => DB::table($table)->exists());
    expect($filled->count())->toBeGreaterThan(20);

    app(DeleteTenant::class)(config('tenancy.tenant_id'), 'test');

    $left = collect(tenantTables())->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->filter();

    expect($left->all())->toBe(['audit_logs' => 1, 'studio_settings' => 1])
        ->and(AuditLog::query()->sole()->event)->toBe('studio.deleted')
        ->and(StudioSettings::query()->sole()->display_name)->toBeNull()
        ->and(User::query()->exists())->toBeFalse();
});

it('removes the files of the studio and only those', function () {
    $tenant = config('tenancy.tenant_id');

    foreach (["invoices/{$tenant}/a.pdf", "legacy-documents/{$tenant}/a.pdf", 'legacy-documents/other/a.pdf', "branding/{$tenant}/logo.png", 'form-instance-files/abc/1.pdf', 'invoices/other/b.pdf'] as $path) {
        Storage::disk('documents')->put($path, 'x');
    }

    foreach (["galleries/{$tenant}/g/original/1.jpg", "exports/{$tenant}/e.zip", 'galleries/other/1.jpg'] as $path) {
        Storage::disk('media')->put($path, 'x');
    }

    FormInstanceField::factory()->for(FormInstance::factory())->create()->files()->create(['path' => 'form-instance-files/abc/1.pdf', 'name' => '1.pdf', 'mime' => 'application/pdf', 'size' => 1]);

    app(DeleteTenant::class)(config('tenancy.tenant_id'), 'test');

    expect(Storage::disk('documents')->allFiles())->toEqualCanonicalizing(['invoices/other/b.pdf', 'legacy-documents/other/a.pdf'])
        ->and(Storage::disk('media')->allFiles())->toBe(['galleries/other/1.jpg']);
});

it('hides the page and every action from everybody but the owner', function () {
    $photographer = staffMember(StaffRole::Manager);

    $this->actingAs($photographer, 'staff')->get(CODE_PATH)->assertNotFound();
    $this->actingAs($photographer, 'staff')->post(CODE_PATH.'/code')->assertNotFound();
    $this->actingAs($photographer, 'staff')->post(CODE_PATH, ['code' => '123456'])->assertNotFound();
    $this->actingAs($photographer, 'staff')->delete(CODE_PATH)->assertNotFound();

    Notification::assertNothingSent();
    expect(StudioSettings::query()->sole()->deletion_requested_at)->toBeNull();
});

it('marks the studio only for the code that was mailed, once', function () {
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')->post(CODE_PATH, ['code' => '123456'])->assertSessionHasErrors('code');

    $this->post(CODE_PATH.'/code')->assertRedirect();
    $code = mailedCode($owner);

    $wrong = $code === '000000' ? '000001' : '000000';
    $this->post(CODE_PATH, ['code' => $wrong])->assertSessionHasErrors('code');
    expect(StudioSettings::query()->sole()->deletion_requested_at)->toBeNull();

    $this->post(CODE_PATH, ['code' => $code])->assertSessionHasNoErrors();
    expect(StudioSettings::query()->sole()->deletion_requested_at)->not->toBeNull();

    $this->delete(CODE_PATH);
    $this->post(CODE_PATH, ['code' => $code])->assertSessionHasErrors('code');
    expect(StudioSettings::query()->sole()->deletion_requested_at)->toBeNull();
});

it('locks out after five wrong codes, even for the right one', function () {
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')->post(CODE_PATH.'/code');
    $code = mailedCode($owner);

    foreach (range(1, 5) as $ignored) {
        $this->post(CODE_PATH, ['code' => $code === '000000' ? '000001' : '000000'])->assertSessionHasErrors('code');
    }

    $this->post(CODE_PATH, ['code' => $code])->assertSessionHasErrors('code');
    expect(StudioSettings::query()->sole()->deletion_requested_at)->toBeNull();
});

it('includes tenant-scoped invoice count and studio name on the deletion screen', function () {
    $owner = staffMember(StaffRole::Admin);
    app(UpdateStudioSetting::class)('display_name', 'Nordlicht Fotografie', $owner);

    Invoice::query()->forceCreate(['number' => 'RE-2026-0001', 'issued_at' => now()]);
    Invoice::query()->forceCreate(['number' => 'RE-2026-0002', 'issued_at' => now()]);

    DB::table('invoices')->insert([
        'tenant_id' => (string) Str::uuid(),
        'public_id' => strtolower(Str::random(24)),
        'number' => 'RE-2026-9999',
        'issued_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $props = $this->actingAs($owner, 'staff')
        ->get(CODE_PATH)
        ->assertOk()
        ->viewData('page')['props'];

    expect(integerIdPaths($props))->toBe([])
        ->and($props['studioName'])->toBe('Nordlicht Fotografie')
        ->and($props['counts']['invoices'])->toBe(2)
        ->and($props['counts'])->toHaveKeys(['projects', 'invoices', 'contacts', 'galleries', 'files']);
});

it('hides studio deletion from every non-admin role', function (StaffRole $role) {
    $user = staffMember($role);

    $this->actingAs($user, 'staff')->get(CODE_PATH)->assertNotFound();
    $this->actingAs($user, 'staff')->post(CODE_PATH.'/code')->assertNotFound();
    $this->actingAs($user, 'staff')->post(CODE_PATH, ['code' => '123456'])->assertNotFound();
    $this->actingAs($user, 'staff')->delete(CODE_PATH)->assertNotFound();

    Notification::assertNothingSent();
    expect(StudioSettings::query()->sole()->deletion_requested_at)->toBeNull();
})->with([
    StaffRole::Manager,
    StaffRole::Contributor,
    StaffRole::Reader,
]);

it('consumes a deletion code once across two tabs and does not overwrite an active request', function () {
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')->post(CODE_PATH.'/code')->assertRedirect();
    $code = mailedCode($owner);

    // Tab 1 redeems the code and schedules deletion (grace period, not immediate delete).
    $this->post(CODE_PATH, ['code' => $code])->assertSessionHasNoErrors();
    $scheduledAt = StudioSettings::query()->sole()->deletion_requested_at;
    expect($scheduledAt)->not->toBeNull();

    // Tab 2 submits the same code afterwards and is rejected cleanly.
    $this->post(CODE_PATH, ['code' => $code])->assertSessionHasErrors('code');
    expect(StudioSettings::query()->sole()->deletion_requested_at->equalTo($scheduledAt))->toBeTrue();
});

it('isolates deletion codes per tenant', function () {
    $owner = staffMember(StaffRole::Admin);

    $this->actingAs($owner, 'staff')->post(CODE_PATH.'/code')->assertRedirect();
    $code = mailedCode($owner);

    $originalTenant = config('tenancy.tenant_id');
    $otherTenant = (string) Str::uuid();

    try {
        config(['tenancy.tenant_id' => $otherTenant]);
        expect(fn () => app(StudioDeletionConfirmation::class)->redeem($owner, $code))
            ->toThrow(ValidationException::class);
    } finally {
        config(['tenancy.tenant_id' => $originalTenant]);
    }

    // Tenant A's code is still untouched and valid.
    $this->actingAs($owner, 'staff')->post(CODE_PATH, ['code' => $code])->assertSessionHasNoErrors();
    expect(StudioSettings::query()->sole()->deletion_requested_at)->not->toBeNull();
});

it('never exposes studio deletion on the api surface', function () {
    $owner = staffMember(StaffRole::Admin);
    $bearer = 'Bearer '.$owner->createToken('mcp', array_map(fn ($c) => $c->value, Capability::cases()))->plainTextToken;

    useSurface(Surface::API);

    $this->withHeader('Authorization', $bearer)
        ->withHeader('Idempotency-Key', 'del-1')
        ->postJson('/api/einstellungen/studio-loeschen', ['code' => '123456'])
        ->assertNotFound();

    $this->withHeader('Authorization', $bearer)
        ->postJson(CODE_PATH, ['code' => '123456'])
        ->assertNotFound();

    expect(StudioSettings::query()->sole()->deletion_requested_at)->toBeNull();
});

<?php

use App\Crm\Models\FormInstance;
use App\Crm\Models\FormInstanceField;
use App\Crm\Models\Task;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
use App\Enums\StaffRole;
use App\Gallery\Models\Gallery;
use App\Media\Models\Asset;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Actions\IssueCreditNote;
use App\Privacy\Actions\DeleteTenant;
use App\Privacy\Models\StudioExport;
use App\Privacy\Notifications\Studio\StudioDeletionCode;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Settings\Enums\StudioExportKind;
use App\Support\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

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

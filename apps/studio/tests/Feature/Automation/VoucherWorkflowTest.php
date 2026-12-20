<?php

use App\Automation\Actions\DeliverWorkflowEvent;
use App\Automation\Actions\SeedWorkflowTemplates;
use App\Automation\Actions\TickWorkflowRuns;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\ConsentPurpose;
use App\Crm\Enums\ConsentSource;
use App\Crm\Enums\ConsentStatus;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Voucher;
use App\Enums\StaffRole;
use App\Enums\WorkflowEventType;
use App\Models\StudioSettings;
use App\Models\WorkflowEvent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Mail::fake();
    StudioSettings::current()->forceFill(['timezone' => 'Europe/Berlin', 'care_mail_basis' => 'opt_out'])->save();
    StudioSettings::forgetCurrent();
    app(SeedWorkflowTemplates::class)();
    WorkflowDefinition::where('key', 'gutscheine')->update(['mode' => WorkflowMode::Draft]);
    $this->travelTo(CarbonImmutable::parse('2027-01-04 10:00', 'Europe/Berlin'));
});

function voucherCase(): ClientCase
{
    $case = ClientCase::factory()->create();
    $case->attachContact(Contact::factory()->create(['name' => 'Lena Berg', 'email' => 'lena@example.test']), CaseContactRole::Primary);

    test()->actingAs(staffMember(StaffRole::Admin), 'staff')->post("/auftraege/{$case->public_id}/gutschein", [
        'code' => 'WEIHNACHT-7',
        'value_cents' => 15000,
        'recipient_name' => 'Max Berg',
        'recipient_email' => 'max@example.test',
        'issued_on' => '2027-01-04',
        'expires_on' => '2027-06-30',
    ])->assertRedirect();

    app(DeliverWorkflowEvent::class)(WorkflowEvent::query()->where('type', WorkflowEventType::VoucherIssued)->latest('id')->firstOrFail());

    return $case;
}

function voucherTick(string $berlin): void
{
    test()->travelTo(CarbonImmutable::parse($berlin, 'Europe/Berlin'));
    app(TickWorkflowRuns::class)();
}

it('issues a voucher to buyer and recipient and drafts a reminder 8 and 2 weeks before it expires', function () {
    $case = voucherCase();
    $voucher = Voucher::sole();

    expect($voucher->buyer->email)->toBe('lena@example.test')
        ->and($voucher->recipient->email)->toBe('max@example.test')
        ->and($case->contacts()->pluck('email')->sort()->values()->all())->toBe(['lena@example.test', 'max@example.test']);

    voucherTick('2027-05-05 08:59');
    expect(WorkflowDraft::count())->toBe(0);

    voucherTick('2027-05-05 09:01');
    $first = WorkflowDraft::sole();
    expect($first->node_id)->toBe('erinnerung_1')
        ->and($first->missing)->toBe([])
        ->and($first->body)->toContain('150,00')->toContain('WEIHNACHT-7')->toContain('30.06.2027')
        ->and(count($first->contact_ids))->toBe(2);

    voucherTick('2027-06-16 09:01');
    expect(WorkflowDraft::orderBy('id')->pluck('node_id')->all())->toBe(['erinnerung_1', 'erinnerung_2']);
    Notification::assertNothingSent();
});

it('writes no reminder once the voucher is redeemed', function () {
    $case = voucherCase();

    $this->post("/auftraege/{$case->public_id}/gutschein/eingeloest")->assertRedirect();
    voucherTick('2027-05-05 09:01');
    voucherTick('2027-06-16 09:01');

    expect(WorkflowDraft::count())->toBe(0);
});

it('writes no reminder without care consent', function () {
    StudioSettings::current()->forceFill(['care_mail_basis' => 'opt_in'])->save();
    StudioSettings::forgetCurrent();
    $case = voucherCase();
    Contact::where('email', 'lena@example.test')->sole()->consents()->create(['purpose' => ConsentPurpose::Care, 'status' => ConsentStatus::Granted, 'source' => ConsentSource::Studio, 'recorded_at' => now()]);

    voucherTick('2027-05-05 09:01');

    expect(WorkflowDraft::count())->toBe(0);
});

it('corrects a voucher: the new expiry moves the reminder and a new recipient replaces the old one on the case', function () {
    $case = voucherCase();

    $this->put("/auftraege/{$case->public_id}/gutschein", [
        'code' => 'WEIHNACHT-7',
        'value_cents' => 20000,
        'recipient_name' => 'Mia Berg',
        'recipient_email' => 'mia@example.test',
        'issued_on' => '2027-01-04',
        'expires_on' => '2027-07-31',
    ])->assertRedirect();

    expect($case->contacts()->pluck('email')->sort()->values()->all())->toBe(['lena@example.test', 'mia@example.test'])
        ->and(Contact::where('email', 'max@example.test')->exists())->toBeTrue();

    voucherTick('2027-05-05 09:01');
    expect(WorkflowDraft::count())->toBe(0);

    voucherTick('2027-06-05 09:01');
    expect(WorkflowDraft::sole()->body)->toContain('200,00')->toContain('31.07.2027');
});

it('deletes a voucher with its recipient on the case, and writes no reminder', function () {
    $case = voucherCase();

    $this->delete("/auftraege/{$case->public_id}/gutschein")->assertRedirect();
    voucherTick('2027-05-05 09:01');

    expect(Voucher::count())->toBe(0)
        ->and($case->contacts()->pluck('email')->all())->toBe(['lena@example.test'])
        ->and(WorkflowDraft::count())->toBe(0);
});

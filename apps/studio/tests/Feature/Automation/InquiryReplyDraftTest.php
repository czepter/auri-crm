<?php

use App\Automation\Actions\SeedDefaultAutomationRules;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRule;
use App\Automation\Models\AutomationRun;
use App\Automation\Notifications\AutomationReminder;
use App\Catalog\Models\Package;
use App\Crm\Actions\CaptureInquiry;
use App\Crm\Data\CaptureInquiryData;
use App\Crm\Enums\ProjectType;
use App\Crm\Enums\ShootStatus;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Enums\StaffRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    app(SeedDefaultAutomationRules::class)();

    $package = Package::factory()->create(['project_type_key' => ProjectType::Wedding->value]);
    $package->items()->create(['title' => 'Reportage', 'unit_price' => 180000]);
});

function inquire(?string $email = 'lena@example.test'): ClientCase
{
    return app(CaptureInquiry::class)(CaptureInquiryData::from([
        'contact_name' => 'Lena Meier',
        'contact_email' => $email,
        'project_name' => 'Lena Meier',
        'type' => ProjectType::Wedding->value,
        'date' => '2027-06-12',
    ]), null);
}

it('drafts a first reply naming the package and the taken date', function () {
    $booked = ClientCase::factory()->create();
    Lead::factory()->create(['case_id' => $booked->id]);
    Shoot::factory()->atStatus(ShootStatus::Booked)->create(['case_id' => $booked->id, 'date' => '2027-06-12']);

    $project = inquire();
    $run = AutomationRun::sole();

    expect($run->status)->toBe(AutomationRunStatus::AwaitingApproval)
        ->and($run->contact_ids)->toBe([$project->primaryContact()->id])
        ->and($run->subject)->toBe('Ihre Anfrage: Hochzeit')
        ->and($run->body)->toContain('„Hochzeit Basis“, 1.800,00')
        ->toContain('Am 12.06.2027 sind wir leider nicht mehr frei.');
});

it('says the date is free and mails nothing on its own', function () {
    $project = inquire();

    expect(AutomationRun::sole()->body)->toContain('Ihr Wunschtermin am 12.06.2027 ist bei uns noch frei.');
    Notification::assertNotSentTo($project->primaryContact(), AutomationReminder::class);
});

it('skips the draft for an inquiry without an address', function () {
    inquire(null);

    expect(AutomationRun::sole()->status)->toBe(AutomationRunStatus::Skipped);
});

it('offers the inquiry fields on the inquiry rule alone', function () {
    $owner = staffMember(StaffRole::Admin);
    $reply = AutomationRule::query()->where('key', 'inquiry-first-reply')->sole();
    $other = AutomationRule::query()->where('key', 'booking-confirmation')->sole();
    $fields = ['name' => 'x', 'recipient_type' => 'client', 'notification_subject' => 'x', 'notification_body' => '{{ inquiry.package }}', 'is_active' => true];

    $this->actingAs($owner, 'staff')
        ->patch("/einstellungen/automationen/{$reply->public_id}", $fields)
        ->assertSessionHasNoErrors();
    $this->patch("/einstellungen/automationen/{$other->public_id}", $fields)
        ->assertSessionHasErrors('notification_body');
});

<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Voucher;
use App\Models\StudioSettings;
use App\Portal\Support\ClientAudience;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::PORTAL);
    StudioSettings::query()->update(['portal_payment_status_enabled' => true]);

    $this->case = ClientCase::factory()->create(['portal_visible' => true]);
    $this->buyer = Contact::factory()->create();
    $this->recipient = Contact::factory()->create();
    $this->case->attachContact($this->buyer, CaseContactRole::Primary);
    $this->case->attachContact($this->recipient, Voucher::RECIPIENT_ROLE);
});

dataset('case pages', ['', '/vertrag', '/angebot', '/zahlungen']);

it('leaves a case out of visibleProjects when the contact only holds the voucher recipient role', function () {
    expect($this->recipient->visibleProjects()->exists())->toBeFalse()
        ->and($this->buyer->visibleProjects()->whereKey($this->case->id)->exists())->toBeTrue();

    $this->actingAs($this->recipient, 'portal');
    expect(props('/')['bookings'])->toBe([]);
});

it('404s case pages for the voucher recipient and serves them to the buyer', function (string $page) {
    $url = "/projekte/{$this->case->public_id}{$page}";

    $this->actingAs($this->recipient, 'portal')->get($url)->assertNotFound();
    $this->actingAs($this->buyer, 'portal')->get($url)->assertOk();
})->with('case pages');

it('keeps the case visible when the voucher recipient also holds another role on it', function (string $page) {
    $this->case->attachContact($this->recipient, CaseContactRole::Partner);

    $this->actingAs($this->recipient, 'portal')
        ->get("/projekte/{$this->case->public_id}{$page}")
        ->assertOk();
})->with('case pages');

it('leaves the voucher recipient out of the client audience', function () {
    $this->case->contacts()->updateExistingPivot($this->buyer->id, ['role' => CaseContactRole::Partner->value]);

    expect(app(ClientAudience::class)->forCase($this->case)->pluck('id')->all())->toBe([$this->buyer->id]);
});

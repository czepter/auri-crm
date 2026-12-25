<?php

use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\CaseNameOrigin;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Shoot;
use App\Models\StudioSettings;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    useSurface(Surface::PORTAL);
    Cache::store('redis')->flush();
    StudioSettings::query()->update(['portal_payment_status_enabled' => true, 'tax_number' => '22/123/45678']);
    Storage::fake('media');
    Storage::fake('documents');
    Bus::fake();
});

it('shows the rebuilt title to the contact who stays, on every page of the booking', function () {
    $anna = Contact::factory()->create(['name' => 'TEST Paar Anna']);
    $bert = Contact::factory()->create(['name' => 'TEST Paar Bert']);
    $project = ClientCase::factory()->create(['name' => 'TEST Paar Anna — Hochzeit', 'type' => 'wedding', 'portal_visible' => true]);
    $project->forceFill(['name_origin' => CaseNameOrigin::ContactAndType])->save();
    $project->attachContact($anna, CaseContactRole::Primary);
    $project->attachContact($bert, CaseContactRole::Partner);
    markBooked($project);
    $shoot = Shoot::factory()->for($project, 'case')->on('2027-06-21')->create(['is_primary' => true]);
    Quote::factory()->for($project, 'case')->create(['status' => QuoteStatus::Sent, 'sent_at' => now()]);
    renderedContract($project);
    $plan = PaymentPlan::factory()->for($project, 'case')->create(['total' => 100_000]);
    $installment = PaymentInstallment::factory()->for($plan, 'plan')->create(['amount' => 100_000, 'due_on' => now()->addWeek()->toDateString()]);
    $invoice = app(IssueInvoice::class)($installment)->fresh();
    $issued = $invoice->getAttributes();

    app(EraseContactDsgvo::class)($anna);

    $this->actingAs($bert, 'portal');
    $base = "/projekte/{$project->public_id}";

    $this->get('/')->assertRedirect($base);

    expect(props($base)['project']['name'])->toBe('TEST Paar Bert — Hochzeit')
        ->and(props("{$base}/angebot")['project']['name'])->toBe('TEST Paar Bert — Hochzeit')
        ->and(props("{$base}/zahlungen")['project']['name'])->toBe('TEST Paar Bert — Hochzeit')
        ->and(props("{$base}/vertrag")['project']['name'])->toBe('TEST Paar Bert — Hochzeit')
        ->and(props("{$base}/zahlungen/{$invoice->public_id}")['project']['name'])->toBe('TEST Paar Bert — Hochzeit')
        ->and(props("{$base}/tag/{$shoot->public_id}")['day']['case'])->toBe('TEST Paar Bert — Hochzeit')
        ->and($invoice->fresh()->getAttributes())->toBe($issued);
});

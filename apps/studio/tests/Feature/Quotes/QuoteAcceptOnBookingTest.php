<?php

use App\Crm\Actions\ReadCaseHistory;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Enums\LeadStage;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Crm\Support\CaseActivity;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Actions\IssueInvoice;
use App\Payments\Actions\MarkInstallmentPaid;
use App\Payments\Enums\SettledVia;
use App\Payments\Models\InvoiceDraft;
use App\Payments\Models\PaymentInstallment;
use App\Payments\Models\PaymentPlan;
use App\Quotes\Actions\AcceptQuote;
use App\Quotes\Data\QuoteData;
use App\Quotes\Enums\PricingMode;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuotePaymentStage;
use App\Quotes\Notifications\QuoteAcceptanceConfirmation;
use App\Quotes\Notifications\Studio\QuoteAccepted;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();

    $this->case = ClientCase::factory()->create(['portal_visible' => true]);
    $this->case->attachContact($this->contact = Contact::factory()->create(), CaseContactRole::Primary);
    Lead::factory()->for($this->case, 'case')->atStage(LeadStage::QuoteSent)->create();
    // With a date the booked project stands on its shoot, past the quote step.
    Shoot::factory()->for($this->case, 'case')->create();
    $this->admin = User::factory()->withMfa()->create();
});

function openQuote(ClientCase $case, array $attributes = [], int $stages = 0): Quote
{
    $quote = Quote::factory()->for($case, 'case')->create(['status' => QuoteStatus::Sent, 'number' => 'AN-1', 'net' => 100_000, 'total' => 100_000, ...$attributes]);

    foreach (range(1, $stages) as $index) {
        if ($stages > 0) {
            QuotePaymentStage::factory()->for($quote)->create(['percent' => intdiv(100, $stages), 'sort_order' => $index]);
        }
    }

    return $quote;
}

function bookFrom(string $route, array $data = [])
{
    $case = test()->case;
    $http = test()->actingAs(test()->admin, 'staff');

    return $route === 'project'
        ? $http->post("/auftraege/{$case->public_id}/buchung", $data)
        : $http->post("/anfragen/{$case->public_id}/stufe", ['stage' => 'booked', ...$data]);
}

function headerProps(): array
{
    $case = test()->case->fresh();
    $screen = $case->isBooked() ? 'auftraege' : 'anfragen';

    return test()->actingAs(test()->admin, 'staff')->get("/{$screen}/{$case->public_id}")->assertOk()->viewData('page')['props']['header'];
}

function acceptedStep(): string
{
    return collect(headerProps()['track'])->firstWhere('key', LeadStage::QuoteAccepted->value)['state'];
}

function revoke(Quote $quote)
{
    return test()->actingAs(test()->admin, 'staff')->delete("/angebote/{$quote->public_id}/angenommen");
}

it('leaves the quote open when only booked', function (string $route) {
    $quote = openQuote($this->case, stages: 2);

    bookFrom($route)->assertSessionHasNoErrors();

    expect($this->case->fresh()->isBooked())->toBeTrue()
        ->and($quote->fresh()->status)->toBe(QuoteStatus::Sent)
        ->and(PaymentPlan::count())->toBe(0)
        ->and(acceptedStep())->toBe('todo')
        ->and(headerProps()['openQuotes'])->toBe([]);
})->with(['project', 'lead']);

it('accepts as the studio, then books', function (string $route, int $stages) {
    $quote = openQuote($this->case, stages: $stages);

    expect(headerProps()['openQuotes'])->toBe([['id' => $quote->public_id, 'number' => 'AN-1', 'gross' => $quote->gross()]]);

    bookFrom($route, ['quote' => $quote->public_id])->assertSessionHasNoErrors();

    $accepted = $quote->fresh();
    expect($accepted->status)->toBe(QuoteStatus::Accepted)
        ->and($accepted->accepted_at)->not->toBeNull()
        ->and($this->case->fresh()->isBooked())->toBeTrue()
        ->and(PaymentPlan::count())->toBe($stages > 0 ? 1 : 0)
        ->and(PaymentInstallment::count())->toBe($stages)
        ->and(acceptedStep())->toBe('done')
        ->and(QuoteData::fromModel($accepted)->acceptedVia)->toBe('staff')
        ->and(collect(CaseActivity::for($this->case))->pluck('label'))->toContain('Angebot AN-1 vom Studio als angenommen markiert');

    Notification::assertSentTo($this->admin, QuoteAccepted::class);
    Notification::assertNotSentTo($this->contact, QuoteAcceptanceConfirmation::class);
})->with(['project', 'lead'])->with([0, 2]);

function historyActor(string $label): ?string
{
    return collect(app(ReadCaseHistory::class)(test()->case->fresh(), test()->admin)->rows)->firstWhere('label', $label)?->actor;
}

it('names the studio member who accepted on booking, never the client', function (string $route) {
    $quote = openQuote($this->case);

    bookFrom($route, ['quote' => $quote->public_id])->assertSessionHasNoErrors();

    expect(historyActor('Angebot AN-1 vom Studio als angenommen markiert'))->toBe($this->admin->name);

    revoke($quote)->assertSessionHasNoErrors();

    expect(historyActor('Annahme von Angebot AN-1 zurückgenommen'))->toBe($this->admin->name);
})->with(['project', 'lead']);

it('names the studio member who marked the quote accepted', function () {
    $quote = openQuote($this->case);

    $this->actingAs($this->admin, 'staff')->post("/angebote/{$quote->public_id}/angenommen")->assertSessionHasNoErrors();

    expect(historyActor('Angebot AN-1 vom Studio als angenommen markiert'))->toBe($this->admin->name);
});

it('names whose yes it was in the history', function (?string $via, string $label) {
    $log = new AuditLog(['event' => 'quote.accepted', 'context' => ['number' => 'AN-1', ...$via ? ['via' => $via] : []]]);

    expect(CaseActivity::label($log))->toBe($label);
})->with([
    ['sign_in', 'Angebot AN-1 von der Kundin angenommen'],
    ['api', 'Angebot AN-1 angenommen'],
    [null, 'Angebot AN-1 angenommen'],
]);

it('shows the amount a configurable quote will have after the yes', function (bool $slider) {
    $factory = $slider ? Quote::factory()->slider() : Quote::factory();
    $quote = $factory->for($this->case, 'case')->create([
        'status' => QuoteStatus::Sent, 'pricing_mode' => PricingMode::Choice, 'vat_mode' => 'standard', 'vat_rate' => 19, 'vat_amount' => 28_500, 'net' => 150_000, 'total' => 150_000,
    ]);
    $quote->items()->create(['title' => 'Basis', 'unit_price' => 100_000]);
    $option = $quote->items()->create(['title' => 'Album', 'unit_price' => 50_000, 'selectable' => true, 'selected' => true]);

    $shown = headerProps()['openQuotes'][0]['gross'];

    expect($option->fresh()->selected)->toBeTrue();

    bookFrom('project', ['quote' => $quote->public_id])->assertSessionHasNoErrors();

    expect($quote->fresh()->gross())->toBe($shown);

    revoke($quote)->assertSessionHasNoErrors();

    $restored = $quote->fresh();
    expect($restored->status)->toBe(QuoteStatus::Sent)
        ->and([$restored->hours, $restored->total, $restored->net, $restored->vat_amount])->toBe([$quote->hours, 150_000, 150_000, $quote->vat_amount])
        ->and($option->fresh()->selected)->toBeTrue();
})->with([false, true]);

it('accepts only the chosen one of several quotes', function () {
    $first = openQuote($this->case);
    $second = openQuote($this->case, ['number' => 'AN-2']);

    expect(array_column(headerProps()['openQuotes'], 'number'))->toBe(['AN-1', 'AN-2']);

    bookFrom('project', ['quote' => $second->public_id]);

    expect($first->fresh()->status)->toBe(QuoteStatus::Sent)
        ->and($second->fresh()->status)->toBe(QuoteStatus::Accepted);
});

it('books nothing when the quote cannot be accepted', function (string $route, Closure $make) {
    $quote = $make($this->case);
    $status = $quote->status;

    bookFrom($route, ['quote' => $quote->public_id])->assertSessionHasErrors('quote');

    expect($this->case->fresh()->isBooked())->toBeFalse()
        ->and($quote->fresh()->status)->toBe($status)
        ->and($this->case->lead->fresh()->stage->key)->toBe(LeadStage::QuoteSent->value);
    Notification::assertNothingSent();
})->with(['project', 'lead'])->with([
    'foreign' => [fn () => openQuote(ClientCase::factory()->create())],
    'expired' => [fn (ClientCase $case) => openQuote($case, ['valid_until' => today()->subDay()])],
    'superseded' => [fn (ClientCase $case) => openQuote($case, ['status' => QuoteStatus::Superseded])],
    'no primary contact' => [function (ClientCase $case) {
        $case->contacts()->detach();

        return openQuote($case);
    }],
]);

it('keeps no acceptance when the booking fails', function () {
    $quote = openQuote($this->case);
    $this->case->forceFill(['closed_at' => now(), 'close_outcome' => 'lost'])->save();

    bookFrom('lead', ['quote' => $quote->public_id])->assertSessionHasErrors('stage');

    expect($quote->fresh()->status)->toBe(QuoteStatus::Sent)
        ->and($quote->acceptances()->count())->toBe(0);
    Notification::assertNothingSent();
});

it('books without accepting for someone who may not manage quotes', function (string $route) {
    $quote = openQuote($this->case);
    Gate::before(fn ($user, string $ability) => $ability === 'manageQuotes' ? false : null);

    bookFrom($route, ['quote' => $quote->public_id])->assertSessionHasNoErrors();

    expect($this->case->fresh()->isBooked())->toBeTrue()
        ->and($quote->fresh()->status)->toBe(QuoteStatus::Sent);
})->with(['project', 'lead']);

it('treats a second request as done', function (string $route) {
    $quote = openQuote($this->case, stages: 2);

    bookFrom($route, ['quote' => $quote->public_id]);
    bookFrom($route, ['quote' => $quote->public_id])->assertSessionHasNoErrors();

    expect($quote->acceptances()->count())->toBe(1)
        ->and(PaymentPlan::count())->toBe(1);
})->with(['project', 'lead']);

it('takes an untouched studio acceptance back', function () {
    $quote = openQuote($this->case, stages: 2);
    bookFrom('project', ['quote' => $quote->public_id]);

    revoke($quote)->assertSessionHasNoErrors();
    revoke($quote)->assertSessionHasNoErrors();

    $restored = $quote->fresh();
    expect([$restored->status, $restored->accepted_at, $restored->accepted_by_contact_id])->toBe([QuoteStatus::Sent, null, null])
        ->and($this->case->fresh()->isBooked())->toBeTrue()
        ->and(PaymentPlan::count())->toBe(0)
        ->and(PaymentInstallment::count())->toBe(0)
        ->and($quote->acceptances()->count())->toBe(1)
        ->and(AuditLog::whereIn('event', ['quote.accepted', 'quote.acceptance_revoked', 'payment_plan.created', 'payment_plan.deleted'])->count())->toBe(4)
        ->and(QuoteData::fromModel($restored)->acceptedVia)->toBeNull()
        ->and(collect(CaseActivity::for($this->case))->pluck('label'))->toContain('Annahme von Angebot AN-1 zurückgenommen');
});

it('refuses to take back what something was built on', function (string $reason, Closure $touch) {
    StudioSettings::current()->update(['tax_number' => '22/123/45678']);
    Storage::fake('documents');
    Bus::fake();
    $quote = openQuote($this->case, stages: 2);
    $quote->items()->create(['title' => 'Basis', 'unit_price' => 100_000]);
    bookFrom('project', ['quote' => $quote->public_id]);

    $this->travel(1)->minutes();
    $touch($this->case->fresh());

    revoke($quote)->assertSessionHasErrors(['quote' => __("quotes.revoke.{$reason}")]);

    expect($quote->fresh()->status)->toBe(QuoteStatus::Accepted)
        ->and(PaymentPlan::count())->toBe(1);
})->with([
    'issued invoice' => ['invoiced', fn (ClientCase $case) => app(IssueInvoice::class)($case->paymentPlan->installments()->first())],
    'invoice draft' => ['draft', fn (ClientCase $case) => InvoiceDraft::create(['case_id' => $case->id, 'payload' => []])],
    'payment' => ['paid', fn (ClientCase $case) => app(MarkInstallmentPaid::class)($case->paymentPlan->installments()->first(), SettledVia::Transfer, today(), null)],
    'changed plan' => ['planChanged', fn (ClientCase $case) => $case->paymentPlan->installments()->first()->update(['due_on' => today()->addWeek()])],
    'plan made by hand' => ['planForeign', fn (ClientCase $case) => AuditLog::query()->getConnection()->table('audit_logs')->where('event', 'payment_plan.created')->update(['context' => '{}'])],
    'client acceptance' => ['byClient', fn (ClientCase $case) => $case->quotes()->first()->acceptances()->update(['via' => 'sign_in'])],
]);

it('refuses without the state from before the yes', function () {
    $quote = openQuote($this->case);
    app(AcceptQuote::class)($quote, $this->contact, null, via: 'staff');
    DB::table('audit_logs')->where('event', 'quote.accepted')->update(['context' => '{}']);

    revoke($quote)->assertSessionHasErrors(['quote' => __('quotes.revoke.noSnapshot')]);
});

it('keeps an accepted quote locked otherwise', function () {
    $quote = openQuote($this->case);
    app(AcceptQuote::class)($quote, $this->contact, null);
    $quote = $quote->fresh();

    expect(fn () => $quote->update(['status' => QuoteStatus::Sent]))->toThrow(RuntimeException::class);

    $quote = $quote->fresh();
    $quote->revokingAcceptance = true;
    expect(fn () => $quote->update(['status' => QuoteStatus::Sent, 'intro' => 'x']))->toThrow(RuntimeException::class)
        ->and(fn () => $quote->fresh()->update(['net' => 1]))->toThrow(RuntimeException::class);

    $quote = $quote->fresh();
    $quote->revokingAcceptance = true;
    expect(fn () => $quote->update(['status' => QuoteStatus::Draft]))->toThrow(RuntimeException::class);
});

it('shows the client no open claim after a studio acceptance', function () {
    $quote = openQuote($this->case, stages: 2);
    bookFrom('project', ['quote' => $quote->public_id]);

    useSurface(Surface::PORTAL);
    Cache::store('redis')->flush();
    StudioSettings::query()->first()->update(['portal_payment_status_enabled' => true]);
    Cache::store('redis')->flush();

    $props = $this->actingAs($this->contact, 'portal')->get("/projekte/{$this->case->public_id}/zahlungen")->assertOk()->viewData('page')['props'];

    expect(array_column($props['plan']['installments'], 'portalState'))->toBe(['planned', 'planned']);
});

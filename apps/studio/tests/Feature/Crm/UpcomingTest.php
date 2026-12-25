<?php

use App\Crm\Actions\ReadCaseHistory;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Crm\Screens\ReadUpcoming;
use App\Crm\Support\CaseActivity;
use App\Enums\StaffRole;
use App\Payments\Actions\IssueInvoice;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('documents');
    $this->travelTo('2026-08-20 12:00:00');
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    $this->actingAs(staffMember(StaffRole::Admin), 'staff');
    $deposit = invoiceablePlan();
    $this->project = $deposit->plan->case;
    $this->invoice = app(IssueInvoice::class)($deposit);
    $this->travelTo('2026-09-05 12:00:00');
});

function upcoming(?StaffRole $role = StaffRole::Admin): array
{
    return app(ReadUpcoming::class)(test()->project->fresh(), staffMember($role));
}

it('lists overdue first, then by date, within the windows', function () {
    foreach ([7 => 'AN-7', 8 => 'AN-8'] as $days => $number) {
        Quote::factory()->for($this->project, 'case')->create(['status' => QuoteStatus::Sent, 'number' => $number, 'valid_until' => today()->addDays($days)]);
    }
    foreach ([14 => 'Feier', 15 => 'Später'] as $days => $label) {
        Shoot::factory()->for($this->project, 'case')->on(today()->addDays($days)->toDateString())->create(['label' => $label]);
    }
    Task::factory()->for($this->project, 'case')->create(['title' => 'Heute', 'due_on' => today()]);
    Task::factory()->for($this->project, 'case')->create(['title' => 'Alt', 'due_on' => today()->subDays(2)]);
    Task::factory()->for($this->project, 'case')->create(['title' => 'Morgen', 'due_on' => today()->addDay()]);

    expect(array_map(fn ($item) => [$item->title, $item->overdue, $item->days], upcoming()))->toBe([
        [$this->invoice->number, true, 4],
        ['Alt', true, 2],
        ['Heute', false, 0],
        ['AN-7', false, 0],
        ['Feier', false, 0],
    ]);
});

it('names an invoice not yet sent while nothing on it is late', function () {
    $this->travelTo('2026-08-20 12:00:00');

    expect(upcoming())->toHaveCount(1)
        ->and(upcoming()[0])->kind->toBe('invoiceUnsent')->href->toBe("/rechnungen/{$this->invoice->public_id}");
});

it('leaves invoices out without the payment right', function () {
    expect(upcoming(StaffRole::Reader))->toBeEmpty();
});

it('names and links a payment by the invoice of its rate', function () {
    $rate = $this->invoice->installments()->first();
    AuditLogger::record('payment_installment.paid', null, [], $rate->public_id, $this->project->id);

    expect(collect(CaseActivity::for($this->project))->firstWhere('event', 'payment_installment.paid')['label'])
        ->toBe("Zahlung zu {$this->invoice->number} erhalten")
        ->and(collect(app(ReadCaseHistory::class)($this->project, staffMember(StaffRole::Admin))->rows)
            ->firstWhere('label', "Zahlung zu {$this->invoice->number} erhalten")->href)
        ->toBe("/rechnungen/{$this->invoice->public_id}");
});

<?php

use App\Crm\Actions\ReadCaseHistory;
use App\Crm\Models\ClientCase;
use App\Enums\StaffRole;
use App\Quotes\Models\Quote;
use App\Support\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-23 12:00:00');
    $this->project = ClientCase::factory()->booked()->create();
    $this->admin = staffMember(StaffRole::Admin);
});

function history(?string $cursor = null)
{
    return app(ReadCaseHistory::class)(test()->project, test()->admin, $cursor);
}

function logged(string $event, array $context = [], ?string $subject = null): void
{
    AuditLogger::record($event, null, $context, $subject, test()->project->id);
}

it('takes a number from the log, else from the quote, and links only what exists', function () {
    $quote = Quote::factory()->for($this->project, 'case')->create(['number' => 'AN-2026-5']);

    logged('quote.sent', [], $quote->public_id);
    $this->travel(1)->minutes();
    logged('quote.revised', ['predecessor' => $quote->public_id], 'revision');
    $this->travel(1)->minutes();
    logged('quote.accepted', ['number' => 'AN-2026-1'], 'deleted');
    $this->travel(1)->minutes();
    logged('quote.followed_up', [], 'deleted');

    expect(array_map(fn ($row) => [$row->label, $row->href], history()->rows))->toBe([
        ['Angebot nachgefasst', null],
        ['Angebot AN-2026-1 angenommen', null],
        ['Angebot AN-2026-5 überarbeitet', "/angebote/{$quote->public_id}"],
        ['Angebot AN-2026-5 gesendet', "/angebote/{$quote->public_id}"],
    ]);
});

it('folds two of one event by one person on one day', function () {
    logged('quote.sent', ['number' => 'AN-1']);
    $this->travel(1)->minutes();
    logged('quote.sent', ['number' => 'AN-2']);
    AuditLogger::record('quote.sent', $this->admin, ['number' => 'AN-3'], null, $this->project->id);
    $this->travel(-1)->days();
    logged('quote.sent', ['number' => 'AN-4']);

    $rows = history()->rows;

    expect(array_map(fn ($row) => $row->label, $rows))
        ->toBe(['Angebot AN-3 gesendet', '2 Angebote gesendet', 'Angebot AN-4 gesendet'])
        ->and(array_map(fn ($item) => $item->label, $rows[1]->items))
        ->toBe(['Angebot AN-2 gesendet', 'Angebot AN-1 gesendet']);
});

it('pages without repeating or losing a row', function () {
    // Same second on purpose, and a group that counts as one row.
    foreach (range(1, 23) as $number) {
        AuditLogger::record('quote.sent', staffMember(), ['number' => "AN-{$number}"], null, $this->project->id);
    }
    logged('project.booked');
    logged('project.booked');

    $labels = [];
    $cursor = null;
    $sizes = [];
    do {
        $page = history($cursor);
        $sizes[] = count($page->rows);
        $labels = [...$labels, ...array_map(fn ($row) => $row->label, $page->rows)];
        $cursor = $page->next;
    } while ($cursor !== null);

    expect($sizes)->toBe([10, 10, 4])
        ->and(array_unique($labels))->toHaveCount(24);
});

it('has no time for a date written down without one', function () {
    AuditLogger::record('lead.lost', null, [], null, $this->project->id, occurredAt: CarbonImmutable::parse('2026-12-20'));

    expect(history()->rows[0])->hasTime->toBeFalse()->day->toBe('2026-12-20');
});

it('names the client on what the client did', function () {
    $contact = bookedContactProject()->primaryContact();
    logged('quote.accepted', ['contact' => $contact->public_id]);

    expect(history()->rows[0]->actor)->toBe($contact->name);
});

it('names the client who accepted herself', function () {
    $contact = bookedContactProject()->primaryContact();
    logged('quote.accepted', ['contact' => $contact->public_id, 'via' => 'sign_in']);

    expect(history()->rows[0]->actor)->toBe($contact->name);
});

it('does not name the client on a yes the studio or the API recorded', function (string $via) {
    $contact = bookedContactProject()->primaryContact();
    logged('quote.accepted', ['contact' => $contact->public_id, 'via' => $via]);

    expect(history()->rows[0]->actor)->toBeNull();
})->with(['staff', 'api']);

it('names the token user on a yes recorded through the API', function () {
    $contact = bookedContactProject()->primaryContact();
    AuditLogger::record('quote.accepted', $this->admin, ['contact' => $contact->public_id, 'via' => 'api'], null, $this->project->id);

    expect(history()->rows[0]->actor)->toBe($this->admin->name);
});

it('never folds a yes of the studio into one of the client', function () {
    $contact = bookedContactProject()->primaryContact();
    logged('quote.accepted', ['contact' => $contact->public_id, 'via' => 'staff']);
    logged('quote.accepted', ['contact' => $contact->public_id, 'via' => 'sign_in']);

    expect(history()->rows)->toHaveCount(2);
});

it('leaves money out for someone without the payment right', function () {
    logged('payments.invoice.issued', ['number' => 'RE-1']);
    logged('payment_installment.paid');
    logged('payment_plan.created');
    logged('quote.sent');

    $rows = $this->actingAs(staffMember(StaffRole::Reader), 'staff')
        ->getJson("/auftraege/{$this->project->public_id}/verlauf/eintraege")
        ->assertOk()->json('rows');
    $thread = props("/auftraege/{$this->project->public_id}/verlauf")['thread'];

    expect(array_column($rows, 'label'))->toBe(['Angebot gesendet'])
        ->and(array_column($thread, 'body'))->toBe(['Angebot gesendet'])
        ->and(history()->rows)->toHaveCount(4);
});

it('refuses a cursor it did not write', function () {
    $this->actingAs($this->admin, 'staff')
        ->getJson("/auftraege/{$this->project->public_id}/verlauf/eintraege?cursor=nonsense")
        ->assertStatus(422);
});

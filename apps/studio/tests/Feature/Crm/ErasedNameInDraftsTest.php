<?php

use App\Automation\Actions\Workflow\MessageAction;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Automation\Models\WorkflowRunLog;
use App\Automation\Support\WorkflowPlaceholders;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Payments\Models\PaymentPlan;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Privacy\Data\RetentionPolicyData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

function openDraft(ClientCase $case, array $contacts, string $subject, string $body, string $status = 'open', array $nodes = []): WorkflowDraft
{
    $definition = WorkflowDefinition::create(['key' => fake()->unique()->slug(2), 'name' => 'Nachfassen', 'mode' => WorkflowMode::Draft]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'published_at' => now(),
        'graph' => ['schema_version' => 1, 'nodes' => [...$nodes, ['id' => 'end', 'type' => 'end', 'params' => []]]],
    ]);
    $run = WorkflowRun::create([
        'workflow_definition_id' => $definition->id,
        'workflow_version_id' => $version->id,
        'case_id' => $case->id,
        'status' => WorkflowRunStatus::Waiting,
        'current_node_id' => 'end',
        'dedupe_key' => fake()->uuid(),
    ]);

    return WorkflowDraft::create([
        'workflow_run_id' => $run->id,
        'case_id' => $case->id,
        'node_id' => 'a1',
        'effect_key' => fake()->uuid(),
        'channel' => 'mail',
        'subject' => $subject,
        'body' => $body,
        'contact_ids' => collect($contacts)->pluck('id')->all(),
        'missing' => [],
        'status' => $status,
    ]);
}

it('deletes open drafts to or naming an erased contact and keeps the others', function () {
    $lena = Contact::factory()->create(['name' => 'Lena Meier', 'email' => 'lena@example.test']);
    $tom = Contact::factory()->create(['name' => 'Tom Kowalski', 'email' => 'tom@example.test']);
    $shared = ClientCase::factory()->create(['name' => 'Hochzeit']);
    $shared->attachContact($lena, CaseContactRole::Primary);
    $shared->attachContact($tom, CaseContactRole::Partner);
    $booked = ClientCase::factory()->create(['name' => 'Portrait']);
    $booked->attachContact($lena, CaseContactRole::Primary);
    PaymentPlan::factory()->for(markBooked($booked), 'case')->create(['total' => 100000]);
    $elsewhere = ClientCase::factory()->create(['name' => 'Familie']);
    $elsewhere->attachContact($tom, CaseContactRole::Primary);

    $toBoth = openDraft($shared, [$lena, $tom], 'Euer Termin', "Hallo Lena und Tom,\n\nbis bald.");
    $greetsHer = openDraft($shared, [$tom], 'Termin', "Guten Tag Lena Meier,\n\nbis bald.");
    $lastName = openDraft($shared, [$tom], 'Frau Meier', "Hallo Tom,\n\nbis bald.");
    $address = openDraft($shared, [$tom], 'Termin', "Hallo Tom,\n\nKopie an lena@example.test.");
    $toHerOnBooked = openDraft($booked, [$lena], 'Rate', "Hallo,\n\ndie Rate ist fällig.");
    $partnerOnly = openDraft($shared, [$tom], 'Termin', "Hallo Tom,\n\nMagdalena bringt die Ringe.");
    $otherCase = openDraft($elsewhere, [$tom], 'Familie', "Hallo Tom,\n\nbis bald.");
    $decided = openDraft($shared, [$lena, $tom], 'Gesendet', "Hallo Lena und Tom,\n\nbis bald.", 'sent');

    app(EraseContactDsgvo::class)($lena);

    expect(WorkflowDraft::query()->whereKey([$toBoth->id, $greetsHer->id, $lastName->id, $address->id, $toHerOnBooked->id])->exists())->toBeFalse()
        ->and($partnerOnly->fresh()->only(['subject', 'body', 'contact_ids', 'status']))->toBe($partnerOnly->only(['subject', 'body', 'contact_ids', 'status']))
        ->and($otherCase->fresh()->only(['subject', 'body', 'contact_ids', 'status']))->toBe($otherCase->only(['subject', 'body', 'contact_ids', 'status']))
        ->and($decided->fresh())->not->toBeNull();
});

/** @return array{0: ClientCase, 1: Contact, 2: Contact} */
function erasedCouple(string $leaving = 'Lena Maria Meier', string $staying = 'Tom Meier', string $title = 'Hochzeit'): array
{
    $gone = Contact::factory()->create(['name' => $leaving, 'email' => 'weg@example.test']);
    $kept = Contact::factory()->create(['name' => $staying, 'email' => 'bleibt@example.test']);
    $case = ClientCase::factory()->create(['name' => $title]);
    $case->attachContact($gone, CaseContactRole::Primary);
    $case->attachContact($kept, CaseContactRole::Partner);

    return [$case, $gone, $kept];
}

/** @param  list<Contact>  $recipients */
function greetedDraft(ClientCase $case, array $recipients, string $text = 'bis bald.'): WorkflowDraft
{
    return openDraft($case, $recipients, 'Termin', MessageAction::greeting(collect($recipients))."\n\n".$text);
}

function survives(WorkflowDraft $draft): bool
{
    return WorkflowDraft::query()->whereKey($draft->id)->exists();
}

dataset('address', ['du' => 'informal', 'sie' => 'formal']);

it('separates a partner of the same surname from the erased contact', function (string $register) {
    StudioSettings::current()->update(['client_register' => $register]);
    [$case, $lena, $tom] = erasedCouple();
    $titled = ClientCase::factory()->create(['name' => 'Lena Maria Meier']);
    $titled->attachContact($lena, CaseContactRole::Primary);
    $titled->attachContact($tom, CaseContactRole::Partner);

    $gone = [
        'to her' => greetedDraft($case, [$lena]),
        'to both' => greetedDraft($case, [$lena, $tom]),
        'greeting her' => openDraft($case, [$tom], 'Termin', MessageAction::greeting(collect([$lena]))),
        'by project title' => greetedDraft($titled, [$tom], 'Euer Projekt '.$titled->name.' steht.'),
        'by first name in a title' => greetedDraft($case, [$tom], 'Die Galerie „Lena & Tom“ ist online.'),
        'first and last' => greetedDraft($case, [$tom], 'Lena Meier kommt mit.'),
        'last names' => greetedDraft($case, [$tom], 'Hallo Maria Meier.'),
    ];
    $kept = [
        'to him' => greetedDraft($case, [$tom]),
        'shared surname' => greetedDraft($case, [$tom], 'Grüße an Frau Meier.'),
    ];

    app(EraseContactDsgvo::class)($lena);

    expect(array_keys(array_filter($gone, 'survives')))->toBe([])
        ->and(array_keys(array_filter($kept, 'survives')))->toBe(array_keys($kept));
})->with('address');

it('counts a name part only where nobody else on the case carries it', function (string $leaving, string $staying, string $hit, string $spared) {
    [$case, $gone, $kept] = erasedCouple($leaving, $staying);
    $named = openDraft($case, [$kept], 'Termin', $hit);
    $other = openDraft($case, [$kept], 'Termin', $spared);

    app(EraseContactDsgvo::class)($gone);

    expect(survives($named))->toBeFalse()->and(survives($other))->toBeTrue();
})->with([
    'same first name' => ['Lena Meier', 'Lena Schmidt', 'Frau Meier kommt.', 'Hallo Lena,'],
    'one word' => ['Lena', 'Tom Meier', 'Hallo lena,', 'Magdalena kommt.'],
    'one word shared' => ['Lena', 'Lena Schmidt', 'weg@example.test', 'Hallo Lena,'],
    'hyphen leaving' => ['Anna-Lena Meier', 'Lena Schulz', 'Hallo Anna-Lena,', 'Hallo Lena,'],
    'hyphen staying' => ['Lena Schulz', 'Anna-Lena Meier', 'Frau Schulz kommt.', 'Hallo Anna-Lena,'],
    'longer surname staying' => ['Lena Meier', 'Lena Meier-Schulz', 'weg@example.test', 'Guten Tag Lena Meier-Schulz,'],
    'umlauts' => ['Jürgen Öztürk', 'Tom Meier', 'hallo jürgen öztürk', 'Hallo Jürgens,'],
    'umlauts upper' => ['Jürgen Öztürk', 'Tom Meier', 'HERR ÖZTÜRK', 'Hallo Tom,'],
]);

it('counts every word of a name on its own', function (string $leaving, string $staying, string $text, bool $stays) {
    [$case, $gone, $kept] = erasedCouple($leaving, $staying);
    $draft = openDraft($case, [$kept], 'Termin', $text);

    app(EraseContactDsgvo::class)($gone);

    expect(survives($draft))->toBe($stays);
})->with([
    'middle name' => ['Lena Maria Meier', 'Tom Meier', 'Maria kommt mit.', false],
    'middle name shared' => ['Lena Maria Meier', 'Maria Schulz', 'Maria kommt mit.', true],
    'particle' => ['Lena von Meier', 'Tom Kowalski', 'Die Bilder von gestern sind da.', true],
    'particle capitalized' => ['Lena Von Meier', 'Tom Kowalski', 'Die Bilder von gestern sind da.', true],
    'surname nobody else carries' => ['Lena Maria Meier', 'Tom Kowalski', 'Frau Meier kommt.', false],
]);

it('does not count a conjunction in a name', function (string $text, bool $stays) {
    [$case, $gone, $kept] = erasedCouple('Anna und Tom Berg', 'Lena Kowalski');
    $draft = openDraft($case, [$kept], 'Termin', $text);

    app(EraseContactDsgvo::class)($gone);

    expect(survives($draft))->toBe($stays);
})->with([
    'only und' => ['Hallo Lena, Bilder und Rechnung kommen morgen.', true],
    'first name' => ['Hallo Lena, Anna kommt mit.', false],
]);

it('logs which draft went, without its content', function (RetentionPolicyData $policy) {
    [$case, $lena, $tom] = erasedCouple();
    $draft = openDraft($case, [$lena], 'Geheimer Betreff', 'Hallo Lena, geheimer Text.');
    $run = $draft->run;
    $before = $run->only(['status', 'current_node_id']);

    $this->travelTo(now()->startOfMinute());
    app(EraseContactDsgvo::class)($lena, policy: $policy);

    $log = $run->logs()->sole();
    expect($log->node_id)->toBe('a1')
        ->and($log->result)->toBe(WorkflowStepResult::Skipped)
        ->and($log->occurred_at->equalTo(now()))->toBeTrue()
        ->and($log->reason_code)->toBe('contact_erased')
        ->and($log->reason_text)->toStartWith('Mit Kontakt gelöscht · Entwurf vom ')
        ->and($log->channel)->toBeNull()
        ->and($log->effect_key)->toBeNull()
        ->and(json_encode($log->getAttributes()))->not->toMatch('/Lena|Meier|example|Geheim|geheim/')
        ->and($run->fresh()->only(['status', 'current_node_id']))->toBe($before);

    $this->actingAs(staffMember(StaffRole::Admin))->get("/auftraege/{$case->public_id}/automationen")
        ->assertInertia(fn (Assert $page) => $page
            ->where('entries.0.workflow', 'Nachfassen')
            ->where('entries.0.result', 'skipped')
            ->where('entries.0.reason', $log->reason_text)
            ->where('entries.0.step', null));
})->with([
    'everything' => fn () => RetentionPolicyData::everything(),
    'case stays' => fn () => new RetentionPolicyData(name: true, text: false, messages: false, offers: false, galleries: false, order: false),
]);

it('tells deleted drafts apart by step and draft time when the workflow name is withheld', function () {
    [$case, $lena] = erasedCouple();
    StudioSettings::current()->update(['timezone' => 'Europe/Berlin']);
    $this->travelTo('2026-12-12 09:00:00 UTC');
    $first = openDraft($case, [$lena], 'Lena, euer Termin', 'bis bald.', nodes: [
        ['id' => 'a1', 'type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Terminfrage']],
        ['id' => 'a2', 'type' => 'action', 'params' => ['kind' => 'message', 'channel' => 'mail', 'subject' => 'Erinnerung']],
    ]);
    $first->run->definition->update(['name' => 'Nachfassen Lena']);
    $this->travelTo('2026-12-14 15:30:00 UTC');
    $first->replicate(['public_id'])->fill(['node_id' => 'a2', 'effect_key' => 'second'])->save();
    $this->travelTo('2026-12-20 10:00:00 UTC');

    app(EraseContactDsgvo::class)($lena);

    expect($first->run->logs()->pluck('reason_code')->all())->toBe(['contact_erased_unnamed', 'contact_erased_unnamed']);
    $this->actingAs(staffMember(StaffRole::Admin))->get("/auftraege/{$case->public_id}/automationen")
        ->assertInertia(fn (Assert $page) => $page
            ->where('entries', fn ($entries) => collect($entries)
                ->map(fn ($entry) => [$entry['workflow'], $entry['step'], $entry['reason']])
                ->sortBy(1)->values()->all() === [
                    [null, 'Erinnerung', 'Mit Kontakt gelöscht · Entwurf vom 14.12.2026, 16:30'],
                    [null, 'Terminfrage', 'Mit Kontakt gelöscht · Entwurf vom 12.12.2026, 10:00'],
                ]));
});

it('judges a draft written before the update by its recipients and text alone', function () {
    [$case, $lena, $tom] = erasedCouple();
    $old = openDraft($case, [$tom], 'Euer Termin', "Hallo Tom,\n\nschön, dass du mit Lena dabei bist.\n\nViele Grüße");
    $joint = openDraft($case, [$lena, $tom], 'Euer Termin', "Hallo Lena und Tom,\n\nbis bald.\n\nViele Grüße");
    $his = openDraft($case, [$tom], 'Euer Termin', "Hallo Tom,\n\nbis bald.\n\nViele Grüße");

    app(EraseContactDsgvo::class)($lena);

    expect([survives($old), survives($joint), survives($his)])->toBe([false, false, true]);
});

it('deletes a draft to the partner whose project title names the erased contact', function () {
    [$case, $lena, $tom] = erasedCouple(title: 'Hochzeit Lena & Tom');
    [$body] = app(WorkflowPlaceholders::class)->fill('euer Projekt {Projekt} steht.', $case, $tom);
    $draft = greetedDraft($case, [$tom], $body);

    app(EraseContactDsgvo::class)($lena);

    expect(survives($draft))->toBeFalse();
});

it('keeps a draft to a namesake by first name on the same project', function () {
    StudioSettings::current()->update(['client_register' => 'informal']);
    [$case, $lena, $namesake] = erasedCouple(staying: 'Lena Kowalski');
    $draft = greetedDraft($case, [$namesake]);

    app(EraseContactDsgvo::class)($lena);

    expect(survives($draft))->toBeTrue()->and($draft->body)->toStartWith('Hallo Lena,');
});

it('writes no entry when the project goes with its only contact', function () {
    $lena = Contact::factory()->create(['name' => 'Lena Meier']);
    $case = ClientCase::factory()->create(['name' => 'Portrait']);
    $case->attachContact($lena, CaseContactRole::Primary);
    PaymentPlan::factory()->for(markBooked($case), 'case')->create(['total' => 100000]);
    $draft = openDraft($case, [$lena], 'Rate', 'bis bald.');

    app(EraseContactDsgvo::class)($lena);

    expect(survives($draft))->toBeFalse()->and(WorkflowRunLog::query()->count())->toBe(0);
});

it('keeps a draft greeting a remaining contact who shares a word of the erased name', function (string $text) {
    [$case, $lena, $maria] = erasedCouple(staying: 'Maria Kowalski');
    $draft = openDraft($case, [$maria], 'Termin', $text);

    app(EraseContactDsgvo::class)($lena);

    expect(survives($draft))->toBeTrue();
})->with([
    'the shared word' => 'Hallo Maria,',
    'a longer word' => 'Hallo Marianne,',
]);

it('matches a word of the erased name only as a whole word', function () {
    [$case, $lena, $tom] = erasedCouple();
    $draft = openDraft($case, [$tom], 'Termin', 'Hallo Tom, Marianne kommt mit.');

    app(EraseContactDsgvo::class)($lena);

    expect(survives($draft))->toBeTrue();
});

<?php

use App\Automation\Actions\Workflow\MessageAction;
use App\Automation\Enums\WorkflowMode;
use App\Automation\Enums\WorkflowRunStatus;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Enums\WorkflowVersionStatus;
use App\Automation\Models\WorkflowDefinition;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use App\Payments\Models\PaymentPlan;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Privacy\Data\RetentionPolicyData;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function openDraft(ClientCase $case, array $contacts, string $subject, string $body, string $status = 'open'): WorkflowDraft
{
    $definition = WorkflowDefinition::create(['key' => fake()->unique()->slug(2), 'name' => 'Nachfassen', 'mode' => WorkflowMode::Draft]);
    $version = $definition->versions()->create([
        'version' => 1,
        'status' => WorkflowVersionStatus::Published,
        'published_at' => now(),
        'graph' => ['schema_version' => 1, 'nodes' => [['id' => 'end', 'type' => 'end', 'params' => []]]],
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

function erasedCouple(string $leaving = 'Lena Maria Meier', string $staying = 'Tom Meier', string $title = 'Hochzeit'): array
{
    $gone = Contact::factory()->create(['name' => $leaving, 'email' => 'weg@example.test']);
    $kept = Contact::factory()->create(['name' => $staying, 'email' => 'bleibt@example.test']);
    $case = ClientCase::factory()->create(['name' => $title]);
    $case->attachContact($gone, CaseContactRole::Primary);
    $case->attachContact($kept, CaseContactRole::Partner);

    return [$case, $gone, $kept];
}

function greetedDraft(ClientCase $case, array $recipients, string $text = 'bis bald.'): WorkflowDraft
{
    return openDraft($case, $recipients, 'Termin', MessageAction::greeting(collect($recipients))."\n\n".$text);
}

function survives(WorkflowDraft $draft): bool
{
    return WorkflowDraft::query()->whereKey($draft->id)->exists();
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
        ->and(survives($partnerOnly))->toBeTrue()
        ->and(survives($otherCase))->toBeTrue()
        ->and(survives($decided))->toBeTrue();
});

it('separates a partner of the same surname from the erased contact', function (string $register) {
    StudioSettings::current()->update(['client_register' => $register]);
    [$case, $lena, $tom] = erasedCouple();

    $gone = [
        'to her' => greetedDraft($case, [$lena]),
        'to both' => greetedDraft($case, [$lena, $tom]),
        'by first name' => greetedDraft($case, [$tom], 'Die Galerie „Lena & Tom“ ist online.'),
        'middle and last' => greetedDraft($case, [$tom], 'Hallo Maria Meier.'),
    ];
    $kept = [
        'to him' => greetedDraft($case, [$tom]),
        'shared surname' => greetedDraft($case, [$tom], 'Grüße an Frau Meier.'),
    ];

    app(EraseContactDsgvo::class)($lena);

    expect(array_keys(array_filter($gone, 'survives')))->toBe([])
        ->and(array_keys(array_filter($kept, 'survives')))->toBe(array_keys($kept));
})->with(['du' => 'informal', 'sie' => 'formal']);

it('matches unique name parts as whole words without matching particles or conjunctions', function (string $leaving, string $staying, string $hit, string $spared) {
    [$case, $gone, $kept] = erasedCouple($leaving, $staying);
    $named = openDraft($case, [$kept], 'Termin', $hit);
    $other = openDraft($case, [$kept], 'Termin', $spared);

    app(EraseContactDsgvo::class)($gone);

    expect(survives($named))->toBeFalse()->and(survives($other))->toBeTrue();
})->with([
    'same first name' => ['Lena Meier', 'Lena Schmidt', 'Frau Meier kommt.', 'Hallo Lena,'],
    'hyphenated' => ['Anna-Lena Meier', 'Lena Schulz', 'Hallo Anna-Lena,', 'Hallo Lena,'],
    'hyphenated part' => ['Anna-Lena Meier', 'Tom Kowalski', 'Hallo Anna,', 'Hallo Annabelle,'],
    'umlauts case-insensitive' => ['Jürgen Öztürk', 'Tom Meier', 'HERR ÖZTÜRK', 'Hallo Jürgenfeld,'],
    'genitive suffix' => ['Jürgen Öztürk', 'Tom Meier', 'Jürgens Hochzeit', 'Hallo Jürg,'],
    'genitive apostrophe' => ['Lena Meier', 'Tom Kowalski', "Lena's Hochzeit", 'Hallo Tom,'],
    'genitive spared when partner carries +s' => ['Jürgen Öztürk', 'Tom Jürgens', 'Hallo Jürgen,', 'Hallo Jürgens,'],
    'particle ignored' => ['Lena von Meier', 'Tom Kowalski', 'Frau Meier kommt.', 'Die Bilder von gestern sind da.'],
    'conjunction ignored' => ['Anna und Tom Berg', 'Lena Kowalski', 'Anna kommt mit.', 'Bilder und Rechnung kommen morgen.'],
]);

it('logs draft deletion without leaking PII or draft content', function (RetentionPolicyData $policy) {
    [$case, $lena] = erasedCouple();
    $draft = openDraft($case, [$lena], 'Geheimer Betreff', 'Hallo Lena, geheimer Text.');
    $run = $draft->run;

    app(EraseContactDsgvo::class)($lena, policy: $policy);

    $log = $run->logs()->sole();
    expect($log->result)->toBe(WorkflowStepResult::Skipped)
        ->and($log->reason_code)->toBe('contact_erased')
        ->and(json_encode($log->getAttributes()))->not->toMatch('/Lena|Meier|example|Geheim|geheim/');
})->with([
    'everything' => fn () => RetentionPolicyData::everything(),
    'case stays' => fn () => new RetentionPolicyData(name: true, text: false, messages: false, offers: false, galleries: false, order: false),
]);

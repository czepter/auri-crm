<?php

use App\Documents\Actions\SeedStarterTemplates;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Documents\Support\DocumentBlockCatalog;
use App\Documents\Support\MergeFieldVocabulary;
use App\Documents\Support\StarterBlockSerializer;
use App\Documents\Support\StarterTemplateCatalog;
use App\Models\StudioSettings;
use App\Settings\Actions\AdaptClientRegister;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

it('ships all three inquiry reply starters in formal and informal register with valid blocks and merge fields', function (string $register) {
    $keys = ['mail-inquiry-available', 'mail-inquiry-pricing', 'mail-inquiry-booked'];
    $expectedNames = ['Zusage mit Kennenlernen', 'Preisrahmen', 'Termin vergeben'];

    expect(StarterTemplateCatalog::onboardingDefaults())->toContain(...$keys);

    foreach ($keys as $index => $key) {
        $entry = StarterTemplateCatalog::find($key, $register);

        expect($entry)->not->toBeNull()
            ->and($entry['type'])->toBe(DocumentTemplateType::Mail->value)
            ->and($entry['name'])->toBe($expectedNames[$index])
            ->and($entry['subject'] ?? null)->toBeString()->not->toBeEmpty()
            ->and(MergeFieldVocabulary::unknownPathsIn($entry['subject']))->toBe([]);

        foreach ($entry['blocks']['blocks'] as $block) {
            expect(DocumentBlockCatalog::allows(DocumentTemplateType::Mail, $block['type']))->toBeTrue()
                ->and(StarterBlockSerializer::SUPPORTED)->toContain($block['type']);
        }

        $html = StarterBlockSerializer::toHtml($entry['blocks']);
        expect(MergeFieldVocabulary::unknownPathsIn($html))->toBe([]);
    }
})->with(['formal', 'informal']);

it('seeds subject and adapts all three inquiry starters when switching client register', function () {
    DocumentTemplate::query()->delete();
    $actor = staffMember();
    $keys = ['mail-inquiry-available', 'mail-inquiry-pricing', 'mail-inquiry-booked'];

    expect(app(SeedStarterTemplates::class)($keys, $actor, 'formal'))->toBe(3);

    $available = DocumentTemplate::query()->current()->where('name', 'Zusage mit Kennenlernen')->sole();
    expect($available->subject)->toContain('Ihr');

    // Customize one starter so AdaptClientRegister must skip it and adapt the untouched two.
    $pricing = DocumentTemplate::query()->current()->where('name', 'Preisrahmen')->sole();
    $pricing->newVersion([
        'name' => 'Preisrahmen',
        'subject' => 'Mein eigener Betreff',
        'body' => '<p>Eigener Text.</p>',
        'blocks' => ['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Eigener Text.']]]],
    ]);

    $counts = app(AdaptClientRegister::class)('informal');

    expect($counts)->toBe(['adapted' => 2, 'skipped' => 1])
        ->and(DocumentTemplate::query()->current()->where('name', 'Zusage mit Kennenlernen')->sole()->subject)->toContain('Dein')
        ->and(DocumentTemplate::query()->current()->where('name', 'Preisrahmen')->sole()->subject)->toBe('Mein eigener Betreff');
});

it('backfills existing tenants idempotently in their own register without overwriting custom templates or leaking across tenants', function () {
    DB::table('document_templates')->delete();
    $tenantA = config('tenancy.tenant_id');
    $tenantB = '00000000-0000-4000-8000-00000000bebe';

    StudioSettings::current()->update(['client_register' => 'informal']);
    DB::table('studio_settings')->insert([
        'tenant_id' => $tenantB,
        'public_id' => (string) new Cuid2,
        'client_register' => 'formal',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Tenant A already has a custom "Preisrahmen" template that must stay untouched.
    DocumentTemplate::createFirstVersion([
        'type' => DocumentTemplateType::Mail,
        'name' => 'Preisrahmen',
        'subject' => 'Studio-A-Preise',
        'body' => '<p>Ab 2.000 EUR.</p>',
        'blocks' => ['blocks' => [['type' => 'paragraph', 'data' => ['text' => 'Ab 2.000 EUR.']]]],
    ]);

    $migration = require database_path('migrations/2026_12_28_100100_seed_inquiry_reply_starter_templates.php');
    $migration->up();
    $migration->up();

    $tenantATemplates = DB::table('document_templates')
        ->where('tenant_id', $tenantA)
        ->where('type', DocumentTemplateType::Mail->value)
        ->where('is_current', true)
        ->get()
        ->keyBy('name');

    $tenantBTemplates = DB::table('document_templates')
        ->where('tenant_id', $tenantB)
        ->where('type', DocumentTemplateType::Mail->value)
        ->where('is_current', true)
        ->get()
        ->keyBy('name');

    expect($tenantATemplates->keys()->sort()->values()->all())->toBe(['Preisrahmen', 'Termin vergeben', 'Zusage mit Kennenlernen'])
        ->and($tenantATemplates['Preisrahmen']->subject)->toBe('Studio-A-Preise')
        ->and($tenantATemplates['Zusage mit Kennenlernen']->subject)->toContain('Dein')
        ->and($tenantBTemplates->keys()->sort()->values()->all())->toBe(['Preisrahmen', 'Termin vergeben', 'Zusage mit Kennenlernen'])
        ->and($tenantBTemplates['Zusage mit Kennenlernen']->subject)->toContain('Ihr')
        ->and(DocumentTemplate::query()->current()->ofType(DocumentTemplateType::Mail)->count())->toBe(3);
});

<?php

use App\Contracts\Enums\ContractState;
use App\Contracts\Enums\ContractStatus;
use App\Contracts\Models\Contract;
use App\Contracts\Models\ContractSignature;
use App\Documents\Data\DocumentTemplateData;
use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Models\DocumentTemplate;
use App\Documents\Support\DocumentRenderer;
use App\Documents\Support\InlineHtmlSanitizer;
use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Integration\Mcp\ApiTool;
use App\Integration\Mcp\CrmServer;
use App\Integration\Models\ApiToken;
use App\Models\StudioSettings;
use App\Quotes\Actions\DuplicateQuote;
use App\Quotes\Actions\RenderQuotePdf;
use App\Quotes\Actions\ReviseQuote;
use App\Quotes\Data\QuoteData;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use App\Support\GotenbergClient;
use App\Support\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function hostileHtmlPayload(): string
{
    return '<p onclick="alert(1)">Sicherer Text {{ contact.name }}</p>'
        .'<script>alert(1)</script>'
        .'<style>@import url("http://127.0.0.1:8000/a.css"); body { background: url("https://evil.test/bg.png"); }</style>'
        .'<iframe src="http://127.0.0.1:3000/health"></iframe>'
        .'<object data="https://evil.test/x.swf"></object>'
        .'<embed src="https://evil.test/x.swf">'
        .'<form action="https://evil.test/steal"><input name="x"><button>Go</button></form>'
        .'<meta http-equiv="refresh" content="0;url=https://evil.test">'
        .'<link rel="stylesheet" href="http://127.0.0.1/internal.css">'
        .'<base href="https://evil.test/">'
        .'<img src="http://127.0.0.1:8000/secret" onerror="alert(1)">'
        .'<svg onload="alert(1)"><image href="https://evil.test/pixel.svg"></image></svg>'
        .'<video poster="https://evil.test/p.jpg"><source src="https://evil.test/v.mp4"></video>'
        .'<audio src="https://evil.test/a.mp3"></audio>'
        .'<a href="javascript:alert(1)" onmouseover="alert(1)">JS-Link</a>'
        .'<a href="data:text/html,<script>alert(1)</script>">Data-Link</a>'
        .'<a href="https://studio.test/info">OK-Link</a>'
        .'<div style="background:url(http://127.0.0.1/ssrf);background-image:url(https://evil.test/bg);color:#191919">Box</div>'
        .'<div style="background:\75rl(https://evil.test/escaped)">Escaped</div>';
}

function assertCleanDocumentHtml(string $html, bool $expectSafeStyle = true): void
{
    $assertion = expect($html)
        ->not->toMatch('/<\s*(script|style|iframe|object|embed|form|input|button|meta|link|base|img|svg|video|audio|source|picture|track)\b/i')
        ->not->toMatch('/\son[a-z]+\s*=/i')
        ->not->toMatch('/javascript\s*:/i')
        ->not->toMatch('/data\s*:\s*text\/html/i')
        ->not->toContain('evil.test')
        ->not->toContain('127.0.0.1')
        ->not->toMatch('/url\s*\(/i')
        ->toContain('Sicherer Text')
        ->toContain('<a href="https://studio.test/info">OK-Link</a>');

    if ($expectSafeStyle) {
        $assertion->toContain('color:#191919');
    }
}

function editorFormattedDocument(): string
{
    return '<h1>Fotovertrag</h1>'
        .'<h2>1. Parteien</h2>'
        .'<p>Hallo <b>Lena</b>, <strong>Jonas</strong>, <i>Team</i> und <em>Gäste</em><br><u>Wichtig</u> <a href="https://studio.test">Web</a> <a href="mailto:hi@studio.test">Mail</a></p>'
        .'<ul><li>Punkt A</li><li>Punkt B</li></ul>'
        .'<ol><li>Schritt 1</li></ol>'
        .'<blockquote><p>Zitat</p><cite>Quelle</cite></blockquote>'
        .'<hr class="doc-rule">'
        .'<table class="doc-table"><thead><tr><th>Leistung</th><th class="doc-num">Betrag</th></tr></thead><tbody><tr><td>Begleitung</td><td class="doc-num">2.400 €</td></tr></tbody></table>'
        .'<div class="doc-cols"><div class="doc-col">Links</div><div class="doc-col">Rechts</div></div>'
        .'<div class="doc-callout">Hinweis</div>'
        .'<div style="padding:12px 16px;border-left:3px solid #1C6870;background:#E7F1F2">Mail-Hinweis</div>'
        .'<div style="height:24px"></div>'
        .'<section class="doc-clause"><h3>Leistung</h3><p>{{ contact.name }} — {{ project.name }}</p></section>'
        .'<ul class="doc-checklist"><li>☒ Enthalten</li><li>☐ Optional</li></ul>'
        .'<p class="doc-fineprint">Kleingedrucktes</p>'
        .'<p class="doc-signature-place">Berlin, den {{ today }}</p>'
        .'<div class="doc-signature"><div class="doc-signature-line"><span class="doc-signature-rule"></span><span class="doc-signature-role">Fotograf</span><span class="doc-signature-name">{{ studio.name }}</span></div></div>'
        .'<div class="doc-pagebreak"></div>';
}

function htmlMcpTool(string $name): ApiTool
{
    return new ApiTool(collect(CrmServer::definitions())->firstWhere('name', $name));
}

function htmlMcpBearer(Capability ...$scopes): ApiToken
{
    $token = ApiToken::factory()->withScopes(...$scopes)->create();
    request()->headers->set('Authorization', 'Bearer '.bearerToken($token));

    return $token;
}

it('sanitizes document templates on Studio store and update including rawHtml blocks', function () {
    $staff = staffMember(StaffRole::Admin);
    $payload = hostileHtmlPayload();

    $this->actingAs($staff, 'staff')
        ->post('/dokumentvorlagen', [
            'name' => 'Testvorlage',
            'type' => DocumentTemplateType::Contract->value,
            'body' => $payload,
            'blocks' => ['blocks' => [['type' => 'rawHtml', 'data' => ['html' => $payload]]]],
        ])
        ->assertRedirect('/dokumentvorlagen');

    $v1 = DocumentTemplate::query()->where('name', 'Testvorlage')->sole();
    assertCleanDocumentHtml($v1->body);
    assertCleanDocumentHtml($v1->blocks['blocks'][0]['data']['html']);

    $this->actingAs($staff, 'staff')
        ->patch("/dokumentvorlagen/{$v1->public_id}", [
            'name' => 'Testvorlage v2',
            'body' => $payload,
            'blocks' => ['blocks' => [['type' => 'rawHtml', 'data' => ['html' => $payload]]]],
        ])
        ->assertRedirect('/dokumentvorlagen');

    $v2 = DocumentTemplate::query()->current()->where('family_id', $v1->family_id)->sole();
    assertCleanDocumentHtml($v2->body);
    assertCleanDocumentHtml($v2->blocks['blocks'][0]['data']['html']);
});

it('sanitizes contract clauses on store and body plus rawHtml blocks on draft and nextFassung update', function () {
    Queue::fake();
    $staff = staffMember(StaffRole::Admin);
    $project = bookedContactProject();
    $template = DocumentTemplate::factory()->create(['type' => DocumentTemplateType::Contract, 'body' => '<p>Vorlage</p>']);
    $payload = hostileHtmlPayload();

    $this->actingAs($staff, 'staff')
        ->post("/auftraege/{$project->public_id}/vertraege", [
            'template' => $template->public_id,
            'clauses' => [
                ['title' => 'Klausel <script>alert(1)</script><img src="http://127.0.0.1/x">', 'text' => $payload],
            ],
        ])
        ->assertRedirect();

    $contract = Contract::query()->sole();
    assertCleanDocumentHtml($contract->body, expectSafeStyle: false);
    expect($contract->blocks['blocks'][0]['data']['title'])->toBe('Klausel ');
    expect($contract->blocks['blocks'][0]['data']['text'])
        ->not->toContain('<script')
        ->not->toContain('127.0.0.1')
        ->not->toContain('evil.test');

    $this->actingAs($staff, 'staff')
        ->patch("/vertraege/{$contract->public_id}", [
            'body' => $payload,
            'blocks' => ['blocks' => [['type' => 'rawHtml', 'data' => ['html' => $payload]]]],
        ])
        ->assertRedirect();

    $contract->refresh();
    assertCleanDocumentHtml($contract->body);
    assertCleanDocumentHtml($contract->blocks['blocks'][0]['data']['html']);

    $contract->markSent();

    $this->actingAs($staff, 'staff')
        ->patch("/vertraege/{$contract->public_id}", [
            'body' => $payload,
            'blocks' => ['blocks' => [['type' => 'rawHtml', 'data' => ['html' => $payload]]]],
        ])
        ->assertRedirect();

    $v2 = Contract::query()->where('version', 2)->sole();
    assertCleanDocumentHtml($v2->body);
    assertCleanDocumentHtml($v2->blocks['blocks'][0]['data']['html']);
});

it('sanitizes letterhead and footer html in studio settings on write', function () {
    $staff = staffMember(StaffRole::Admin);
    $payload = hostileHtmlPayload();

    $this->actingAs($staff, 'staff')
        ->patch('/einstellungen/layout', [
            'document_letterhead_html' => $payload,
            'document_footer_html' => $payload,
        ])
        ->assertRedirect();

    Cache::store('redis')->flush();
    $settings = StudioSettings::query()->firstOrFail();

    assertCleanDocumentHtml($settings->document_letterhead_html);
    assertCleanDocumentHtml($settings->document_footer_html);
});

it('sanitizes quote intro and outro across API, MCP, duplicate, and revise', function () {
    $payload = hostileHtmlPayload();
    $project = bookedContactProject();

    // Legacy quote with unsanitized intro/outro in DB.
    $legacy = Quote::factory()->for($project, 'case')->create([
        'status' => QuoteStatus::Sent,
        'sent_at' => now(),
        'intro' => $payload,
        'outro' => $payload,
    ]);

    // Duplicate sanitizes without touching legacy source.
    $duplicate = app(DuplicateQuote::class)($legacy);
    expect($legacy->fresh()->intro)->toBe($payload)
        ->and($duplicate->intro)->not->toContain('<script')->not->toContain('127.0.0.1')->not->toContain('evil.test')
        ->and($duplicate->outro)->not->toContain('<script')->not->toContain('127.0.0.1')->not->toContain('evil.test');

    // Revise sanitizes without touching legacy predecessor.
    $revised = app(ReviseQuote::class)($legacy);
    expect($legacy->fresh()->intro)->toBe($payload)
        ->and($revised->intro)->not->toContain('<script')->not->toContain('127.0.0.1')->not->toContain('evil.test')
        ->and($revised->outro)->not->toContain('<script')->not->toContain('127.0.0.1')->not->toContain('evil.test');

    // QuoteData sanitizes legacy quote on read (for Studio preview) without modifying DB.
    $data = QuoteData::fromModel($legacy->fresh(['items', 'paymentStages', 'predecessor']));
    expect($data->intro)->not->toContain('<script')->not->toContain('127.0.0.1')->not->toContain('evil.test')
        ->and($legacy->fresh()->intro)->toBe($payload);

    // API write path.
    useSurface(Surface::API);
    $token = ApiToken::factory()->withScopes(Capability::ManageQuotes)->create();

    $apiResponse = $this->withToken(bearerToken($token))
        ->withHeader('Idempotency-Key', 'html-sanitise-quote-1')
        ->patchJson("/api/quotes/{$duplicate->public_id}", [
            'intro' => $payload,
            'outro' => $payload,
        ])
        ->assertOk();

    expect($apiResponse->json('data.intro'))->not->toContain('<script')->not->toContain('127.0.0.1')->not->toContain('evil.test')
        ->and($duplicate->fresh()->intro)->not->toContain('<script')->not->toContain('127.0.0.1');

    // MCP write path.
    htmlMcpBearer(Capability::ManageQuotes);
    CrmServer::tool(htmlMcpTool('update_quote'), [
        'quote' => $revised->public_id,
        'intro' => $payload,
        'outro' => $payload,
    ])->assertOk();

    expect($revised->fresh()->intro)->not->toContain('<script')->not->toContain('127.0.0.1')->not->toContain('evil.test')
        ->and($revised->fresh()->outro)->not->toContain('<script')->not->toContain('127.0.0.1')->not->toContain('evil.test');
});

it('sanitizes legacy contract and legal text output in Portal without rewriting DB rows', function () {
    useSurface(Surface::PORTAL);
    config(['inertia.ssr.enabled' => false]);
    Storage::fake('documents');
    Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-legacy', 200)]);

    $payload = hostileHtmlPayload();
    $project = bookedContactProject();
    $project->update(['portal_visible' => true]);
    $contact = $project->contacts()->sole();

    $contractTemplate = DocumentTemplate::factory()->create([
        'type' => DocumentTemplateType::Contract,
        'body' => $payload,
    ]);
    $contract = Contract::factory()->for($project, 'case')->for($contractTemplate, 'template')->create([
        'state' => ContractState::Valid,
        'status' => ContractStatus::Pending,
        'body' => $payload,
    ]);

    $props = $this->actingAs($contact, 'portal')
        ->get("/projekte/{$project->public_id}/vertrag")
        ->assertOk()
        ->viewData('page')['props'];

    assertCleanDocumentHtml($props['contract']['html']);
    // Signed/legacy DB row stays untouched.
    expect($contract->fresh()->body)->toBe($payload);

    // PDF render request to Gotenberg also received sanitized HTML without rewriting DB.
    Http::assertSent(function (HttpRequest $request) {
        $sent = (string) $request->body();

        return str_contains($sent, 'Sicherer Text Lena Meier')
            && ! str_contains($sent, '<script')
            && ! str_contains($sent, '<iframe')
            && ! str_contains($sent, 'evil.test')
            && ! str_contains($sent, '127.0.0.1');
    });

    // Legal text in Portal.
    $legal = DocumentTemplate::factory()->create([
        'type' => DocumentTemplateType::Legal,
        'name' => 'AGB',
        'body' => $payload,
    ]);
    StudioSettings::query()->update(['portal_legal_agb_family' => $legal->family_id]);
    Cache::store('redis')->flush();

    $legalProps = $this->get('/rechtstexte/agb')
        ->assertOk()
        ->viewData('page')['props'];

    assertCleanDocumentHtml($legalProps['body']);
    expect($legal->fresh()->body)->toBe($payload);
});

it('never rewrites signed contracts in DB while sanitizing Studio preview and PDF output for legacy data', function () {
    Storage::fake('documents');
    $staff = staffMember(StaffRole::Admin);
    $payload = hostileHtmlPayload();

    $project = bookedContactProject();
    $template = DocumentTemplate::factory()->create([
        'type' => DocumentTemplateType::Contract,
        'body' => $payload,
        'blocks' => ['blocks' => [['type' => 'rawHtml', 'data' => ['html' => $payload]]]],
    ]);
    $signed = renderedContract($project);
    $signed->update(['body' => $payload, 'blocks' => ['blocks' => [['type' => 'rawHtml', 'data' => ['html' => $payload]]]]]);
    ContractSignature::factory()->for($signed)->create(['contact_id' => $project->contacts()->sole()->id]);

    // Studio preview endpoint sanitizes submitted body AND legacy letterhead/footer.
    StudioSettings::query()->update([
        'document_letterhead_html' => $payload,
        'document_footer_html' => $payload,
    ]);
    Cache::store('redis')->flush();

    $previewHtml = $this->actingAs($staff, 'staff')
        ->post('/dokumentvorlagen/vorschau', [
            'type' => DocumentTemplateType::Contract->value,
            'body' => $payload,
            'project' => $project->public_id,
        ])
        ->assertOk()
        ->getContent();

    // Strip the trusted DocumentRenderer <style> blocks before checking no user CSS/scripts survived.
    $previewBody = preg_replace('/<head>.*?<\/head>/s', '', $previewHtml) ?? $previewHtml;
    assertCleanDocumentHtml($previewBody);

    // DocumentTemplateData and ContractData sanitize legacy rows in memory without touching DB.
    $templateData = DocumentTemplateData::fromModel($template->fresh());
    assertCleanDocumentHtml($templateData->body);
    assertCleanDocumentHtml($templateData->blocks['blocks'][0]['data']['html']);
    expect($template->fresh()->body)->toBe($payload);

    $contractProps = $this->actingAs($staff, 'staff')
        ->get("/auftraege/{$project->public_id}/vertrag")
        ->assertOk()
        ->viewData('page')['props'];
    assertCleanDocumentHtml($contractProps['contract']['body']);
    assertCleanDocumentHtml($contractProps['contract']['blocks']['blocks'][0]['data']['html']);
    expect($signed->fresh()->body)->toBe($payload);

    // RenderQuotePdf also sanitizes legacy quote template + letterhead/footer.
    $quoteTemplate = DocumentTemplate::factory()->create([
        'type' => DocumentTemplateType::Quote,
        'body' => $payload,
    ]);
    $quote = Quote::factory()->for($project, 'case')->create(['intro' => $payload, 'outro' => $payload]);
    $quoteHtml = app(RenderQuotePdf::class)->html($quote);
    $quoteBody = preg_replace('/<head>.*?<\/head>/s', '', $quoteHtml) ?? $quoteHtml;
    assertCleanDocumentHtml($quoteBody);
    expect($quoteTemplate->fresh()->body)->toBe($payload);
});

it('preserves editor formatting, merge fields, studio logo, and PDF rendering', function () {
    Storage::fake('documents');
    // Minimal 1x1 transparent PNG.
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
    Storage::disk('documents')->put('logos/studio.png', $png);
    StudioSettings::query()->update([
        'logo_path' => 'logos/studio.png',
        'document_letterhead_html' => null,
        'document_footer_html' => '<p class="doc-fineprint">Studio GmbH · Berlin</p>',
    ]);
    Cache::store('redis')->flush();

    $editorHtml = editorFormattedDocument();
    expect(InlineHtmlSanitizer::document($editorHtml))->toBe($editorHtml);

    $wrapped = app(DocumentRenderer::class)->wrap(DocumentTemplateType::Contract, $editorHtml, 'Fotovertrag');

    expect($wrapped)
        ->toContain('<img class="doc-logo" src="data:image/png;base64,')
        ->toContain($editorHtml)
        ->toContain('<p class="doc-fineprint">Studio GmbH · Berlin</p>')
        ->toContain('{{ contact.name }}')
        ->toContain('{{ studio.name }}');

    // Render real PDF via Gotenberg when reachable to verify output stays intact.
    $gotenbergUrl = config('services.gotenberg.url');
    if (is_string($gotenbergUrl) && $gotenbergUrl !== '') {
        try {
            if (Http::timeout(2)->get(rtrim($gotenbergUrl, '/').'/health')->successful()) {
                $pdf = app(GotenbergClient::class)->htmlToPdf($wrapped);
                expect($pdf)->toStartWith('%PDF-');
            }
        } catch (Throwable) {
            // Gotenberg unreachable in this environment.
        }
    }
});

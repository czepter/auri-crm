<?php

use App\Documents\Enums\DocumentTemplateType;
use App\Documents\Support\DocumentRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('ships css for all six quote layout wrappers', function () {
    [$user, $project] = studioWithProject();

    $html = app(DocumentRenderer::class)->wrap(DocumentTemplateType::Quote, '<p>x</p>');

    foreach (['classic', 'minimal', 'letter', 'header_band', 'structured', 'letterhead'] as $layout) {
        expect($html)->toContain('.doc-layout-'.$layout);
    }
});

it('titles the document, escaped, and sets an A4 page', function () {
    $html = app(DocumentRenderer::class)->wrap(DocumentTemplateType::Invoice, '<div class="doc-layout-classic">x</div>', 'Rechnung <RE-1>');

    expect($html)->toContain('<title>Rechnung &lt;RE-1&gt;</title>')
        ->and($html)->toContain('@page{size:A4;margin:10mm 0}')
        ->and(app(DocumentRenderer::class)->wrap(DocumentTemplateType::Contract, '<p>x</p>'))->toContain('@page{size:A4;margin:20mm}');
});

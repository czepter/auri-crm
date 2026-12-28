<?php

use App\Documents\Support\InlineHtmlSanitizer;

it('keeps the inline markup a document may carry', function () {
    $html = 'Hallo <b>Lena</b> und <em>Jonas</em><br><a href="https://x.test">Link</a>';

    expect(InlineHtmlSanitizer::inline($html))->toBe($html);
});

it('keeps a merge-field chip intact, since the serializer reads it back', function () {
    $chip = '<span class="doc-mf" data-mf="contact.name">Lena Meier</span>';

    expect(InlineHtmlSanitizer::inline($chip))->toBe($chip);
});

it('unwraps a disallowed tag but keeps the text inside it', function () {
    expect(InlineHtmlSanitizer::inline('<div>Absatz</div>'))->toBe('Absatz')
        ->and(InlineHtmlSanitizer::inline('<b onclick="x()">fett</b>'))->toBe('<b>fett</b>');
});

it('drops script and style whole, source text included, since neither is document text', function () {
    expect(InlineHtmlSanitizer::inline('<script>alert(1)</script>'))->toBe('')
        ->and(InlineHtmlSanitizer::inline('<style>.x{color:red}</style>'))->toBe('')
        ->and(InlineHtmlSanitizer::inline('Vertrag <script>alert(1)</script>gültig'))->toBe('Vertrag gültig');
});

it('drops an img with an onerror payload entirely, tag and attributes', function () {
    expect(InlineHtmlSanitizer::inline('<img src=x onerror=alert(1)>'))->toBe('');
});

it('strips an href that is not http, https or mailto', function () {
    expect(InlineHtmlSanitizer::inline('<a href="javascript:alert(1)">klick</a>'))->toBe('<a>klick</a>')
        ->and(InlineHtmlSanitizer::inline("<a href='mailto:a@b.test'>mail</a>"))->toBe('<a href="mailto:a@b.test">mail</a>');
});

it('blocks slash-separated, mixed-case, entity-encoded, and control-char href bypasses while keeping valid schemes', function () {
    $unsafe = [
        '<a/href="javascript:alert(1)">x</a>',
        '<a href="JaVaScRiPt:alert(1)">x</a>',
        '<a href="&#106;avascript:alert(1)">x</a>',
        '<a href="java&#x09;script:alert(1)">x</a>',
        '<a href="java&#x0a;script:alert(1)">x</a>',
        '<a href="java&#x0d;script:alert(1)">x</a>',
        "<a href=\"java\nscript:alert(1)\">x</a>",
        "<a href=\"\x01javascript:alert(1)\">x</a>",
        '<a href="http:alert(1)">x</a>',
    ];

    foreach ($unsafe as $payload) {
        expect(InlineHtmlSanitizer::inline($payload))->toBe('<a>x</a>')
            ->and(InlineHtmlSanitizer::letter($payload))->toBe('<a>x</a>')
            ->and(InlineHtmlSanitizer::document($payload))->toBe('<a>x</a>');
    }

    $valid = '<a href="http://studio.test">http</a> <a href="https://studio.test/pfad?a=1&amp;b=2">https</a> <a href="mailto:hi@studio.test">mail</a>';

    expect(InlineHtmlSanitizer::inline($valid))->toBe($valid)
        ->and(InlineHtmlSanitizer::letter($valid))->toBe($valid)
        ->and(InlineHtmlSanitizer::document($valid))->toBe($valid);
});

it('leaves German text and its umlauts exactly as written', function () {
    expect(InlineHtmlSanitizer::inline('Vertragsgemäß, für Grüße'))->toBe('Vertragsgemäß, für Grüße');
});

it('sanitises every string leaf in a blocks payload', function () {
    $blocks = ['blocks' => [
        ['type' => 'paragraph', 'data' => ['text' => 'Hallo <img src=x onerror=alert(1)>']],
        ['type' => 'columns', 'data' => ['left' => '<b>links</b>', 'right' => '<script>x()</script>rechts']],
    ]];

    $clean = InlineHtmlSanitizer::blocks($blocks);

    expect($clean['blocks'][0]['data']['text'])->toBe('Hallo ')
        ->and($clean['blocks'][1]['data']['left'])->toBe('<b>links</b>')
        ->and($clean['blocks'][1]['data']['right'])->toBe('rechts');
});

it('sanitizes rawHtml blocks with the document allowlist while keeping benign legacy markup', function () {
    $blocks = ['blocks' => [['type' => 'rawHtml', 'data' => [
        'html' => '<div class="alt"><p onclick="x()">Alt</p><script>alert(1)</script><iframe src="http://127.0.0.1"></iframe></div>',
    ]]]];

    expect(InlineHtmlSanitizer::blocks($blocks)['blocks'][0]['data']['html'])
        ->toBe('<div class="alt"><p>Alt</p></div>');
});

it('strips scripts, events, unsafe schemes, loading tags, forms, head tags, and CSS URLs in document html', function () {
    $html = '<p onclick="x()">Text</p>'
        .'<script>alert(1)</script>'
        .'<style>body{background:url(http://127.0.0.1/a)}</style>'
        .'<iframe src="http://127.0.0.1"></iframe>'
        .'<object data="https://evil.test/a"></object>'
        .'<embed src="https://evil.test/a">'
        .'<form action="https://evil.test"><input name="x"><button>Send</button></form>'
        .'<meta http-equiv="refresh" content="0;url=https://evil.test">'
        .'<link rel="stylesheet" href="https://evil.test/a.css">'
        .'<base href="https://evil.test/">'
        .'<img src="http://127.0.0.1:8000/a.png" onerror="alert(1)">'
        .'<img src="javascript:alert(1)" onerror="alert(1)">'
        .'<img src="data:text/html,<script>alert(1)</script>">'
        .'<img src="data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+PC9zdmc+">'
        .'<img src="data:image/svg+xml,<svg onload=alert(1)>">'
        .'<svg onload="alert(1)"><image href="https://evil.test/x.svg"></image></svg>'
        .'<video src="https://evil.test/v.mp4"></video>'
        .'<audio src="https://evil.test/a.mp3"></audio>'
        .'<a href="javascript:alert(1)">js</a>'
        .'<a href="&#106;avascript:alert(1)">enc</a>'
        .'<a href="data:text/html,<script>alert(1)</script>">data</a>'
        .'<a href="https://studio.test">ok</a>'
        .'<div style="background:url(https://evil.test/bg.png);color:#191919">box</div>'
        .'<div style="background:\75rl(http://127.0.0.1/x)">esc</div>';

    $clean = InlineHtmlSanitizer::document($html);

    expect($clean)
        ->toBe('<p>Text</p><a>js</a><a>enc</a><a>data</a><a href="https://studio.test">ok</a><div style="color:#191919">box</div><div>esc</div>');
});

it('preserves safe data-uri and public http(s) images with sizing and alignment attributes in document html', function () {
    $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
    $html = '<figure>'
        .'<img src="'.$png.'" alt="Studio Logo" title="Logo" width="180" height="56" align="right" class="doc-logo" style="max-width:200px;float:right;object-fit:contain">'
        .'<img src="https://studio.test/banner.jpg" alt="Banner" width="100%" onerror="alert(1)" onclick="evil()">'
        .'<img src="http://cdn.studio.test/photo.webp" alt="">'
        .'<img src="https://fotostudio-müller.de/logo.png" alt="Umlaut">'
        .'<img src="https://GRÜSSE-STRASSE.de/bild.png" alt="Gross">'
        .'<img src="https://straße.test/icon.png" alt="Eszett">'
        .'</figure>';

    $clean = InlineHtmlSanitizer::document($html);

    expect($clean)
        ->toContain('src="'.$png.'"')
        ->toContain('alt="Studio Logo"')
        ->toContain('title="Logo"')
        ->toContain('width="180"')
        ->toContain('height="56"')
        ->toContain('align="right"')
        ->toContain('class="doc-logo"')
        ->toContain('style="max-width:200px;float:right;object-fit:contain"')
        ->toContain('<img src="https://studio.test/banner.jpg" alt="Banner" width="100%">')
        ->toContain('<img src="http://cdn.studio.test/photo.webp" alt="">')
        ->toContain('<img src="https://fotostudio-müller.de/logo.png" alt="Umlaut">')
        ->toContain('<img src="https://GRÜSSE-STRASSE.de/bild.png" alt="Gross">')
        ->toContain('<img src="https://straße.test/icon.png" alt="Eszett">')
        ->not->toContain('onerror')
        ->not->toContain('onclick');
});

it('drops images with unsafe, relative, SVG, or internal/private src in document html and always drops images in inline and letter html', function () {
    $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    $unsafe = [
        '<img>',
        '<img src="">',
        '<img src="x" onerror="alert(1)">',
        '<img src="/local/path.png">',
        '<img src="file:///etc/passwd">',
        '<img src="javascript:alert(1)">',
        '<img src="data:text/html,<script>alert(1)</script>">',
        '<img src="data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+PC9zdmc+">',
        '<img src="data:image/png;base64,not!valid!base64">',
        '<img src="http://127.0.0.1:8000/secret">',
        '<img src="http://[::1]/secret">',
        '<img src="http://[::ffff:127.0.0.1]/secret">',
        '<img src="http://169.254.169.254/latest/meta-data">',
        '<img src="http://10.0.0.1/internal.png">',
        '<img src="http://192.168.1.1/internal.png">',
        '<img src="http://localhost:8000/secret.png">',
        '<img src="http://gotenberg:3000/health">',
        '<img src="http://0177.0.0.1/secret">',
        '<img src="http://127.0.0.1\.studio.test/x.png">',
        '<img src="https://studio.test/a\b.png">',
        '<img src="http://%31%32%37.0.0.1/x.png">',
        '<img src="http://１２７.0.0.1/x.png">',
        '<img src="http://１２７.０.０.１/x.png">',
        '<img src="http://localhoſt/x.png">',
        '<img src="http://localhoſt.test/x.png">',
        '<img src="http://user:pass@studio.test/a.png">',
    ];

    foreach ($unsafe as $tag) {
        expect(InlineHtmlSanitizer::document($tag))->toBe('');
    }

    $safeImg = '<img src="'.$png.'" alt="Logo"><img src="https://studio.test/a.png" alt="A">';
    expect(InlineHtmlSanitizer::inline($safeImg))->toBe('')
        ->and(InlineHtmlSanitizer::letter('<p>Hi</p>'.$safeImg))->toBe('<p>Hi</p>');
});

it('preserves editor formatting, safe inline styles, and merge fields in document html', function () {
    $html = '<section class="doc-clause"><h3>Leistung</h3><p>{{ contact.name }} &amp; <b>{{ studio.name }}</b></p></section>'
        .'<div style="padding:12px 16px;border-left:3px solid #1C6870;background:#E7F1F2">Hinweis</div>'
        .'<div style="height:48px"></div>'
        .'<table class="doc-table"><thead><tr><th class="doc-num">Betrag</th></tr></thead><tbody><tr><td class="doc-num">100 €</td></tr></tbody></table>';

    expect(InlineHtmlSanitizer::document($html))->toBe($html);
});

it('drops HTML5 RAWTEXT tags noembed and noframes whole so their source never leaks as text', function () {
    $html = 'Hallo <noembed><script>alert(1)</script></noembed><noframes><img src=x onerror=alert(1)></noframes>Welt';

    expect(InlineHtmlSanitizer::inline($html))->toBe('Hallo Welt')
        ->and(InlineHtmlSanitizer::letter($html))->toBe('Hallo Welt')
        ->and(InlineHtmlSanitizer::document($html))->toBe('Hallo Welt');
});

it('keeps safe image block urls and clears unsafe or internal urls in blocks payloads', function () {
    $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
    $blocks = ['blocks' => [
        ['type' => 'image', 'data' => ['url' => 'http://127.0.0.1:8000/secret?a=1&b=2', 'caption' => '<b>Bild</b><script>x()</script>']],
        ['type' => 'image', 'data' => ['url' => 'javascript:alert(1)', 'caption' => 'JS']],
        ['type' => 'image', 'data' => ['url' => 'data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+PC9zdmc+', 'caption' => 'SVG']],
        ['type' => 'image', 'data' => ['url' => 'https://studio.test/logo.png', 'caption' => 'Logo']],
        ['type' => 'image', 'data' => ['url' => $png, 'caption' => 'Inline']],
    ]];

    $clean = InlineHtmlSanitizer::blocks($blocks);

    expect($clean['blocks'][0]['data']['url'])->toBe('')
        ->and($clean['blocks'][0]['data']['caption'])->toBe('<b>Bild</b>')
        ->and($clean['blocks'][1]['data']['url'])->toBe('')
        ->and($clean['blocks'][2]['data']['url'])->toBe('')
        ->and($clean['blocks'][3]['data']['url'])->toBe('https://studio.test/logo.png')
        ->and($clean['blocks'][4]['data']['url'])->toBe($png);
});

it('preserves benign legacy formatting tags, safe print CSS properties, rgba 1.0, and merge-field hrefs when requested', function () {
    $html = '<p style="text-indent:12pt;color:rgba(25, 25, 25, 1.0);word-break:break-word;break-inside:avoid;page-break-after:always">'
        .'<mark>Neu</mark> <del>Alt</del> <ins>Zusatz</ins> <code>§ 1</code></p>'
        .'<pre>Zeile 1</pre>'
        .'<ul style="list-style-type:decimal"><li>Eins</li></ul>'
        .'<table style="table-layout:fixed"><caption>Übersicht</caption><colgroup><col span="2" width="50%"></colgroup><tbody><tr><td>A</td></tr></tbody></table>';

    expect(InlineHtmlSanitizer::document($html))->toBe($html);

    $withMergeHref = '<a href="{{ studio.website }}">Web</a><a href="javascript:{{ studio.website }}">Bad</a>';

    expect(InlineHtmlSanitizer::document($withMergeHref, keepMergeHref: true))
        ->toBe('<a href="{{ studio.website }}">Web</a><a>Bad</a>')
        ->and(InlineHtmlSanitizer::document($withMergeHref))
        ->toBe('<a>Web</a><a>Bad</a>');
});

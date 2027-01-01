<?php

use App\Quotes\Actions\RenderQuotePdf;
use App\Quotes\Enums\QuoteLayout;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('keeps payment plan and closing words inside the padded sheet', function (QuoteLayout $layout) {
    $quote = Quote::factory()->create(['outro' => '<p>Bis bald</p>']);
    QuoteItem::factory()->for($quote)->create(['title' => 'Reportage', 'quantity' => 1, 'unit_price' => 100000]);
    $quote->paymentStages()->create(['label' => 'Anzahlung', 'percent' => 100, 'due_on' => '2027-02-01', 'sort_order' => 0]);
    $quote->recalculateTotal();

    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8">'.app(RenderQuotePdf::class)->html($quote->fresh(), $layout));
    $sheet = '//div[starts-with(@class, "doc-layout-")]';
    $xpath = new DOMXPath($dom);

    expect($xpath->query($sheet.'//th[contains(., "Zahlungsplan")]')->length)->toBe(1)
        ->and($xpath->query($sheet.'//p[contains(., "Bis bald")]')->length)->toBe(1);
})->with(QuoteLayout::cases());

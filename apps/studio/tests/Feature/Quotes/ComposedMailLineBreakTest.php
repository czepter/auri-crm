<?php

use App\Payments\Actions\IssueInvoice;
use App\Payments\Notifications\InvoiceSent;
use App\Quotes\Models\Quote;
use App\Quotes\Notifications\QuoteFollowUp;
use App\Quotes\Notifications\QuoteSent;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

const TYPED = "Hallo Welt,\nzweite Zeile <script>alert(1)</script> & <kunde@example.org>\n\nGrüße";

it('keeps single line breaks of a composed mail and no markup', function (string $kind) {
    Storage::fake('documents');
    Bus::fake();
    app(UpdateStudioSetting::class)('tax_number', '22/123/45678', null);
    [$rate] = taxedPlan(['standard' => 100_000], [100_000]);
    $quote = Quote::query()->sole();
    $notification = match ($kind) {
        'quote' => new QuoteSent($quote, 'Angebot', TYPED),
        'follow-up' => new QuoteFollowUp($quote, 'Angebot', TYPED),
        'invoice' => new InvoiceSent(app(IssueInvoice::class)($rate), 'Rechnung', TYPED),
    };

    $mail = $notification->toMail($quote->case->primaryContact());
    $html = (string) $mail->render();
    $text = (string) app(Markdown::class)->renderText($mail->markdown, $mail->data());

    expect($html)->toMatch('/Hallo Welt,<br\s*\/?>\s*zweite Zeile/')
        ->and($html)->toContain('&lt;script&gt;')
        ->and($html)->not->toContain('<script>')
        ->and($text)->toMatch('/Hallo Welt,[ \t]*\r?\n[ \t]*zweite Zeile <script>alert\(1\)<\/script> & <kunde@example.org>/')
        ->and($text)->not->toContain('<br');
})->with(['quote', 'follow-up', 'invoice']);

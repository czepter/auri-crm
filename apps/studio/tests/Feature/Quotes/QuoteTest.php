<?php

use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\AuditLog;
use App\Models\User;
use App\Quotes\Actions\ReviseQuote;
use App\Quotes\Actions\SendQuote;
use App\Quotes\Enums\DiscountType;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Events\QuoteRevised;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteItem;
use App\Settings\Actions\UpdateStudioSetting;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function quoteOwner(): User
{
    return User::factory()->withMfa()->create();
}

// --- QuoteItem: the Enthaltene Leistung distinction --------------------

it('treats a null unit_price as included, and a zero unit_price as a real free line', function () {
    $included = QuoteItem::factory()->included()->make(['quantity' => 2]);
    $free = QuoteItem::factory()->make(['quantity' => 2, 'unit_price' => 0]);

    expect($included->isIncluded())->toBeTrue()
        ->and($included->lineTotal())->toBe(0)
        ->and($free->isIncluded())->toBeFalse()
        ->and($free->lineTotal())->toBe(0)
        ->and($free->unit_price)->toBe(0)
        ->and($included->unit_price)->toBeNull();
});

// --- Quote: total excludes included lines -------------------------------

it('recalculates the total from priced lines only, excluding every included line', function () {
    $quote = Quote::factory()->create();
    QuoteItem::factory()->for($quote)->create(['quantity' => 1, 'unit_price' => 440000]);
    QuoteItem::factory()->for($quote)->create(['quantity' => 2, 'unit_price' => 30000]);
    QuoteItem::factory()->for($quote)->included()->create(['quantity' => 1]);

    $quote->recalculateTotal();

    expect($quote->fresh()->total)->toBe(500000);
});

it('nets a deduction line against the quote and refuses a negative total', function () {
    $user = quoteOwner();
    $quote = Quote::factory()->create();
    $items = [
        ['title' => 'Begleitung Standesamt', 'quantity' => 1, 'unit_price' => 59000],
        ['title' => 'Verrechnung Anzahlung', 'quantity' => 1, 'unit_price' => -29500],
    ];

    $this->actingAs($user, 'staff')->patch("/angebote/{$quote->public_id}", ['pricing_mode' => 'classic', 'items' => $items])
        ->assertSessionHasNoErrors();

    expect($quote->fresh()->net)->toBe(29500);

    $items[1]['unit_price'] = -60000;

    $this->patch("/angebote/{$quote->public_id}", ['pricing_mode' => 'classic', 'items' => $items])
        ->assertSessionHasErrors('items');

    expect($quote->fresh()->net)->toBe(29500);
});

// --- Q-03: line discount resolved to an amount at entry -----------------

it('resolves a percentage line discount to an amount the moment the line is saved', function () {
    // 10.50% (1050 basis points) of 10.101,00 € does not divide evenly into
    // whole cents: 1.010.100 × 1050 = 1.060.605.000, /10000 = 106.060,5 —
    // round-half-up (the one rounding this line performs) takes it to 106061.
    $item = QuoteItem::factory()->for(Quote::factory())->create([
        'quantity' => 1,
        'unit_price' => 1010100,
        'discount_type' => DiscountType::Percentage,
        'discount_value' => 1050,
    ]);

    expect($item->fresh()->discount_amount)->toBe(106061)
        ->and($item->fresh()->discountedLineTotal())->toBe(1010100 - 106061);
});

it('resolves an amount line discount straight through, capped at the line total', function () {
    $item = QuoteItem::factory()->for(Quote::factory())->create([
        'quantity' => 1,
        'unit_price' => 5000,
        'discount_type' => DiscountType::Amount,
        'discount_value' => 20000,
    ]);

    expect($item->fresh()->discount_amount)->toBe(5000)
        ->and($item->fresh()->discountedLineTotal())->toBe(0);
});

it('recomputes discount_amount on every save, never leaving it stale', function () {
    $item = QuoteItem::factory()->for(Quote::factory())->create([
        'quantity' => 1,
        'unit_price' => 10000,
        'discount_type' => DiscountType::Percentage,
        'discount_value' => 1000,
    ]);
    expect($item->fresh()->discount_amount)->toBe(1000);

    $item->update(['unit_price' => 20000]);

    expect($item->fresh()->discount_amount)->toBe(2000);
});

it('keeps an included line at zero discount and zero net regardless of what discount fields carry', function () {
    $item = QuoteItem::factory()->for(Quote::factory())->included()->create([
        'discount_type' => DiscountType::Percentage,
        'discount_value' => 5000,
    ]);

    expect($item->fresh()->discount_amount)->toBe(0)
        ->and($item->fresh()->discountedLineTotal())->toBe(0);
});

// --- Q-03: quote-level discount, applied to the already-line-discounted sum ---

it('applies the quote-level discount to the sum of the already-line-discounted lines, excluding included lines from both bases', function () {
    $quote = Quote::factory()->create([
        'discount_type' => DiscountType::Percentage,
        'discount_value' => 500, // 5%
    ]);
    // Line 1: 1.000,00 € less a 10% line discount = 900,00 €.
    QuoteItem::factory()->for($quote)->create([
        'quantity' => 1,
        'unit_price' => 100000,
        'discount_type' => DiscountType::Percentage,
        'discount_value' => 1000,
    ]);
    // Line 2: 500,00 € flat, no line discount.
    QuoteItem::factory()->for($quote)->create(['quantity' => 1, 'unit_price' => 50000]);
    // Included line: contributes nothing to either base.
    QuoteItem::factory()->for($quote)->included()->create();

    $quote->recalculateTotal();
    $quote->refresh();

    // Subtotal (already-line-discounted, included line excluded): 900 + 500 = 1.400,00 €.
    // Quote discount: 5% of 140000 = 7000. Net: 140000 - 7000 = 133000.
    expect($quote->total)->toBe(140000)
        ->and($quote->discount_amount)->toBe(7000)
        ->and($quote->net)->toBe(133000);
});

it('caps a quote-level discount at the subtotal so net never goes negative through the app path', function () {
    $quote = Quote::factory()->create([
        'discount_type' => DiscountType::Amount,
        'discount_value' => 999999999,
    ]);
    QuoteItem::factory()->for($quote)->create(['quantity' => 1, 'unit_price' => 10000]);

    $quote->recalculateTotal();

    expect($quote->fresh()->discount_amount)->toBe(10000)
        ->and($quote->fresh()->net)->toBe(0);
});

it('produces a total matching a hand calculation to the cent: a quote-level percentage discount over an already line-discounted sum', function () {
    // Line: 101,01 € × 1, 10.50% line discount.
    //   raw = 10101 × 1050 = 10.606.050 → round-half-up /10000 = 1061 → line net = 9040.
    // Quote: 3.33% (333 bps) on the subtotal (9040, a single line's worth here).
    //   raw = 9040 × 333 = 3.010.320 → round-half-up /10000 = 301 → net = 9040 - 301 = 8739.
    $quote = Quote::factory()->create([
        'discount_type' => DiscountType::Percentage,
        'discount_value' => 333,
    ]);
    QuoteItem::factory()->for($quote)->create([
        'quantity' => 1,
        'unit_price' => 10101,
        'discount_type' => DiscountType::Percentage,
        'discount_value' => 1050,
    ]);

    $quote->recalculateTotal();

    expect($quote->fresh()->net)->toBe(8739);
});

// --- Q-03: net >= 0 is a database constraint, not only an app one -------

it('lets the database itself reject a negative net, bypassing app logic entirely via a raw model save', function () {
    $quote = Quote::factory()->create();

    expect(fn () => $quote->forceFill(['net' => -1])->saveQuietly())
        ->toThrow(QueryException::class);
});

// --- Q-03: property test — total always equals an independent recomputation ---

it('always equals an independent recomputation from the raw inputs, across many random combinations of discounts', function () {
    // No property-testing plugin ships with this repo's Pest (composer.json
    // has no faker/eris-style package for it) — a seeded, many-iteration
    // randomized sweep is the parameterized equivalent without adding one.
    mt_srand(20260809);

    for ($run = 0; $run < 200; $run++) {
        $lineCount = mt_rand(1, 4);
        $lines = [];
        $expectedSubtotal = 0;

        for ($i = 0; $i < $lineCount; $i++) {
            $included = mt_rand(0, 4) === 0; // occasionally include one
            $quantity = mt_rand(1, 5);
            $unitPrice = mt_rand(0, 500000);
            $discountType = match (mt_rand(0, 2)) {
                0 => null,
                1 => DiscountType::Percentage,
                2 => DiscountType::Amount,
            };
            $discountValue = match (true) {
                $discountType === null => null,
                $discountType === DiscountType::Percentage => mt_rand(0, 10000),
                default => mt_rand(0, 600000),
            };

            $lineTotal = $included ? 0 : $quantity * $unitPrice;

            // Independent recomputation of this line's own discount amount,
            // expressed fresh here rather than by calling
            // App\Quotes\Support\DiscountCalculator.
            $lineDiscount = 0;
            if (! $included && $discountType !== null && $discountValue > 0 && $lineTotal > 0) {
                $lineDiscount = $discountType === DiscountType::Percentage
                    ? intdiv($lineTotal * $discountValue + 5000, 10000)
                    : $discountValue;
                $lineDiscount = max(0, min($lineDiscount, $lineTotal));
            }

            $lines[] = compact('included', 'quantity', 'unitPrice', 'discountType', 'discountValue');
            $expectedSubtotal += $lineTotal - $lineDiscount;
        }

        $quoteDiscountType = match (mt_rand(0, 2)) {
            0 => null,
            1 => DiscountType::Percentage,
            2 => DiscountType::Amount,
        };
        $quoteDiscountValue = match (true) {
            $quoteDiscountType === null => null,
            $quoteDiscountType === DiscountType::Percentage => mt_rand(0, 10000),
            default => mt_rand(0, 2000000),
        };

        $expectedQuoteDiscount = 0;
        if ($quoteDiscountType !== null && $quoteDiscountValue > 0 && $expectedSubtotal > 0) {
            $expectedQuoteDiscount = $quoteDiscountType === DiscountType::Percentage
                ? intdiv($expectedSubtotal * $quoteDiscountValue + 5000, 10000)
                : $quoteDiscountValue;
            $expectedQuoteDiscount = max(0, min($expectedQuoteDiscount, $expectedSubtotal));
        }
        $expectedNet = $expectedSubtotal - $expectedQuoteDiscount;

        $quote = Quote::factory()->create([
            'discount_type' => $quoteDiscountType,
            'discount_value' => $quoteDiscountValue,
        ]);
        foreach ($lines as $line) {
            QuoteItem::factory()->for($quote)->create([
                'quantity' => $line['quantity'],
                'unit_price' => $line['included'] ? null : $line['unitPrice'],
                'discount_type' => $line['discountType'],
                'discount_value' => $line['discountValue'],
            ]);
        }

        $quote->recalculateTotal();

        expect($quote->fresh()->net)->toBe($expectedNet)
            ->and($quote->fresh()->net)->toBeGreaterThanOrEqual(0);
    }
});

// --- Q-04: VAT snapshot --------------------------------------------------

describe('Q-04: VAT snapshot', function () {
    beforeEach(function () {
        // Redis is shared infrastructure across the whole test run (see
        // StudioSettings::current()'s own docblock and StudioSettingsReadTest)
        // — flushed here for the same reason, so a value cached by an earlier
        // test file never leaks into what these tests read.
        Cache::store('redis')->flush();
    });

    it('produces a vat_amount matching a hand calculation, rounded half up off the net', function () {
        // 4.537,82 € net at 19.00%: 453782 × 1900 = 862.186.580,
        // + half the basis-point divisor (5.000), /10000 rounded down
        // (DiscountCalculator's round-half-up) = 86.219 (862,19 €).
        app(UpdateStudioSetting::class)('vat_mode', 'standard');
        app(UpdateStudioSetting::class)('vat_rate', 1900);

        $quote = Quote::factory()->create(['net' => 453782]);
        $quote->snapshotVat();

        expect($quote->fresh()->vat_amount)->toBe(86219);
    });

    it('snapshots small_business as zero VAT charged, printing the note instead of a rate', function () {
        app(UpdateStudioSetting::class)('vat_mode', 'small_business');
        app(UpdateStudioSetting::class)('vat_note', 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.');

        $quote = Quote::factory()->create(['net' => 100000]);
        $quote->snapshotVat();
        $quote->refresh();

        expect($quote->vat_mode)->toBe('small_business')
            ->and($quote->vat_rate)->toBe(0)
            ->and($quote->vat_amount)->toBe(0)
            ->and($quote->vat_note)->toBe('Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.');
    });

    it('ignores studio_settings.vat_rate entirely under small_business', function () {
        // T-03's own rule: vat_rate is never zeroed by a mode switch, so a
        // studio holds e.g. 19% on file while small_business is active. The
        // snapshot must still charge nothing.
        app(UpdateStudioSetting::class)('vat_rate', 1900);
        app(UpdateStudioSetting::class)('vat_mode', 'small_business');

        $quote = Quote::factory()->create(['net' => 100000]);
        $quote->snapshotVat();

        expect($quote->fresh()->vat_rate)->toBe(0)
            ->and($quote->fresh()->vat_amount)->toBe(0);
    });

    it('leaves an already-snapshotted quote entirely unaffected when the tenant later changes its VAT mode', function () {
        app(UpdateStudioSetting::class)('vat_mode', 'standard');
        app(UpdateStudioSetting::class)('vat_rate', 1900);

        $quote = Quote::factory()->create(['net' => 500000]);
        $quote->snapshotVat();

        $before = $quote->fresh()->only(['vat_mode', 'vat_rate', 'vat_note', 'vat_amount']);

        // The studio switches to small_business after the quote already
        // carries its own snapshot — Q-04's whole point, and the reason
        // nothing here re-reads StudioSettings::current().
        app(UpdateStudioSetting::class)('vat_mode', 'small_business');

        expect($quote->fresh()->only(['vat_mode', 'vat_rate', 'vat_note', 'vat_amount']))->toBe($before);
    });
});

// --- Q-06: sending a quote -------------------------------------------------

describe('Q-06: sending a quote', function () {
    beforeEach(function () {
        Cache::store('redis')->flush();
    });

    it('snapshots VAT, sets sent_at, and freezes the already-allocated number and computed amounts', function () {
        $quote = Quote::factory()->for(mailableCase(), 'case')->create(['number' => 'AN-2026-1']);
        QuoteItem::factory()->for($quote)->create(['quantity' => 1, 'unit_price' => 453782]);
        $quote->recalculateTotal();

        $sent = app(SendQuote::class)($quote->fresh());

        expect($sent->status)->toBe(QuoteStatus::Sent)
            ->and($sent->sent_at)->not->toBeNull()
            ->and($sent->number)->toBe('AN-2026-1')
            ->and($sent->vat_mode)->toBe('standard')
            ->and($sent->vat_rate)->toBe(1900)
            ->and($sent->net)->toBe(453782);
    });

    it('refuses to send a quote that is already sent or superseded', function (QuoteStatus $status) {
        $quote = Quote::factory()->for(mailableCase(), 'case')->create(['status' => $status]);

        expect(fn () => app(SendQuote::class)($quote))->toThrow(DomainException::class);
    })->with([QuoteStatus::Sent, QuoteStatus::Superseded]);

    it('refuses a quote the project has nobody to mail', function () {
        Notification::fake();
        $quote = Quote::factory()->create();

        expect(fn () => app(SendQuote::class)($quote))->toThrow(ValidationException::class)
            ->and($quote->fresh()->status)->toBe(QuoteStatus::Draft);
        Notification::assertNothingSent();
    });

    it('refuses to send while client mail is switched off, leaving the quote a draft, and still allows marking it sent', function () {
        app(UpdateStudioSetting::class)('mail_clients_enabled', false);
        $project = ClientCase::factory()->create();
        $quote = Quote::factory()->for($project, 'case')->create();
        QuoteItem::factory()->for($quote)->create();

        $this->actingAs(quoteOwner(), 'staff')
            ->post("/angebote/{$quote->public_id}/versenden")
            ->assertSessionHasErrors(['quote' => 'E-Mails an Kunden sind ausgeschaltet.']);

        expect($quote->fresh()->status)->toBe(QuoteStatus::Draft)
            ->and(AuditLog::where('event', 'quote.sent')->exists())->toBeFalse();

        $this->actingAs(quoteOwner(), 'staff')
            ->post("/angebote/{$quote->public_id}/versendet")
            ->assertRedirect();

        expect($quote->fresh()->status)->toBe(QuoteStatus::Sent);
    });
});

// --- Q-06: a sent quote is immutable at the model level --------------------

describe('Q-06: a sent quote is immutable at the model level', function () {
    it('refuses a raw Eloquent write to a snapshotted column on a sent quote', function () {
        $quote = Quote::factory()->create(['status' => QuoteStatus::Sent, 'number' => 'AN-2026-1', 'sent_at' => now()]);

        expect(fn () => $quote->update(['net' => 1]))->toThrow(RuntimeException::class);
        expect(fn () => $quote->update(['valid_until' => '2099-01-01']))->toThrow(RuntimeException::class);
        expect(fn () => $quote->update(['vat_rate' => 0]))->toThrow(RuntimeException::class);
        expect(fn () => $quote->update(['discount_value' => 500]))->toThrow(RuntimeException::class);
    });

    it('leaves the row unchanged in the database after a refused write', function () {
        $quote = Quote::factory()->create(['status' => QuoteStatus::Sent, 'net' => 100000]);

        try {
            $quote->update(['net' => 1]);
        } catch (RuntimeException) {
            // expected — asserted below by re-reading the row
        }

        expect($quote->fresh()->net)->toBe(100000);
    });

    it('allows the one write ReviseQuote performs — status alone, sent to superseded', function () {
        $quote = Quote::factory()->create(['status' => QuoteStatus::Sent]);

        $quote->update(['status' => QuoteStatus::Superseded]);

        expect($quote->fresh()->status)->toBe(QuoteStatus::Superseded);
    });

    it('refuses a status change bundled with any other column, even on a sent quote', function () {
        $quote = Quote::factory()->create(['status' => QuoteStatus::Sent, 'net' => 100000]);

        expect(fn () => $quote->update(['status' => QuoteStatus::Superseded, 'net' => 1]))
            ->toThrow(RuntimeException::class);
    });

    it('refuses every write on a superseded quote, including status', function () {
        $quote = Quote::factory()->create(['status' => QuoteStatus::Superseded]);

        expect(fn () => $quote->update(['status' => QuoteStatus::Sent]))->toThrow(RuntimeException::class);
        expect(fn () => $quote->update(['net' => 1]))->toThrow(RuntimeException::class);
    });

    it('still lets a draft quote be edited normally, unaffected by the guard', function () {
        $quote = Quote::factory()->create();

        $quote->update(['valid_until' => '2027-06-01']);

        expect($quote->fresh()->valid_until->format('Y-m-d'))->toBe('2027-06-01');
    });
});

// --- Q-06: revising a sent quote --------------------------------------------

describe('Q-06: revising a sent quote', function () {
    beforeEach(fn () => $this->travelTo('2026-10-15 12:00:00'));

    it('creates a new row carrying the predecessor\'s id, copying its items, discount and validity', function () {
        $project = ClientCase::factory()->create();
        $predecessor = Quote::factory()->for($project, 'case')->create([
            'status' => QuoteStatus::Sent,
            'valid_until' => '2026-12-31',
            'discount_type' => DiscountType::Percentage,
            'discount_value' => 500,
        ]);
        QuoteItem::factory()->for($predecessor)->create(['title' => 'Hochzeitsreportage', 'quantity' => 1, 'unit_price' => 440000]);

        $revision = app(ReviseQuote::class)($predecessor);

        expect($revision->id)->not->toBe($predecessor->id)
            ->and($revision->predecessor_id)->toBe($predecessor->id)
            ->and($revision->status)->toBe(QuoteStatus::Draft)
            ->and($revision->valid_until->format('Y-m-d'))->toBe('2026-12-31')
            ->and($revision->discount_type)->toBe(DiscountType::Percentage)
            ->and($revision->discount_value)->toBe(500)
            ->and($revision->items)->toHaveCount(1)
            ->and($revision->items->first()->title)->toBe('Hochzeitsreportage')
            ->and($revision->total)->toBe(440000);
    });

    it('supersedes the predecessor in the same transaction as the revision insert', function () {
        $predecessor = Quote::factory()->create(['status' => QuoteStatus::Sent]);

        $revision = app(ReviseQuote::class)($predecessor);

        expect($predecessor->fresh()->status)->toBe(QuoteStatus::Superseded)
            ->and($revision->fresh()->predecessor->public_id)->toBe($predecessor->public_id);
    });

    it('rolls back both the revision insert and the supersede if anything fails mid-transaction', function () {
        // QuoteRevised fires last, inside ReviseQuote's own transaction —
        // after the revision row and the predecessor's status update have
        // both already been written on this connection — the only cheap
        // place to prove the rollback is real, the same trick
        // CaptureInquiryTest uses for LeadCaptured.
        Event::listen(QuoteRevised::class, fn () => throw new RuntimeException('boom'));

        $predecessor = Quote::factory()->create(['status' => QuoteStatus::Sent]);

        expect(fn () => app(ReviseQuote::class)($predecessor))->toThrow(RuntimeException::class);

        expect(Quote::count())->toBe(1)
            ->and($predecessor->fresh()->status)->toBe(QuoteStatus::Sent);
    });

    // AcceptQuote refuses a lapsed valid_until outright, so a revision that
    // just copied its predecessor's date could never be accepted.
    it('gives the revision a fresh valid_until when the predecessor\'s own has lapsed', function () {
        $predecessor = Quote::factory()->create(['status' => QuoteStatus::Sent, 'valid_until' => '2018-01-01']);

        $revision = app(ReviseQuote::class)($predecessor);

        expect($revision->valid_until->isFuture())->toBeTrue();
    });

    it('refuses to revise a quote that is not sent', function (QuoteStatus $status) {
        $quote = Quote::factory()->create(['status' => $status]);

        expect(fn () => app(ReviseQuote::class)($quote))->toThrow(DomainException::class);
    })->with([QuoteStatus::Draft, QuoteStatus::Superseded]);
});

// --- Q-07: a sent quote also allows the accept transition, then refuses everything ---

describe('Q-07: a sent quote allows the accept transition, then refuses everything', function () {
    it('allows the bundled write App\Quotes\Actions\AcceptQuote performs — status plus the three acceptance columns, sent to accepted', function () {
        $contact = Contact::factory()->create();
        $quote = Quote::factory()->create(['status' => QuoteStatus::Sent]);

        $quote->update([
            'status' => QuoteStatus::Accepted,
            'accepted_at' => now(),
            'accepted_ip' => '127.0.0.1',
            'accepted_by_contact_id' => $contact->id,
        ]);

        expect($quote->fresh()->status)->toBe(QuoteStatus::Accepted)
            ->and($quote->fresh()->accepted_by_contact_id)->toBe($contact->id);
    });

    it('refuses every write on an accepted quote, including status', function () {
        $quote = Quote::factory()->create(['status' => QuoteStatus::Accepted, 'accepted_at' => now()]);

        expect(fn () => $quote->update(['status' => QuoteStatus::Sent]))->toThrow(RuntimeException::class);
        expect(fn () => $quote->update(['net' => 1]))->toThrow(RuntimeException::class);
    });

    it('refuses the accept transition bundled with any other column, even on a sent quote', function () {
        $quote = Quote::factory()->create(['status' => QuoteStatus::Sent, 'net' => 100000]);

        expect(fn () => $quote->update(['status' => QuoteStatus::Accepted, 'accepted_at' => now(), 'net' => 1]))
            ->toThrow(RuntimeException::class);
    });
});

describe('deleting a quote', function () {
    it('refuses to delete a sent quote', function () {
        $quote = Quote::factory()->create(['status' => QuoteStatus::Sent]);

        $this->actingAs(quoteOwner(), 'staff')
            ->delete("/angebote/{$quote->public_id}")
            ->assertStatus(422);

        expect(Quote::find($quote->id))->not->toBeNull();
    });

    it('refuses to delete an accepted quote', function () {
        $quote = Quote::factory()->create(['status' => QuoteStatus::Accepted]);

        $this->actingAs(quoteOwner(), 'staff')
            ->delete("/angebote/{$quote->public_id}")
            ->assertStatus(422);

        expect(Quote::find($quote->id))->not->toBeNull();
    });
});

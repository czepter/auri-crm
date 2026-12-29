<?php

use App\Contracts\Notifications\Studio\ContractSigned;
use App\Crm\Notifications\Studio\InquiryReceived;
use App\Enums\StaffRole;
use App\Gallery\Notifications\AssetCommented;
use App\Gallery\Notifications\AssetFavorited;
use App\Models\User;
use App\Notifications\Enums\NotificationMode;
use App\Notifications\Jobs\SendMailNotification;
use App\Notifications\Models\InAppNotification;
use App\Notifications\NotificationService;
use App\Notifications\Support\NotificationPreferences;
use App\Payments\Notifications\Studio\InstallmentOverdue;
use App\Payments\Notifications\Studio\InstallmentPaid;
use App\Staff\Actions\SendStudioDigests;
use App\Staff\Notifications\StudioDigest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function digestRecipient(array $eventClasses): User
{
    $user = staffMember(StaffRole::Admin);
    $user->forceFill(['digest_frequency' => 'daily', 'digest_sent_at' => now()->subDays(2)])->save();
    $prefs = app(NotificationPreferences::class);
    foreach ($eventClasses as $class) {
        $prefs->setMode($user, $class, NotificationMode::Digest);
    }

    return $user->fresh();
}

function insertDigestRows(User $user, int $count, string $type, callable $dataFor, ?\DateTimeInterface $at = null): void
{
    $timestamp = ($at ?? now()->subMinutes(5))->format('Y-m-d H:i:s');
    $batch = [];
    for ($i = 1; $i <= $count; $i++) {
        $batch[] = [
            'tenant_id' => $user->tenant_id,
            'public_id' => Str::lower(Str::random(24)),
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->getKey(),
            'type' => $type,
            'data' => json_encode($dataFor($i), JSON_THROW_ON_ERROR),
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ];
        if (count($batch) === 2000) {
            DB::table('in_app_notifications')->insert($batch);
            $batch = [];
        }
    }
    if ($batch !== []) {
        DB::table('in_app_notifications')->insert($batch);
    }
}

// 1. Viele Favoriten über viele Galerien: gebündelt + gekappt mit Restzahl + keine Eloquent-Collection im Payload
it('bounds digest size for many favorites across many galleries without serializing models', function () {
    Queue::fake();
    $user = digestRecipient([AssetFavorited::class]);

    insertDigestRows($user, 2500, AssetFavorited::class, fn (int $i) => [
        'gallery_public_id' => 'gal-'.(($i % 25) + 1),
        'gallery_title' => 'Galerie '.(($i % 25) + 1),
        'asset_key' => "galleries/g/{$i}.jpg",
    ]);

    expect(app(SendStudioDigests::class)())->toBe(1);

    Queue::assertPushed(SendMailNotification::class, function (SendMailNotification $job) use ($user) {
        $serialized = serialize($job);
        $restored = unserialize($serialized);
        /** @var StudioDigest $digest */
        $digest = $restored->notification;
        $mail = $digest->toMail($user);
        $lines = implode("\n", $mail->introLines);

        return strlen($serialized) < 32_768
            && str_contains($mail->subject, '2500 Ereignisse')
            && count($mail->introLines) <= 25
            && str_contains($lines, '500')
            && str_contains($lines, '5 Galerien');
    });
});

// 2. Viele lange Kommentare: Zeilenanzahl, Textlänge und gerenderte Mail-Größe strikt begrenzt + Restzahl genannt
it('bounds rendered mail size for hundreds of long comments and reports remaining count', function () {
    Notification::fake();
    $user = digestRecipient([AssetCommented::class]);
    $longBody = str_repeat('Sehr langer Kommentar Text. ', 55); // ~1540 chars

    insertDigestRows($user, 400, AssetCommented::class, fn (int $i) => [
        'title' => 'Neuer Kommentar',
        'body' => "Kommentar #{$i}: {$longBody}",
        'gallery_public_id' => 'gal-1',
        'gallery_title' => 'Hochzeit',
    ]);

    expect(app(SendStudioDigests::class)())->toBe(1);

    Notification::assertSentTo($user, StudioDigest::class, function (StudioDigest $digest) use ($user) {
        $mail = $digest->toMail($user);
        $html = (string) $mail->render();
        $lines = implode("\n", $mail->introLines);

        return strlen($html) < 100_000
            && count($mail->introLines) <= 25
            && str_contains($mail->subject, '400 Ereignisse')
            && str_contains($lines, '380 weitere');
    });
});

// 3. Gemischt: Business-Ereignistypen (Anfragen, Verträge, Zahlungen) werden nie durch Favoriten/Kommentare verdrängt
it('never drops business event types like inquiries, contracts or payments when mixed with many favorites and comments', function () {
    Notification::fake();
    $user = digestRecipient([
        AssetFavorited::class,
        AssetCommented::class,
        InquiryReceived::class,
        ContractSigned::class,
        InstallmentPaid::class,
        InstallmentOverdue::class,
    ]);

    insertDigestRows($user, 300, AssetFavorited::class, fn (int $i) => [
        'gallery_public_id' => 'gal-1',
        'gallery_title' => 'Sommerhochzeit',
        'asset_key' => "g/{$i}.jpg",
    ], now()->subMinutes(20));

    insertDigestRows($user, 100, AssetCommented::class, fn (int $i) => [
        'title' => 'Neuer Kommentar',
        'body' => "Gastkommentar {$i}",
        'gallery_public_id' => 'gal-1',
        'gallery_title' => 'Sommerhochzeit',
    ], now()->subMinutes(15));

    insertDigestRows($user, 25, InstallmentPaid::class, fn (int $i) => [
        'title' => 'Zahlung eingegangen',
        'body' => "Rate {$i} bezahlt",
    ], now()->subMinutes(10));

    insertDigestRows($user, 1, InquiryReceived::class, fn () => [
        'title' => 'Neue Anfrage',
        'body' => 'Anfrage Familie Bergmann',
    ], now()->subMinutes(5));

    insertDigestRows($user, 1, ContractSigned::class, fn () => [
        'title' => 'Vertrag unterschrieben',
        'body' => 'Vertrag Lena & Jonas',
    ], now()->subMinutes(4));

    insertDigestRows($user, 1, InstallmentOverdue::class, fn () => [
        'title' => 'Rate überfällig',
        'body' => 'Offene Rate Meier',
    ], now()->subMinutes(3));

    expect(app(SendStudioDigests::class)())->toBe(1);

    Notification::assertSentTo($user, StudioDigest::class, function (StudioDigest $digest) use ($user) {
        $mail = $digest->toMail($user);
        $lines = implode("\n", $mail->introLines);

        return str_contains($mail->subject, '428 Ereignisse')
            && str_contains($lines, 'Anfrage Familie Bergmann')
            && str_contains($lines, 'Vertrag Lena & Jonas')
            && str_contains($lines, 'Offene Rate Meier')
            && str_contains($lines, 'Zahlung eingegangen')
            && str_contains($lines, '5 weitere')
            && str_contains($lines, '80 weitere')
            && str_contains($lines, '300 neue Favoriten: Sommerhochzeit');
    });
});

// 4. > 65.535 Zeilen: kein Postgres Bind-Parameter-Überlauf, konstante Serialisierungsgröße
it('handles more than 65535 digest rows without exceeding Postgres bind parameter limits', function () {
    Queue::fake();
    $user = digestRecipient([AssetFavorited::class, InquiryReceived::class]);

    insertDigestRows($user, 65_540, AssetFavorited::class, fn (int $i) => [
        'gallery_public_id' => 'gal-bulk',
        'gallery_title' => 'Große Hochzeit',
        'asset_key' => "g/{$i}.jpg",
    ], now()->subMinutes(10));

    insertDigestRows($user, 1, InquiryReceived::class, fn () => [
        'title' => 'Neue Anfrage',
        'body' => 'Wichtige Anfrage nach 65540 Favoriten',
    ], now()->subMinute());

    expect(app(SendStudioDigests::class)())->toBe(1);

    Queue::assertPushed(SendMailNotification::class, function (SendMailNotification $job) use ($user) {
        $payload = serialize($job);
        /** @var SendMailNotification $restored */
        $restored = unserialize($payload);
        /** @var StudioDigest $digest */
        $digest = $restored->notification;
        $mail = $digest->toMail($user);
        $lines = implode("\n", $mail->introLines);

        return strlen($payload) < 32_768
            && str_contains($mail->subject, '65541 Ereignisse')
            && str_contains($lines, 'Wichtige Anfrage nach 65540 Favoriten')
            && str_contains($lines, '65540 neue Favoriten: Große Hochzeit');
    });
});

// 5. Fehlgeschlagener Mail-Job: digest_sent_at wird atomar zurückgerollt, nächster Lauf holt Fenster nach
it('rolls back digest_sent_at when SendMailNotification fails permanently without clobbering newer sends', function () {
    Queue::fake();
    $originalSentAt = now()->subDays(2)->startOfSecond();
    $user = digestRecipient([InquiryReceived::class]);
    $user->forceFill(['digest_sent_at' => $originalSentAt])->save();

    insertDigestRows($user, 1, InquiryReceived::class, fn () => [
        'title' => 'Neue Anfrage',
        'body' => 'Darf bei SMTP-Fehler nicht verloren gehen',
    ]);

    expect(app(SendStudioDigests::class)())->toBe(1);

    $claimedSentAt = $user->fresh()->digest_sent_at;
    expect($claimedSentAt->gt($originalSentAt))->toBeTrue();

    /** @var SendMailNotification $dispatched */
    $dispatched = null;
    Queue::assertPushed(SendMailNotification::class, function (SendMailNotification $job) use (&$dispatched) {
        $dispatched = $job;

        return true;
    });

    // Simulate permanent queue failure after retries
    $dispatched->failed(new RuntimeException('MTA rejected message'));

    expect($user->fresh()->digest_sent_at->toDateTimeString())->toBe($originalSentAt->toDateTimeString());

    // Next run picks up the window again
    Queue::fake();
    expect(app(SendStudioDigests::class)())->toBe(1);
    Queue::assertPushed(SendMailNotification::class, 1);

    // A late failure from an older attempt does not clobber a newer successful digest_sent_at
    $newerSentAt = now()->addDay()->startOfSecond();
    $user->forceFill(['digest_sent_at' => $newerSentAt])->save();
    $dispatched->failed(new RuntimeException('Late failure'));
    expect($user->fresh()->digest_sent_at->toDateTimeString())->toBe($newerSentAt->toDateTimeString());
});

// 6. Mehrere Empfänger: Fehler bei einem Empfänger blockiert andere nicht
it('isolates per-recipient failures so other digest recipients still receive their digest', function () {
    $failingUser = digestRecipient([InquiryReceived::class]);
    $healthyUser = digestRecipient([InquiryReceived::class]);
    $failingBefore = $failingUser->digest_sent_at->toDateTimeString();

    insertDigestRows($failingUser, 1, InquiryReceived::class, fn () => [
        'title' => 'Neue Anfrage',
        'body' => 'Für Empfänger A',
    ]);
    insertDigestRows($healthyUser, 1, InquiryReceived::class, fn () => [
        'title' => 'Neue Anfrage',
        'body' => 'Für Empfänger B',
    ]);

    $sentTo = [];
    $fakeService = new class($failingUser->id, $sentTo) extends NotificationService
    {
        public function __construct(private readonly int $failId, public array &$sentTo) {}

        public function send(mixed $notifiable, \Illuminate\Notifications\Notification $notification): void
        {
            if ($notifiable instanceof User && $notifiable->id === $this->failId) {
                throw new RuntimeException('Simulated dispatch failure');
            }
            $this->sentTo[] = $notifiable->id;
        }
    };

    $action = new SendStudioDigests($fakeService, app(NotificationPreferences::class));
    expect($action())->toBe(1)
        ->and($sentTo)->toBe([$healthyUser->id])
        ->and($failingUser->fresh()->digest_sent_at->toDateTimeString())->toBe($failingBefore)
        ->and($healthyUser->fresh()->digest_sent_at->gt(now()->subMinute()))->toBeTrue();
});

// Nachtrag (a): Markdown-Links und Tracking-Pixel aus Gast-Kommentaren als reiner Text ausgeben
it('renders markdown links and image trackers in digest comment lines as plain text', function () {
    Notification::fake();
    $user = digestRecipient([AssetCommented::class]);

    insertDigestRows($user, 1, AssetCommented::class, fn () => [
        'title' => 'Neuer Kommentar',
        'body' => 'Bitte prüfen: [Rechnung öffnen](https://evil.example/phish) ![tracker](https://evil.example/pixel.png) <https://evil.example/auto>',
        'gallery_public_id' => 'gal-1',
        'gallery_title' => 'Hochzeit',
    ]);

    expect(app(SendStudioDigests::class)())->toBe(1);

    $sent = Notification::sent($user, StudioDigest::class);
    expect($sent)->toHaveCount(1);

    /** @var StudioDigest $digest */
    $digest = $sent->first();
    $mail = $digest->toMail($user);
    $html = (string) $mail->render();

    expect($html)
        ->not->toContain('<a href="https://evil.example/phish"')
        ->not->toContain('<img src="https://evil.example/pixel.png"')
        ->not->toContain('<a href="https://evil.example/auto"')
        ->toContain('[Rechnung öffnen](https://evil.example/phish)')
        ->toContain('![tracker](https://evil.example/pixel.png)');
});

// Nachprüfung 3, Fund 1: UTF-8-Zeichen mit Byte 0x85 (ą, ✅, Emojis) dürfen beim Zeilenumbruch-Ersetzen nicht zerstört werden
it('preserves UTF-8 characters containing byte 0x85 when normalizing line breaks in digest lines', function () {
    Notification::fake();
    $user = digestRecipient([AssetCommented::class]);
    $text = "Łąka ✅\r\nFertig 🎉";

    insertDigestRows($user, 1, AssetCommented::class, fn () => [
        'title' => 'Neuer Kommentar',
        'body' => $text,
        'gallery_public_id' => 'gal-utf8',
        'gallery_title' => 'Hochzeit',
    ]);

    expect(app(SendStudioDigests::class)())->toBe(1);

    $digest = Notification::sent($user, StudioDigest::class)->first();
    $mail = $digest->toMail($user);
    $line = (string) $mail->introLines[0];
    $html = (string) $mail->render();

    expect(mb_check_encoding($line, 'UTF-8'))->toBeTrue()
        ->and($line)->toContain('Łąka ✅ Fertig 🎉')
        ->and(mb_check_encoding($html, 'UTF-8'))->toBeTrue()
        ->and($html)->toContain('Łąka ✅ Fertig 🎉');
});

<?php

// AURIC-139 Spike, kein Produktionscode. Laufen lassen:
//   mkdir -p apps/studio/tests/Feature/SpikeAuric139
//   cp spikes/auric-139/ReplyMatchingSpikeTest.php apps/studio/tests/Feature/SpikeAuric139/
//   docker compose run --rm -e APP_SURFACE=admin -e APP_KEY=base64:... php \
//     php artisan test tests/Feature/SpikeAuric139
//   rm -r apps/studio/tests/Feature/SpikeAuric139
// Schreibt spikes/auric-139/results.md.

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Engagement\Actions\IngestInboundMessage;
use App\Engagement\Enums\InboundMessageState;
use App\Engagement\Models\InboundMessage;
use App\Engagement\Models\Message;
use App\Engagement\Models\Thread;
use App\Engagement\Support\InboundAddress;
use App\Engagement\Support\InboundMimeMessage;
use App\Engagement\Support\MessageIdentifier;
use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function spikeRaw(array $headers, string $body = "Passt für uns.\r\n\r\nViele Grüße\r\nLena"): string
{
    $headers = array_merge([
        'Authentication-Results' => 'mx.'.inboundDomain().'; spf=pass; dkim=pass; dmarc=pass',
        'Message-ID' => '<'.uniqid('m', true).'@mail.example.test>',
        'From' => 'Lena Meier <lena@example.test>',
        'Subject' => 'Re: Eure Hochzeit',
        'Content-Type' => 'text/plain; charset=UTF-8',
    ], $headers);

    $lines = [];
    foreach ($headers as $name => $value) {
        foreach ((array) $value as $one) {
            if ($one !== null) {
                $lines[] = "{$name}: {$one}";
            }
        }
    }

    return implode("\r\n", $lines)."\r\n\r\n".$body;
}

/** Alle Werte eines Headers, ungefaltet. */
function spikeHeaders(string $raw, string $name): array
{
    $block = preg_split("/\r?\n\r?\n/", $raw, 2)[0];
    $block = preg_replace("/\r?\n[ \t]+/", ' ', $block);
    preg_match_all('/^'.preg_quote($name, '/').':\s*(.*)$/mi', $block, $m);

    return array_map('trim', $m[1]);
}

/**
 * Prototyp der empfohlenen Zuordnung (Abschnitt 6 im Spike-Dokument).
 * Gibt den Fallnamen, 'triage', 'ignoriert' oder 'abgewiesen' zurück.
 */
function spikeProposedMatch(string $raw, array $parsed, string $secret): string
{
    $addresses = [];
    foreach ([...spikeHeaders($raw, 'Delivered-To'), ...spikeHeaders($raw, 'X-Original-To'), ...spikeHeaders($raw, 'To'), ...spikeHeaders($raw, 'Cc')] as $line) {
        foreach (preg_split('/[,\s<>]+/', $line) as $address) {
            if (str_contains($address, '@')) {
                $addresses[] = $address;
            }
        }
    }

    // Wie heute: nur Post an eine von Auri ausgegebene Adresse wird überhaupt angenommen.
    if (! collect($addresses)->contains(fn ($a) => \App\Engagement\Support\InboundRecipient::resolve($a) !== null)) {
        return 'abgewiesen';
    }

    $auto = spikeHeaders($raw, 'Auto-Submitted')[0] ?? 'no';
    $precedence = mb_strtolower(spikeHeaders($raw, 'Precedence')[0] ?? '');
    $from = mb_strtolower($parsed['from']);

    if ($auto !== 'no'
        || in_array($precedence, ['auto_reply', 'bulk', 'junk'], true)
        || spikeHeaders($raw, 'X-Autoreply') !== []
        || preg_match('/^(mailer-daemon|postmaster)@/', $from) === 1
        || str_contains(mb_strtolower(spikeHeaders($raw, 'Content-Type')[0] ?? ''), 'multipart/report')) {
        return 'ignoriert';
    }

    if ($parsed['dmarc'] === 'fail') {
        return 'triage';
    }

    $senderBase = preg_replace('/\+[^@]*@/', '@', $from);
    $senderOn = fn (?ClientCase $case) => $case !== null && $case->contacts()
        ->get()
        ->contains(fn (Contact $c) => in_array(mb_strtolower((string) $c->email), [$from, $senderBase], true));

    foreach ($addresses as $address) {
        $publicId = InboundAddress::threadIdFrom($address, $secret);
        $thread = $publicId ? Thread::query()->where('public_id', $publicId)->first() : null;
        if ($thread !== null) {
            return $senderOn($thread->case) ? $thread->case->name : 'triage';
        }
    }

    $ids = [];
    foreach ([...spikeHeaders($raw, 'In-Reply-To'), ...spikeHeaders($raw, 'References')] as $line) {
        preg_match_all('/<[^>]+>/', $line, $m);
        $ids = [...$ids, ...$m[0]];
    }
    $known = $ids === [] ? null : Message::query()->whereIn('email_message_id', $ids)->latest('id')->first();
    if ($known !== null) {
        return $senderOn($known->thread->case) ? $known->thread->case->name : 'triage';
    }

    if ($parsed['dmarc'] !== 'pass') {
        return 'triage';
    }

    $cases = Contact::query()
        ->whereIn(\DB::raw('lower(email)'), [$from, $senderBase])
        ->get()
        ->flatMap(fn (Contact $c) => $c->cases()->get())
        ->unique('id');

    return $cases->count() === 1 ? $cases->first()->name : 'triage';
}

it('misst die Zuordnung eingehender Antworten', function () {
    config()->set('mail.inbound.domain', inboundDomain());
    config()->set('mail.inbound.authserv_id', null);
    Notification::fake();

    $secret = withSecret('spike-secret');
    $catchAll = InboundAddress::catchAll(StudioSettings::query()->firstOrFail()->display_name ?? '', $secret);
    $staff = User::factory()->create(['role' => StaffRole::Admin]);

    $threadA = inboundThread('lena@example.test');
    $caseA = $threadA->case;
    $caseA->update(['name' => 'A Hochzeit Lena']);
    $lena = $caseA->contacts()->sole();

    $max = Contact::factory()->create(['name' => 'Max Kowalski', 'email' => 'max@example.test']);
    $caseA->attachContact($max, CaseContactRole::Partner);

    $caseB = ClientCase::factory()->booked()->create(['name' => 'B Familienshooting Lena']);
    $caseB->attachContact($lena, CaseContactRole::Primary);
    $threadB = Thread::factory()->for($caseB, 'case')->create();
    $threadB->participants()->create(['contact_id' => $lena->id]);

    $jana = Contact::factory()->create(['name' => 'Jana Roth', 'email' => 'jana@example.test']);
    $caseD = ClientCase::factory()->booked()->create(['name' => 'D Hochzeit Jana']);
    $caseD->attachContact($jana, CaseContactRole::Primary);
    $threadD = Thread::factory()->for($caseD, 'case')->create();
    $threadD->participants()->create(['contact_id' => $jana->id]);

    $erik = Contact::factory()->create(['name' => 'Erik Brandt', 'email' => 'erik@example.test']);
    $caseE = ClientCase::factory()->booked()->create(['name' => 'E Portrait Erik']);
    $caseE->attachContact($erik, CaseContactRole::Primary);

    $threadNoCase = Thread::factory()->create(['case_id' => null]);
    $threadNoCase->participants()->create(['contact_id' => $erik->id]);

    $staffMessage = function (Thread $thread) use ($staff): Message {
        $message = $thread->messages()->create(['author_id' => $staff->id, 'body' => 'Hallo, anbei die Infos.']);
        $message->forceFill(['email_message_id' => MessageIdentifier::for($message)])->save();

        return $message;
    };
    $mA = $staffMessage($threadA);
    $mB = $staffMessage($threadB);
    $mD = $staffMessage($threadD);

    $tA = InboundAddress::forThread($threadA, $secret);
    $tB = InboundAddress::forThread($threadB, $secret);
    $tD = InboundAddress::forThread($threadD, $secret);
    $tNoCase = InboundAddress::forThread($threadNoCase, $secret);
    $quoted = "Passt für uns.\r\n\r\nAm 10.12.2026 schrieb Studio:\r\n> Hallo, anbei die Infos.\r\n";
    $replyA = ['In-Reply-To' => $mA->email_message_id, 'References' => $mA->email_message_id];

    // [Kürzel, Beschreibung, Header, Body, erwartet]
    // erwartet: Fallname, 'triage' (kein eindeutiger Fall, Mensch entscheidet) oder 'ignoriert' (keine Kundenantwort).
    $scenarios = [
        ['01', 'Antwort auf Studio-Nachricht, mit Zitat', ['Delivered-To' => $tA, 'To' => $tA] + $replyA, $quoted, 'A Hochzeit Lena'],
        ['02', 'Antwort ohne Betreff', ['Delivered-To' => $tA, 'To' => $tA, 'Subject' => null] + $replyA, null, 'A Hochzeit Lena'],
        ['03', 'Antwort nur als HTML', ['Delivered-To' => $tA, 'To' => $tA, 'Content-Type' => 'text/html; charset=UTF-8'] + $replyA, '<p>Passt f&uuml;r uns.</p><blockquote>Hallo</blockquote>', 'A Hochzeit Lena'],
        ['04', 'Adresse vom Provider in Großbuchstaben umgeschrieben', ['Delivered-To' => mb_strtoupper($tA), 'To' => $tA] + $replyA, null, 'A Hochzeit Lena'],
        ['05', 'Absender in anderer Schreibweise (Lena@Example.TEST)', ['Delivered-To' => $tA, 'To' => $tA, 'From' => 'Lena <Lena@Example.TEST>'] + $replyA, null, 'A Hochzeit Lena'],
        ['06', 'Zweiter Fall desselben Kontakts (Antwort in Fall B)', ['Delivered-To' => $tB, 'To' => $tB, 'In-Reply-To' => $mB->email_message_id], null, 'B Familienshooting Lena'],
        ['07', 'Allen antworten, Fall-Adresse in To, weitere in Cc', ['Delivered-To' => $tA, 'To' => $tA, 'Cc' => 'max@example.test'] + $replyA, null, 'A Hochzeit Lena'],
        ['08', 'Zustellung doppelt (Provider-Replay, gleiche Message-ID)', ['Delivered-To' => $tA, 'To' => $tA, 'Message-ID' => '<replay-1@mail.example.test>'] + $replyA, null, 'A Hochzeit Lena'],
        ['09', 'Antwort von zweiter Adresse der Kundin', ['Delivered-To' => $tA, 'To' => $tA, 'From' => 'Lena <lena.privat@example.test>'] + $replyA, null, 'triage'],
        ['10', 'Partner antwortet (Kontakt am Fall, nicht im Thread)', ['Delivered-To' => $tA, 'To' => $tA, 'From' => 'Max <max@example.test>'] + $replyA, null, 'A Hochzeit Lena'],
        ['11', 'Plus-Adresse (lena+hochzeit@)', ['Delivered-To' => $tA, 'To' => $tA, 'From' => 'lena+hochzeit@example.test'] + $replyA, null, 'A Hochzeit Lena'],
        ['12', 'Fremder Kontakt schreibt an Fall-Adresse', ['Delivered-To' => $tA, 'To' => $tA, 'From' => 'erik@example.test'], null, 'triage'],
        ['13', 'Abwesenheitsnotiz (Auto-Submitted)', ['Delivered-To' => $tA, 'To' => $tA, 'Auto-Submitted' => 'auto-replied', 'Subject' => 'Abwesend: Eure Hochzeit'] + $replyA, "Ich bin bis 6.1. nicht im Büro.", 'ignoriert'],
        ['14', 'Abwesenheitsnotiz ohne Auto-Submitted, mit X-Autoreply', ['Delivered-To' => $tA, 'To' => $tA, 'X-Autoreply' => 'yes', 'Subject' => 'Automatische Antwort'] + $replyA, "Bin im Urlaub.", 'ignoriert'],
        ['15', 'Unzustellbar-Meldung (mailer-daemon)', ['Delivered-To' => $tA, 'To' => $tA, 'From' => 'MAILER-DAEMON@mail.example.test', 'Content-Type' => 'multipart/report; report-type=delivery-status; boundary=x'], "--x\r\nContent-Type: text/plain\r\n\r\nUndeliverable\r\n--x--", 'ignoriert'],
        ['16', 'Absenderdomain ohne DMARC-Policy (dmarc=none)', ['Delivered-To' => $tA, 'To' => $tA, 'Authentication-Results' => 'mx.'.inboundDomain().'; spf=pass; dkim=none; dmarc=none'] + $replyA, null, 'A Hochzeit Lena'],
        ['17', 'MX schreibt keinen Authentication-Results-Header', ['Delivered-To' => $tA, 'To' => $tA, 'Authentication-Results' => null] + $replyA, null, 'A Hochzeit Lena'],
        ['18', 'DMARC fail (gefälschter Absender)', ['Delivered-To' => $tA, 'To' => $tA, 'Authentication-Results' => 'mx.'.inboundDomain().'; spf=fail; dkim=fail; dmarc=fail'], null, 'triage'],
        ['19', 'Catch-all-Postfach setzt Delivered-To aufs Postfach, Fall-Adresse in X-Original-To', ['Delivered-To' => 'catchall@'.inboundDomain(), 'X-Original-To' => $tA, 'To' => $tA] + $replyA, null, 'A Hochzeit Lena'],
        ['20', 'Weitergeleitet an Catch-all (Fwd, neue Message-ID)', ['Delivered-To' => $catchAll, 'To' => $catchAll, 'Subject' => 'Fwd: Eure Hochzeit'], "---------- Weitergeleitete Nachricht ---------\r\nVon: Studio\r\n> Hallo, anbei die Infos.", 'A Hochzeit Lena'],
        ['21', 'Neue Mail an Catch-all, Kontakt mit genau einem Fall', ['Delivered-To' => $catchAll, 'To' => $catchAll, 'From' => 'jana@example.test', 'Subject' => 'Frage zum Ablauf'], null, 'D Hochzeit Jana'],
        ['22', 'Neue Mail an Catch-all, Kontakt mit zwei Fällen', ['Delivered-To' => $catchAll, 'To' => $catchAll, 'Subject' => 'Kurze Frage'], null, 'triage'],
        ['23', 'Antwort auf Angebots-/Automationsmail, Reply-To = Catch-all, In-Reply-To unbekannt', ['Delivered-To' => $catchAll, 'To' => $catchAll, 'From' => 'jana@example.test', 'In-Reply-To' => '<quote-mail@mailer.example.test>', 'Subject' => 'Re: Euer Angebot'], null, 'D Hochzeit Jana'],
        ['24', 'Antwort auf Angebotsmail, Reply-To = eigenes Studiopostfach', ['Delivered-To' => 'hallo@studio.example.test', 'To' => 'hallo@studio.example.test', 'From' => 'jana@example.test', 'Subject' => 'Re: Euer Angebot'], null, 'D Hochzeit Jana'],
        ['25', 'Alte Mail nach Secret-Rotation beantwortet', ['Delivered-To' => 't.'.$threadD->public_id.'.0000000000000000@'.inboundDomain(), 'From' => 'jana@example.test', 'In-Reply-To' => $mD->email_message_id], null, 'D Hochzeit Jana'],
        ['26', 'Antwort im Thread ohne Fall', ['Delivered-To' => $tNoCase, 'To' => $tNoCase, 'From' => 'erik@example.test'], null, 'triage'],
    ];

    $rows = [];
    $hitsNow = 0;
    $hitsProto = 0;

    foreach ($scenarios as [$key, $label, $headers, $body, $expected]) {
        $raw = spikeRaw($headers, $body ?? "Passt für uns.\r\n\r\nViele Grüße");
        try {
            $parsed = InboundMimeMessage::fromRaw($raw);
            $row = app(IngestInboundMessage::class)($parsed);
            $error = null;
        } catch (Throwable $e) {
            // Heute: der Poller meldet die Ausnahme, setzt Seen, die Mail ist weg.
            $row = null;
            $error = class_basename($e).': '.$e->getMessage();
            // Nur für die Prototyp-Spalte: der fehlende Import aus InboundMimeMessage.
            if (! class_exists('App\\Engagement\\Support\\PlainTextBody')) {
                class_alias(\App\Documents\Support\PlainTextBody::class, 'App\\Engagement\\Support\\PlainTextBody');
            }
            $parsed = InboundMimeMessage::fromRaw($raw);
        }
        if ($key === '08') {
            $row = app(IngestInboundMessage::class)($parsed);
            expect(InboundMessage::query()->where('message_id', '<replay-1@mail.example.test>')->count())->toBe(1);
        }

        $now = match (true) {
            $error !== null => 'Fehler, Mail verloren ('.$error.')',
            $row === null => 'abgewiesen',
            $row->state === InboundMessageState::Threaded => $row->thread?->case?->name ?? 'Thread ohne Fall',
            default => $row->state->value.' ('.$row->reason.')',
        };

        // Heute zählt nur "threaded" als Zuordnung; alles andere ist kein Fall.
        $nowCase = $row?->state === InboundMessageState::Threaded ? ($row->thread?->case?->name ?? 'triage') : 'triage';
        $hitNow = match ($expected) {
            'ignoriert' => $row?->state !== InboundMessageState::Threaded,
            default => $nowCase === $expected,
        };
        $proto = spikeProposedMatch($raw, $parsed, $secret);
        $hitProto = $proto === $expected;

        $hitsNow += (int) $hitNow;
        $hitsProto += (int) $hitProto;
        $rows[] = "| {$key} | {$label} | {$expected} | {$now} | ".($hitNow ? 'ja' : '**nein**')." | {$proto} | ".($hitProto ? 'ja' : '**nein**').' |';
    }

    $total = count($scenarios);
    $out = "| # | Fall | erwartet | heute | Treffer heute | Prototyp | Treffer Prototyp |\n|---|---|---|---|---|---|---|\n"
        .implode("\n", $rows)
        ."\n\nTreffer heute: {$hitsNow}/{$total} (".round(100 * $hitsNow / $total)." %). "
        ."Treffer Prototyp: {$hitsProto}/{$total} (".round(100 * $hitsProto / $total)." %).\n";

    file_put_contents(base_path('../../spikes/auric-139/results.md'), $out);
    fwrite(STDERR, "\n".$out);

    expect($total)->toBeGreaterThanOrEqual(20);
});

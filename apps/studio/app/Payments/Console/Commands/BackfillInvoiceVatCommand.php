<?php

namespace App\Payments\Console\Commands;

use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Payments\Models\Invoice;
use App\Payments\Support\InvoiceFigures;
use App\Payments\Support\MergeDataSnapshot;
use App\Quotes\Enums\QuoteStatus;
use App\Quotes\Models\Quote;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Throwable;

class BackfillInvoiceVatCommand extends Command
{
    protected $signature = 'invoices:backfill-vat {--write : Eindeutig abgeleitete USt-Werte in die Datenbank schreiben}';

    protected $description = 'Leitet vat_mode, vat_rate und vat_note für ausgestellte Bestandsrechnungen aus Snapshot, Angebot und Audit-Log ab';

    private int $resolvedCount = 0;

    private int $unresolvedCount = 0;

    private int $alreadyFilledCount = 0;

    public function handle(): int
    {
        $this->resolvedCount = 0;
        $this->unresolvedCount = 0;
        $this->alreadyFilledCount = 0;

        $write = (bool) $this->option('write');
        $previousTenant = config('tenancy.tenant_id');

        $tenants = StudioSettings::withoutGlobalScopes()->pluck('tenant_id')
            ->merge(Invoice::withoutGlobalScopes()->whereNull('imported_at')->distinct()->pluck('tenant_id'))
            ->filter()
            ->unique()
            ->sort()
            ->values();

        try {
            foreach ($tenants as $tenantId) {
                config(['tenancy.tenant_id' => (string) $tenantId]);
                $this->processTenant((string) $tenantId, $write);
            }
        } finally {
            config(['tenancy.tenant_id' => $previousTenant]);
        }

        $prefix = $write ? 'Geschrieben' : 'Probelauf (--write zum Speichern)';
        $verb = $write ? 'aktualisiert' : 'eindeutig';
        $this->line("{$prefix}: {$this->resolvedCount} {$verb}, {$this->unresolvedCount} offen (NULL), {$this->alreadyFilledCount} bereits gefüllt.");

        return self::SUCCESS;
    }

    private function processTenant(string $tenantId, bool $write): void
    {
        $settings = StudioSettings::withoutGlobalScopes()->where('tenant_id', $tenantId)->first();

        $auditRows = AuditLog::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('event', ['studio_settings.updated', 'payments.invoice.issued'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $vatLogs = $auditRows
            ->filter(fn (AuditLog $row) => $row->event === 'studio_settings.updated'
                && in_array($row->context['key'] ?? null, ['vat_mode', 'vat_rate', 'vat_note'], true))
            ->values();

        $issueBySubject = [];
        $issueByNumber = [];

        foreach ($auditRows->where('event', 'payments.invoice.issued') as $row) {
            if (is_string($row->subject) && $row->subject !== '') {
                $issueBySubject[$row->subject] ??= $row;
            }

            $number = $row->context['number'] ?? null;
            if (is_string($number) && $number !== '') {
                $issueByNumber[$number] ??= $row;
            }
        }

        $invoices = Invoice::query()
            ->own()
            ->where('tenant_id', $tenantId)
            ->with(['items.installment', 'installments.plan', 'installments.quote', 'case', 'creditNotes'])
            ->orderBy('id')
            ->get();

        foreach ($invoices as $invoice) {
            if ($invoice->vat_mode !== null) {
                if ($invoice->tax_lines === null && $invoice->installments->isNotEmpty()) {
                    $taxLines = $this->resolveTaxLines($invoice, $tenantId);

                    if ($taxLines !== null) {
                        if ($write) {
                            $updated = Invoice::withoutGlobalScopes()
                                ->where('tenant_id', $tenantId)
                                ->whereKey($invoice->id)
                                ->whereNull('tax_lines')
                                ->update(['tax_lines' => json_encode($taxLines, JSON_THROW_ON_ERROR)]);

                            if ($updated === 0) {
                                $this->alreadyFilledCount++;

                                continue;
                            }
                        }

                        $this->resolvedCount++;
                        $label = $write ? 'gesetzt' : 'würde setzen';
                        $this->line("{$label} [{$tenantId}] {$invoice->number}: tax_lines (".count($taxLines).' Steuersätze)');

                        continue;
                    }

                    if ($invoice->installments->contains(fn ($rate) => $rate->hasUnclearQuote())) {
                        $this->leaveNull($tenantId, $invoice->number, 'tax_lines offen (Angebotszuordnung der Rate unklar)');

                        continue;
                    }
                }

                $this->alreadyFilledCount++;

                continue;
            }

            if ($invoice->vat_rate !== null || $invoice->vat_note !== null) {
                $this->leaveNull($tenantId, $invoice->number, 'teilweise vorbefüllt (vat_mode fehlt)');

                continue;
            }

            $hasFreePositions = $invoice->items->whereNull('payment_installment_id')->isNotEmpty();
            $snapshot = $this->fromSnapshot($invoice, $tenantId, $hasFreePositions);
            $quote = $this->fromQuote($invoice, $tenantId, $hasFreePositions);
            // Pure installment invoices with an accepted quote are taxed from that quote (InvoiceFigures::forGross), never StudioSettings.
            $audit = ($hasFreePositions || $quote['state'] === 'absent')
                ? $this->fromAuditLogs($invoice, $settings, $vatLogs, $issueBySubject, $issueByNumber)
                : ['state' => 'absent'];
            $decision = $this->reconcile($invoice, $snapshot, $quote, $audit);

            if (! $decision['ok']) {
                $this->leaveNull($tenantId, $invoice->number, $decision['reason']);

                continue;
            }

            $tuple = $decision['tuple'];
            $sources = implode(', ', $decision['sources']);
            $payload = $tuple;

            if ($invoice->tax_lines === null && isset($decision['tax_lines']) && $decision['tax_lines'] !== []) {
                $payload['tax_lines'] = json_encode($decision['tax_lines'], JSON_THROW_ON_ERROR);
            }

            if ($write) {
                $updated = Invoice::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)
                    ->whereKey($invoice->id)
                    ->whereNull('vat_mode')
                    ->whereNull('vat_rate')
                    ->whereNull('vat_note')
                    ->update($payload);

                if ($updated === 0) {
                    $this->alreadyFilledCount++;

                    continue;
                }
            }

            $this->resolvedCount++;
            $label = $write ? 'gesetzt' : 'würde setzen';
            $note = $tuple['vat_note'] === null ? 'null' : json_encode($tuple['vat_note'], JSON_UNESCAPED_UNICODE);
            $this->line("{$label} [{$tenantId}] {$invoice->number}: vat_mode={$tuple['vat_mode']}, vat_rate={$tuple['vat_rate']}, vat_note={$note} ({$sources})");
        }
    }

    /**
     * @return array{state: 'absent'}|array{state: 'problem', reason: string}|array{state: 'partial', kind: string, reason: string}|array{state: 'resolved', tuple: array{vat_mode: string, vat_rate: int, vat_note: ?string}}
     */
    private function fromSnapshot(Invoice $invoice, string $tenantId, bool $hasFreePositions): array
    {
        $pdfPath = $invoice->pdf_path;

        if ($pdfPath !== null && preg_match('#^invoices/([^/]+)/#', $pdfPath, $match) === 1 && $match[1] !== $tenantId) {
            return ['state' => 'problem', 'reason' => 'Snapshot-Pfad gehört zu anderem Mandanten'];
        }

        $candidatePath = $pdfPath ?? "invoices/{$tenantId}/{$invoice->public_id}.pdf";
        $raw = $this->readSnapshotJson(MergeDataSnapshot::pathFor($candidatePath));

        if ($raw === null) {
            return ['state' => 'absent'];
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded) || ! is_array($decoded['invoice'] ?? null)) {
            return ['state' => 'problem', 'reason' => 'Snapshot-JSON ungültig'];
        }

        $snap = $decoded['invoice'];

        if (filled($snap['number'] ?? null) && (string) $snap['number'] !== $invoice->number) {
            return ['state' => 'problem', 'reason' => 'Rechnungsnummer im Snapshot weicht ab'];
        }

        $rateBp = $this->parsePercent((string) ($snap['vatRate'] ?? ''));

        if ($rateBp === null) {
            return ['state' => 'problem', 'reason' => 'Steuersatz im Snapshot nicht lesbar'];
        }

        $vatLineRates = [];
        foreach (is_array($snap['vatLines'] ?? null) ? $snap['vatLines'] : [] as $vatLine) {
            $parsed = $this->parsePercent((string) ($vatLine['rate'] ?? ''));

            if ($parsed === null) {
                return ['state' => 'problem', 'reason' => 'Steuerzeile im Snapshot nicht lesbar'];
            }

            $vatLineRates[] = $parsed;
        }

        $note = $this->normalizeNote($snap['vatNote'] ?? null);
        $hasPositiveRate = $rateBp > 0 || collect($vatLineRates)->contains(fn (int $rate) => $rate > 0);

        if ($note !== null && $hasPositiveRate) {
            return ['state' => 'problem', 'reason' => 'Snapshot enthält USt-Hinweis trotz Steuersatz > 0 %'];
        }

        if ($note !== null) {
            return ['state' => 'resolved', 'tuple' => ['vat_mode' => 'small_business', 'vat_rate' => 0, 'vat_note' => $note]];
        }

        if ($hasFreePositions) {
            $lines = is_array($snap['lines'] ?? null) ? array_values($snap['lines']) : [];
            $itemCount = $invoice->items->count();

            if ($itemCount > 0 && count($lines) >= $itemCount) {
                // InvoiceMergeData::positionLines() emits '' for item vatRate under small_business and '0 %' under standard 0 %.
                $lineRates = array_map(
                    fn (mixed $line): string => is_array($line) ? trim((string) ($line['vatRate'] ?? '')) : '',
                    array_slice($lines, 0, $itemCount),
                );

                if (collect($lineRates)->every(fn (string $value) => $value === '')) {
                    return ['state' => 'resolved', 'tuple' => ['vat_mode' => 'small_business', 'vat_rate' => 0, 'vat_note' => null]];
                }

                if (collect($lineRates)->contains(fn (string $value) => $value === '')) {
                    return ['state' => 'problem', 'reason' => 'inkonsistente Positions-Steuersätze im Snapshot'];
                }

                $defaultRates = [];
                foreach ($invoice->items->values() as $index => $item) {
                    if ($item->payment_installment_id !== null) {
                        $parts = array_map('trim', explode('/', $lineRates[$index]));
                        $parsedParts = array_map($this->parsePercent(...), $parts);

                        if (in_array(null, $parsedParts, true)) {
                            return ['state' => 'problem', 'reason' => 'Positions-Steuersatz im Snapshot nicht lesbar'];
                        }

                        if ($item->vat_rate !== null && (count($parsedParts) !== 1 || $parsedParts[0] !== (int) $item->vat_rate)) {
                            return ['state' => 'problem', 'reason' => 'Positions-Steuersatz widerspricht Snapshot'];
                        }

                        continue;
                    }

                    $parsed = $this->parsePercent($lineRates[$index]);

                    if ($parsed === null) {
                        return ['state' => 'problem', 'reason' => 'Positions-Steuersatz im Snapshot nicht lesbar'];
                    }

                    if ($item->vat_rate !== null && (int) $item->vat_rate !== $parsed) {
                        return ['state' => 'problem', 'reason' => 'Positions-Steuersatz widerspricht Snapshot'];
                    }

                    if ($item->vat_rate === null) {
                        $defaultRates[] = $parsed;
                    }
                }

                $defaultRates = array_values(array_unique($defaultRates));

                return match (count($defaultRates)) {
                    1 => ['state' => 'resolved', 'tuple' => ['vat_mode' => 'standard', 'vat_rate' => $defaultRates[0], 'vat_note' => null]],
                    0 => ['state' => 'partial', 'kind' => 'standard_without_default_rate', 'reason' => 'alle Positionen tragen eigene Steuersätze, Studio-Standardsatz nicht im Snapshot'],
                    default => ['state' => 'problem', 'reason' => 'mehrere abweichende Standardsätze im Snapshot'],
                };
            }

            if ($hasPositiveRate) {
                $allRates = array_values(array_unique([$rateBp, ...$vatLineRates]));

                if ($invoice->items->whereNull('payment_installment_id')->contains(fn ($item) => $item->vat_rate === null) && count($allRates) === 1) {
                    return ['state' => 'resolved', 'tuple' => ['vat_mode' => 'standard', 'vat_rate' => $rateBp, 'vat_note' => null]];
                }

                return ['state' => 'partial', 'kind' => 'standard_without_default_rate', 'reason' => 'Studio-Standardsatz nicht eindeutig aus Snapshot ableitbar'];
            }

            return ['state' => 'partial', 'kind' => 'zero_without_mode', 'reason' => '0 % ohne USt-Hinweis im Snapshot (small_business vs. standard 0 % mehrdeutig)'];
        }

        if ($hasPositiveRate) {
            return [
                'state' => 'resolved',
                'tuple' => ['vat_mode' => 'standard', 'vat_rate' => $rateBp, 'vat_note' => null],
                'observed_rates' => array_values(array_unique([$rateBp, ...$vatLineRates])),
            ];
        }

        return ['state' => 'partial', 'kind' => 'zero_without_mode', 'reason' => '0 % ohne USt-Hinweis im Snapshot (small_business vs. standard 0 % mehrdeutig)'];
    }

    /**
     * Explicit media fallback alongside documents: FallbackAdapter only wraps documents when DOCUMENTS_BUCKET is set.
     */
    private function readSnapshotJson(string $snapshotPath): ?string
    {
        foreach (['documents', 'media'] as $diskName) {
            try {
                $disk = Storage::disk($diskName);

                if ($disk->exists($snapshotPath)) {
                    $contents = $disk->get($snapshotPath);

                    if (is_string($contents) && $contents !== '') {
                        return $contents;
                    }
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return null;
    }

    /**
     * @return array{state: 'absent'}|array{state: 'problem', reason: string}|array{state: 'resolved', tuple: array{vat_mode: string, vat_rate: int, vat_note: ?string}, allowed_rates: list<int>}
     */
    private function fromQuote(Invoice $invoice, string $tenantId, bool $hasFreePositions): array
    {
        if ($hasFreePositions) {
            return ['state' => 'absent'];
        }

        $explicitIds = $invoice->installments->pluck('quote_id')
            ->filter()
            ->unique()
            ->values();

        if ($explicitIds->isNotEmpty()) {
            $quotes = Quote::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereNull('imported_at')
                ->whereIn('id', $explicitIds)
                ->with('items')
                ->get();

            if ($quotes->count() !== $explicitIds->count() || $quotes->contains(fn (Quote $quote) => $quote->vat_mode === null)) {
                return ['state' => 'problem', 'reason' => 'verknüpftes Angebot ohne eingefrorene USt'];
            }

            $tuples = $quotes->map(fn (Quote $quote) => $this->quoteTuple($quote))->unique()->values();

            return $tuples->count() === 1
                ? ['state' => 'resolved', 'tuple' => $tuples[0], 'allowed_rates' => $this->quoteAllowedRates($quotes)]
                : ['state' => 'problem', 'reason' => 'mehrere verknüpfte Angebote mit abweichender USt'];
        }

        if ($invoice->case_id === null) {
            return ['state' => 'absent'];
        }

        $eligible = Quote::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('imported_at')
            ->where('case_id', $invoice->case_id)
            ->where('status', QuoteStatus::Accepted)
            ->with('items')
            ->get()
            ->filter(fn (Quote $quote) => $quote->accepted_at === null || $quote->accepted_at->lte($invoice->issued_at))
            ->values();

        if ($eligible->isEmpty()) {
            return ['state' => 'absent'];
        }

        if ($eligible->contains(fn (Quote $quote) => $quote->vat_mode === null)) {
            return ['state' => 'problem', 'reason' => 'angenommenes Angebot ohne eingefrorene USt'];
        }

        $tuples = $eligible->map(fn (Quote $quote) => $this->quoteTuple($quote))->unique()->values();

        return $tuples->count() === 1
            ? ['state' => 'resolved', 'tuple' => $tuples[0], 'allowed_rates' => $this->quoteAllowedRates($eligible)]
            : ['state' => 'problem', 'reason' => 'mehrere angenommene Angebote mit abweichender USt ohne Raten-Zuordnung'];
    }

    /**
     * @param  Collection<int, AuditLog>  $vatLogs
     * @param  array<string, AuditLog>  $issueBySubject
     * @param  array<string, AuditLog>  $issueByNumber
     * @return array{state: 'absent'}|array{state: 'problem', reason: string}|array{state: 'resolved', tuple: array{vat_mode: string, vat_rate: int, vat_note: ?string}}
     */
    private function fromAuditLogs(
        Invoice $invoice,
        ?StudioSettings $settings,
        Collection $vatLogs,
        array $issueBySubject,
        array $issueByNumber,
    ): array {
        if ($settings === null || $vatLogs->isEmpty()) {
            return ['state' => 'absent'];
        }

        $current = [
            'vat_mode' => (string) $settings->vat_mode,
            'vat_rate' => (int) $settings->vat_rate,
            'vat_note' => $this->normalizeNote($settings->vat_note),
        ];

        $grouped = [
            'vat_mode' => collect(),
            'vat_rate' => collect(),
            'vat_note' => collect(),
        ];

        foreach ($vatLogs as $row) {
            $key = (string) $row->context['key'];
            if (! array_key_exists('old', $row->context) || ! array_key_exists('new', $row->context)) {
                return ['state' => 'problem', 'reason' => "unvollständiger Audit-Log-Eintrag für {$key}"];
            }

            $grouped[$key]->push($row);
        }

        foreach (['vat_mode', 'vat_rate', 'vat_note'] as $key) {
            $rows = $grouped[$key];
            if ($rows->isEmpty()) {
                continue;
            }

            for ($i = 0; $i < $rows->count() - 1; $i++) {
                if ($this->normalizeAuditValue($key, $rows[$i]->context['new']) !== $this->normalizeAuditValue($key, $rows[$i + 1]->context['old'])) {
                    return ['state' => 'problem', 'reason' => "inkonsistente Audit-Log-Kette für {$key}"];
                }
            }

            if ($this->normalizeAuditValue($key, $rows->last()->context['new']) !== $current[$key]) {
                return ['state' => 'problem', 'reason' => "Audit-Log für {$key} weicht von aktuellen StudioSettings ab"];
            }
        }

        $issueLog = $issueBySubject[$invoice->public_id] ?? null;

        if ($issueLog === null) {
            foreach ($invoice->installments as $installment) {
                if (isset($issueBySubject[$installment->public_id])) {
                    $issueLog = $issueBySubject[$installment->public_id];
                    break;
                }
            }
        }

        $issueLog ??= $issueByNumber[$invoice->number] ?? null;

        if ($issueLog !== null) {
            $tuple = $this->auditTupleAt($grouped, $current, $issueLog->created_at, $issueLog->id);

            return $tuple === null
                ? ['state' => 'problem', 'reason' => 'ungültige USt-Werte im Audit-Log']
                : ['state' => 'resolved', 'tuple' => $tuple];
        }

        $createdAt = $invoice->created_at ?? $invoice->issued_at;
        [$minAt, $maxAt] = $invoice->issued_at->lte($createdAt)
            ? [$invoice->issued_at, $createdAt]
            : [$createdAt, $invoice->issued_at];

        $atMin = $this->auditTupleAt($grouped, $current, $minAt, null);
        $atMax = $this->auditTupleAt($grouped, $current, $maxAt, null);

        if ($atMin === null || $atMax === null) {
            return ['state' => 'problem', 'reason' => 'ungültige USt-Werte im Audit-Log'];
        }

        if ($atMin !== $atMax) {
            return ['state' => 'problem', 'reason' => 'USt-Änderung zwischen Rechnungsdatum und Erstellung ohne Ausstellungs-Audit-Eintrag'];
        }

        return ['state' => 'resolved', 'tuple' => $atMin];
    }

    /**
     * @param  array<string, Collection<int, AuditLog>>  $grouped
     * @param  array{vat_mode: string, vat_rate: int, vat_note: ?string}  $current
     * @return array{vat_mode: string, vat_rate: int, vat_note: ?string}|null
     */
    private function auditTupleAt(array $grouped, array $current, CarbonInterface $at, ?int $auditId): ?array
    {
        $values = [];

        foreach (['vat_mode', 'vat_rate', 'vat_note'] as $key) {
            $rows = $grouped[$key];

            if ($rows->isEmpty()) {
                $values[$key] = $current[$key];

                continue;
            }

            if ($auditId === null && $rows->contains(fn (AuditLog $row) => $row->created_at->equalTo($at))) {
                return null;
            }

            $before = $rows->last(fn (AuditLog $row) => $row->created_at->lt($at)
                || ($row->created_at->equalTo($at) && $auditId !== null && $row->id <= $auditId));

            $values[$key] = $before !== null
                ? $this->normalizeAuditValue($key, $before->context['new'])
                : $this->normalizeAuditValue($key, $rows->first()->context['old']);
        }

        if (! in_array($values['vat_mode'], ['standard', 'small_business'], true) || ! is_int($values['vat_rate']) || $values['vat_rate'] < 0) {
            return null;
        }

        return $values['vat_mode'] === 'small_business'
            ? ['vat_mode' => 'small_business', 'vat_rate' => 0, 'vat_note' => $values['vat_note']]
            : ['vat_mode' => 'standard', 'vat_rate' => $values['vat_rate'], 'vat_note' => null];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $quote
     * @param  array<string, mixed>  $audit
     * @return array{ok: false, reason: string}|array{ok: true, tuple: array{vat_mode: string, vat_rate: int, vat_note: ?string}, sources: list<string>}
     */
    private function reconcile(Invoice $invoice, array $snapshot, array $quote, array $audit): array
    {
        foreach (['snapshot' => $snapshot, 'quote' => $quote, 'audit_logs' => $audit] as $source) {
            if ($source['state'] === 'problem') {
                return ['ok' => false, 'reason' => $source['reason']];
            }
        }

        $resolved = [];
        foreach (['snapshot' => $snapshot, 'quote' => $quote, 'audit_logs' => $audit] as $name => $source) {
            if ($source['state'] === 'resolved') {
                $resolved[$name] = $source['tuple'];
            }
        }

        if ($resolved === []) {
            return [
                'ok' => false,
                'reason' => $snapshot['state'] === 'partial'
                    ? $snapshot['reason']
                    : 'fehlende Quelle (kein Snapshot, kein Angebot, keine USt-Historie im Audit-Log)',
            ];
        }

        if (isset($resolved['snapshot'], $resolved['quote'])
            && $resolved['snapshot']['vat_mode'] === 'standard'
            && $resolved['quote']['vat_mode'] === 'standard'
            && $resolved['snapshot']['vat_note'] === null
            && $resolved['quote']['vat_note'] === null
            && isset($snapshot['observed_rates'], $quote['allowed_rates'])
            && array_diff($snapshot['observed_rates'], $quote['allowed_rates']) === []) {
            $resolved['snapshot'] = $resolved['quote'];
        }

        $first = reset($resolved);
        foreach ($resolved as $tuple) {
            if ($tuple !== $first) {
                $summary = collect($resolved)
                    ->map(fn (array $item, string $name) => "{$name}={$item['vat_mode']}/{$item['vat_rate']}")
                    ->implode(', ');

                return ['ok' => false, 'reason' => "Widerspruch zwischen Quellen ({$summary})"];
            }
        }

        $sources = array_keys($resolved);

        if ($snapshot['state'] === 'partial') {
            $compatible = match ($snapshot['kind']) {
                'zero_without_mode' => $first['vat_rate'] === 0 && $first['vat_note'] === null,
                'standard_without_default_rate' => $first['vat_mode'] === 'standard' && $first['vat_note'] === null,
                default => false,
            };

            if (! $compatible) {
                return ['ok' => false, 'reason' => 'Widerspruch zwischen teilweisem Snapshot und übrigen Quellen'];
            }

            array_unshift($sources, 'snapshot');
        }

        $taxLines = null;

        if ($invoice->installments->isNotEmpty()) {
            $probe = clone $invoice;
            $probe->vat_mode = $first['vat_mode'];
            $probe->vat_rate = $first['vat_rate'];
            $probe->vat_note = $first['vat_note'];

            $figures = InvoiceFigures::forInvoice($probe);
            if ($figures->gross !== $invoice->amount()) {
                return [
                    'ok' => false,
                    'reason' => "abgeleitete USt ergibt Brutto {$figures->gross} statt Rechnungsbetrag {$invoice->amount()}",
                ];
            }

            $taxLines = $this->snapshotTaxLines($invoice, (string) $invoice->tenant_id) ?? $figures->rates;
        }

        return ['ok' => true, 'tuple' => $first, 'sources' => $sources, 'tax_lines' => $taxLines];
    }

    /** @return list<array{rate: int, net: int, vat: int}>|null */
    private function resolveTaxLines(Invoice $invoice, string $tenantId): ?array
    {
        $fromSnapshot = $this->snapshotTaxLines($invoice, $tenantId);

        if ($fromSnapshot !== null) {
            return $fromSnapshot;
        }

        if ($invoice->installments->contains(fn ($rate) => $rate->hasUnclearQuote())) {
            return null;
        }

        $figures = InvoiceFigures::forInvoice($invoice);

        return $figures->gross === $invoice->amount() && count($figures->rates) > 1
            ? $figures->rates
            : null;
    }

    /** @return list<array{rate: int, net: int, vat: int}>|null */
    private function snapshotTaxLines(Invoice $invoice, string $tenantId): ?array
    {
        $pdfPath = $invoice->pdf_path;

        if ($pdfPath !== null && preg_match('#^invoices/([^/]+)/#', $pdfPath, $match) === 1 && $match[1] !== $tenantId) {
            return null;
        }

        $raw = $this->readSnapshotJson(MergeDataSnapshot::pathFor($pdfPath ?? "invoices/{$tenantId}/{$invoice->public_id}.pdf"));

        if ($raw === null) {
            return null;
        }

        $decoded = json_decode($raw, true);
        $snapLines = is_array($decoded['invoice']['vatLines'] ?? null) ? $decoded['invoice']['vatLines'] : [];

        if ($snapLines === []) {
            return null;
        }

        $lines = [];
        $sum = 0;

        foreach ($snapLines as $vatLine) {
            if (! is_array($vatLine)) {
                return null;
            }

            $rate = $this->parsePercent((string) ($vatLine['rate'] ?? ''));
            $net = $this->parseMoney((string) ($vatLine['net'] ?? ''));
            $vat = $this->parseMoney((string) ($vatLine['vat'] ?? ''));

            if ($rate === null || $net === null || $vat === null) {
                return null;
            }

            $lines[] = ['rate' => $rate, 'net' => $net, 'vat' => $vat];
            $sum += $net + $vat;
        }

        return $sum === $invoice->amount() ? $lines : null;
    }

    private function parseMoney(string $formatted): ?int
    {
        $clean = preg_replace('/[\s\x{00A0}€]+/u', '', $formatted);

        if ($clean === null || preg_match('/^([-−]?)(\d+(?:\.\d{3})*),(\d{2})$/u', $clean, $match) !== 1) {
            return null;
        }

        $sign = $match[1] !== '' ? -1 : 1;
        $euros = (int) str_replace('.', '', $match[2]);
        $cents = (int) $match[3];

        return $sign * ($euros * 100 + $cents);
    }

    /**
     * @param  Collection<int, Quote>  $quotes
     * @return list<int>
     */
    private function quoteAllowedRates(Collection $quotes): array
    {
        return $quotes
            ->flatMap(fn (Quote $quote) => [(int) $quote->vat_rate, ...array_column($quote->vatLines(), 'rate')])
            ->unique()
            ->values()
            ->all();
    }

    /** @return array{vat_mode: string, vat_rate: int, vat_note: ?string} */
    private function quoteTuple(Quote $quote): array
    {
        return $quote->vat_mode === 'small_business'
            ? ['vat_mode' => 'small_business', 'vat_rate' => 0, 'vat_note' => $this->normalizeNote($quote->vat_note)]
            : ['vat_mode' => 'standard', 'vat_rate' => (int) $quote->vat_rate, 'vat_note' => null];
    }

    private function normalizeAuditValue(string $key, mixed $value): string|int|null
    {
        return match ($key) {
            'vat_mode' => is_string($value) ? $value : null,
            'vat_rate' => is_int($value) || (is_string($value) && preg_match('/^\d+$/', $value) === 1) ? (int) $value : null,
            'vat_note' => $this->normalizeNote($value),
        };
    }

    private function normalizeNote(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return $value;
    }

    private function parsePercent(string $formatted): ?int
    {
        if (preg_match('/^\s*(\d+)(?:,(\d{1,2}))?\s*%\s*$/u', $formatted, $match) !== 1) {
            return null;
        }

        $whole = (int) $match[1] * 100;
        $fraction = isset($match[2]) && $match[2] !== '' ? (int) str_pad($match[2], 2, '0') : 0;

        return $whole + $fraction;
    }

    private function leaveNull(string $tenantId, string $number, string $reason): void
    {
        $this->unresolvedCount++;
        $this->line("offen [{$tenantId}] {$number}: {$reason}");
    }
}

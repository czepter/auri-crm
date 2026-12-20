<?php

namespace App\Automation\Data;

use App\Automation\Actions\FireAutomationRule;
use App\Automation\Enums\AutomationAction;
use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Models\AutomationRun;
use App\Models\StudioSettings;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One firing, as the rule's own history reads it. */
#[TypeScript]
class AutomationRunData extends Data
{
    public function __construct(
        public string $id,
        public string $firedAt,
        public string $anchorLabel,
        public string $status,
        public string $statusLabel,
        public ?string $draftUrl,
    ) {}

    public static function fromModel(AutomationRun $run): self
    {
        return new self(
            id: $run->public_id,
            firedAt: self::when($run->fired_at),
            anchorLabel: self::anchor($run),
            status: $run->status->value,
            statusLabel: match ($run->status) {
                AutomationRunStatus::Sent => $run->rule?->action === AutomationAction::Task ? 'Angelegt' : 'Gesendet',
                AutomationRunStatus::AwaitingApproval => 'Entwurf',
                AutomationRunStatus::Skipped => 'Übersprungen',
                AutomationRunStatus::Failed => 'Fehlgeschlagen',
                AutomationRunStatus::Pending => 'Offen',
            },
            draftUrl: $run->status === AutomationRunStatus::AwaitingApproval ? "/posteingang/entwuerfe/{$run->public_id}/senden" : null,
        );
    }

    /** "Heute 09:00", "Gestern 09:00" or "19.12. 09:00", on the studio's clock. */
    public static function when(CarbonInterface $at): string
    {
        $local = $at->copy()->setTimezone(StudioSettings::current()->localTimezone());

        return match (true) {
            $local->isToday() => 'Heute '.$local->format('H:i'),
            $local->isYesterday() => 'Gestern '.$local->format('H:i'),
            default => $local->format('d.m. H:i'),
        };
    }

    /** What it fired against, and — where it did not send — what stopped it. */
    private static function anchor(AutomationRun $run): string
    {
        $anchor = $run->anchorable;
        $name = $anchor === null ? '—' : (FireAutomationRule::projectOf($anchor)?->name ?? '—');

        return $run->error === null ? $name : "{$name} · {$run->error}";
    }
}

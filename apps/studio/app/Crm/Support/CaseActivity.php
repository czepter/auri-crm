<?php

namespace App\Crm\Support;

use App\Crm\Enums\StagePipeline;
use App\Crm\Models\ClientCase;
use App\Models\AuditLog;

/**
 * A project's audit rows as something a screen can render.
 *
 * The whitelist below is the point of this class. An audit row carries
 * ip_address, user_agent and a context whose contents vary per event and can
 * include contact identifiers — none of which belongs in a page prop. Returning
 * arrays rather than models means a column added to audit_logs later cannot
 * silently widen the payload.
 *
 * An event with no entry in lang/de/activity.php is dropped, not rendered raw:
 * the label map doubles as the allow-list.
 */
class CaseActivity
{
    /** Events whose subject is an invoice's public id. */
    private const INVOICE_EVENTS = ['payments.invoice.issued', 'payments.invoice.sent'];

    public static function for(ClientCase $project, int $limit = 25): array
    {
        return AuditLog::query()
            ->where('case_id', $project->id)
            ->with('actor:id,name')
            ->latest('created_at')
            ->limit($limit)
            ->get()
            ->filter(fn (AuditLog $log) => self::isShown($log))
            ->map(fn (AuditLog $log) => [
                'event' => $log->event,
                'label' => self::label($log),
                'at' => $log->context['occurred_at'] ?? $log->created_at->toIso8601String(),
                'actorName' => $log->actor?->name,
                'href' => in_array($log->event, self::INVOICE_EVENTS, true) && $log->subject !== null ? "/rechnungen/{$log->subject}" : null,
            ])
            ->values()
            ->all();
    }

    public static function isShown(AuditLog $log): bool
    {
        return trans()->has("activity.{$log->event}");
    }

    public static function label(AuditLog $log): string
    {
        // Rows logged before the number went into the context keep the bare label.
        if (in_array($log->event, self::INVOICE_EVENTS, true) && isset($log->context['number'])) {
            return __("activity.{$log->event}_numbered", ['number' => $log->context['number']]);
        }

        // Without the target, two moves on one day read as one move logged twice.
        return __("activity.{$log->event}", [
            'to' => app(CrmVocabulary::class)->byKey(
                str_starts_with($log->event, 'lead.') ? StagePipeline::Lead : StagePipeline::Project,
                $log->context['to'] ?? '',
            )?->name ?? $log->context['to'] ?? '',
        ]);
    }
}

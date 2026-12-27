<?php

namespace App\Crm\Support;

use App\Crm\Enums\StagePipeline;
use App\Crm\Models\ClientCase;
use App\Crm\Models\FormInstance;
use App\Crm\Models\Shoot;
use App\Models\AuditLog;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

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

    private const MONEY_PREFIXES = ['payments.invoice.', 'payment_plan.', 'payment_installment.', 'invoice.'];

    public static function for(ClientCase $project, bool $money = true, int $limit = 25): array
    {
        $logs = self::query($project, $money)
            ->with('actor:id,name')
            ->latest('created_at')
            ->limit($limit)
            ->get();
        $targets = self::targets($project, $logs);

        return $logs
            ->map(fn (AuditLog $log) => [
                'event' => $log->event,
                'label' => self::label($log, $targets[$log->id]['number'] ?? null),
                'at' => $log->context['occurred_at'] ?? $log->created_at->toIso8601String(),
                'actorName' => $log->actor?->name,
                'href' => in_array($log->event, self::INVOICE_EVENTS, true) && $log->subject !== null ? "/rechnungen/{$log->subject}" : null,
            ])
            ->values()
            ->all();
    }

    /** The project's rows that have a label and that the viewer may see. */
    public static function query(ClientCase $project, bool $money)
    {
        $events = collect(array_keys(trans('activity')))
            ->reject(fn (string $key) => Str::endsWith($key, ['_numbered', '_grouped', '.viewed']))
            ->when(! $money, fn (Collection $events) => $events->reject(fn (string $event) => Str::startsWith($event, self::MONEY_PREFIXES)));

        return AuditLog::query()
            ->where('case_id', $project->id)
            ->whereIn('event', $events->values()->all());
    }

    public static function isShown(AuditLog $log): bool
    {
        return trans()->has("activity.{$log->event}");
    }

    /**
     * The document number and the screen each row points at, loaded in one
     * batch per model. A target that no longer exists has no href.
     *
     * @param  Collection<int, AuditLog>  $logs
     * @return array<int, array{number: string|null, href: string|null}>
     */
    public static function targets(ClientCase $project, Collection $logs): array
    {
        $quoteId = fn (AuditLog $log) => $log->event === 'quote.revised' ? ($log->context['predecessor'] ?? null) : $log->subject;
        $subjects = fn (string $prefix) => $logs
            ->filter(fn (AuditLog $log) => str_starts_with($log->event, $prefix))
            ->pluck('subject')->filter()->unique()->values()->all();

        $quoteIds = $logs->filter(fn (AuditLog $log) => str_starts_with($log->event, 'quote.'))
            ->map($quoteId)->filter()->unique()->values()->all();
        $quotes = $quoteIds ? $project->quotes()->whereIn('public_id', $quoteIds)->pluck('number', 'public_id') : collect();

        $invoiceIds = $subjects('payments.invoice.');
        $rateIds = $subjects('payment_installment.');
        $invoiced = $invoiceIds || $rateIds ? $project->invoices()->with('installments')->get() : collect();
        $invoices = $invoiced->pluck('number', 'public_id');
        // Installment public id to the invoice that bills it.
        $rates = $invoiced->flatMap(fn ($invoice) => $invoice->installments->mapWithKeys(fn ($rate) => [$rate->public_id => $invoice]));

        $shootIds = $subjects('shoot.');
        $shoots = $shootIds ? Shoot::query()->whereIn('public_id', $shootIds)->pluck('public_id')->flip() : collect();

        $formIds = $subjects('form_instance.');
        $forms = $formIds ? FormInstance::query()->whereIn('public_id', $formIds)->pluck('public_id')->flip() : collect();

        $base = "/auftraege/{$project->public_id}";

        return $logs->mapWithKeys(function (AuditLog $log) use ($quoteId, $quotes, $invoices, $rates, $shoots, $forms, $base) {
            [$number, $href] = match (true) {
                str_starts_with($log->event, 'quote.') => $quotes->has($id = $quoteId($log) ?? '')
                    ? [$quotes[$id], "/angebote/{$id}"]
                    : [null, null],
                str_starts_with($log->event, 'payments.invoice.') => $invoices->has($log->subject ?? '')
                    ? [$invoices[$log->subject], "/rechnungen/{$log->subject}"]
                    : [null, null],
                str_starts_with($log->event, 'payment_installment.') => ($invoice = $rates->get($log->subject ?? ''))
                    ? [$invoice->number, "/rechnungen/{$invoice->public_id}"]
                    : [null, null],
                str_starts_with($log->event, 'shoot.') => [null, $shoots->has($log->subject ?? '') ? "{$base}/shootings" : null],
                str_starts_with($log->event, 'form_instance.') => [null, $forms->has($log->subject ?? '') ? "{$base}/frageboegen" : null],
                default => [null, null],
            };

            return [$log->id => ['number' => $log->context['number'] ?? $number, 'href' => $href]];
        })->all();
    }

    public static function label(AuditLog $log, ?string $number = null): string
    {
        $number ??= $log->context['number'] ?? null;

        $key = "activity.{$log->event}";

        // An api or older yes could be either side's, so it keeps the neutral line.
        if ($log->event === 'quote.accepted') {
            $key .= match ($log->context['via'] ?? null) {
                'staff' => '_studio',
                'api', null => '',
                default => '_client',
            };
        }

        if ($number !== null && trans()->has("{$key}_numbered")) {
            return __("{$key}_numbered", ['number' => $number]);
        }

        // Without the target, two moves on one day read as one move logged twice.
        return __($key, [
            'to' => app(CrmVocabulary::class)->byKey(
                str_starts_with($log->event, 'lead.') ? StagePipeline::Lead : StagePipeline::Project,
                $log->context['to'] ?? '',
            )?->name ?? $log->context['to'] ?? '',
        ]);
    }
}

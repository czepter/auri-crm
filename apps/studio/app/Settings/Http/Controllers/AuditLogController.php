<?php

namespace App\Settings\Http\Controllers;

use App\Automation\Models\WorkflowDefinition;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Documents\Models\DocumentTemplate;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\User;
use App\Settings\Actions\UpdateStudioSetting;
use App\Support\LiveUpdate;
use App\Support\SettingsAccessDeniedException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Read-only view of audit_logs for the owner. `context` is never sent: it can
 * carry personal data. The one exception is a settings change, where old and
 * new value are the whole point of the row. A workflow version number is
 * safe too: only `version` and `from` are read from its context. So are the
 * rule and workflow names of the AURIC-226 cutover.
 */
class AuditLogController extends Controller
{
    private const PER_PAGE = 50;

    /** One pair per client visit; reachable through the event filter. */
    private const NOISE = ['portal.link_issued', 'portal.link_consumed', 'portal.deep_link_used'];

    /** Hidden until asked for: every sign-in of every staff member. */
    private const LOGINS = ['staff.login.succeeded', 'staff.login.mfa_required'];

    public function index(Request $request): Response
    {
        if (auth('staff')->user()?->role !== StaffRole::Admin) {
            throw new SettingsAccessDeniedException;
        }

        $filters = $request->validate([
            'ereignis' => ['nullable', 'string'],
            'person' => ['nullable', 'string'],
            'von' => ['nullable', 'date_format:Y-m-d'],
            'bis' => ['nullable', 'date_format:Y-m-d'],
            'anmeldungen' => ['nullable', 'boolean'],
        ]);

        $zone = StudioSettings::current()->localTimezone();

        $logs = AuditLog::query()
            ->with('actor:id,name')
            ->when(
                $filters['ereignis'] ?? null,
                fn ($query, $event) => $query->where('event', $event),
                fn ($query) => $query->whereNotIn('event', $request->boolean('anmeldungen') ? self::NOISE : [...self::NOISE, ...self::LOGINS]),
            )
            ->when($filters['person'] ?? null, fn ($query, $person) => $query
                ->whereIn('actor_id', User::query()->where('public_id', $person)->select('id')))
            ->when($filters['von'] ?? null, fn ($query, $day) => $query
                ->where('created_at', '>=', Carbon::parse($day, $zone)->startOfDay()))
            ->when($filters['bis'] ?? null, fn ($query, $day) => $query
                ->where('created_at', '<=', Carbon::parse($day, $zone)->endOfDay()))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(self::PER_PAGE);

        $projects = ClientCase::query()->whereIn('id', $logs->pluck('case_id')->filter())->get()->keyBy('id');
        $contacts = Contact::query()->whereIn('public_id', $logs->pluck('subject')->filter())->get()->keyBy('public_id');

        $workflows = WorkflowDefinition::query()
            ->whereIn('public_id', $logs->filter(fn (AuditLog $log) => str_starts_with($log->event, 'workflow.'))->pluck('subject')->filter())
            ->pluck('name', 'public_id');

        return Inertia::render('Settings/AuditLog', [
            'entries' => LiveUpdate::live($logs->map(fn (AuditLog $log) => [
                'id' => $log->public_id,
                'at' => $log->created_at->toIso8601String(),
                'actor' => self::actor($log),
                'event' => $log->event,
                'label' => self::label($log->event),
                'detail' => match ($log->event) {
                    'studio_settings.updated' => self::settingsDetail($log->context ?? []),
                    'workflow.published', 'workflow.restored' => self::versionDetail($log->context ?? []),
                    'workflow.mode_changed' => self::modeDetail($log->context ?? []),
                    'workflow.draft_saved' => self::stepLines($log->context ?? []),
                    'automation.cutover_stopped' => array_map(fn (array $line) => "{$line['rule']} → {$line['workflow']}", $log->context['rules'] ?? []),
                    default => [],
                },
                'target' => match (true) {
                    str_starts_with($log->event, 'workflow.') && $workflows->has($log->subject) => [
                        'name' => $workflows[$log->subject],
                        'href' => "/workflows/{$log->subject}",
                    ],
                    $log->event === 'workflow.deleted' && isset($log->context['name']) => ['name' => $log->context['name'], 'href' => null],
                    $projects->has($log->case_id) => [
                        'name' => $projects[$log->case_id]->name,
                        'href' => "/auftraege/{$projects[$log->case_id]->public_id}",
                    ],
                    $contacts->has($log->subject) => [
                        'name' => $contacts[$log->subject]->name,
                        'href' => "/kontakte/{$contacts[$log->subject]->public_id}",
                    ],
                    default => null,
                },
            ])->all()),
            'nextCursor' => LiveUpdate::live($logs->nextCursor()?->encode()),
            'filters' => [
                'ereignis' => $filters['ereignis'] ?? '',
                'person' => $filters['person'] ?? '',
                'von' => $filters['von'] ?? '',
                'bis' => $filters['bis'] ?? '',
                'anmeldungen' => $request->boolean('anmeldungen'),
            ],
            'events' => LiveUpdate::live(AuditLog::query()->distinct()->pluck('event')
                ->map(fn (string $event) => ['value' => $event, 'label' => self::label($event)])
                ->sortBy('label')
                ->values()
                ->all()),
            'people' => LiveUpdate::live(User::query()->orderBy('name')->get(['public_id', 'name'])
                ->map(fn (User $user) => ['value' => $user->public_id, 'label' => $user->name])
                ->all()),
        ]);
    }

    /** AURIC-167: a change an agent made through the api surface says so. */
    private static function actor(AuditLog $log): ?string
    {
        if (($log->context['via'] ?? null) !== 'agent') {
            return $log->actor?->name;
        }

        return $log->actor === null ? 'Agent' : "{$log->actor->name} (Agent)";
    }

    /** A row written before its event was named here still shows something. */
    private static function label(string $event): string
    {
        return trans()->has("audit.{$event}") ? __("audit.{$event}") : $event;
    }

    /** @return list<string> */
    private static function versionDetail(array $context): array
    {
        return array_values(array_filter([
            isset($context['version']) ? __('audit.version', ['n' => (int) $context['version']]) : null,
            isset($context['from']) ? __('audit.restored_from', ['n' => (int) $context['from']]) : null,
            isset($context['mode']) ? __('audit.mode').': '.self::mode($context['mode']) : null,
            ...self::stepLines($context),
        ]));
    }

    /** @return list<string> */
    private static function modeDetail(array $context): array
    {
        return isset($context['old'], $context['new'])
            ? [self::mode($context['old']).' → '.self::mode($context['new'])]
            : [];
    }

    private static function mode(mixed $mode): string
    {
        return is_string($mode) && trans()->has("audit.modes.{$mode}") ? __("audit.modes.{$mode}") : self::value($mode);
    }

    /** @return list<string> */
    private static function stepLines(array $context): array
    {
        return array_map(function (array $step): string {
            $name = __('audit.steps.'.$step['kind']).' ('.__('audit.step', ['n' => (int) $step['position']]).')';
            $off = $step['off'] ?? null;
            $span = self::span($step['span'] ?? null);

            return $name.': '.match (true) {
                $off !== null => __($off[0] ? 'audit.step_off' : 'audit.step_on').' → '.__($off[1] ? 'audit.step_off' : 'audit.step_on'),
                $span !== null => $span,
                default => __('audit.step_'.$step['change']),
            };
        }, array_filter($context['steps'] ?? [], fn ($step) => is_array($step) && isset($step['kind'], $step['position'], $step['change']) && trans()->has('audit.steps.'.$step['kind'])));
    }

    private static function span(mixed $span): ?string
    {
        $part = fn (mixed $p): ?string => is_array($p) && is_int($p[0] ?? null) && is_string($p[1] ?? null) && trans()->has("audit.units.{$p[1]}")
            ? trans_choice("audit.units.{$p[1]}", $p[0], ['n' => $p[0]])
            : null;

        $was = $part($span[0] ?? null);
        $is = $part($span[1] ?? null);

        return $was !== null && $is !== null ? "{$was} → {$is}" : null;
    }

    /** @return list<string> */
    private static function settingsDetail(array $context): array
    {
        $changes = isset($context['key'])
            ? [$context['key'] => [$context['old'] ?? null, $context['new'] ?? null]]
            : ($context['changes'] ?? []);

        $lines = [];

        foreach ($context['keys'] ?? array_keys($changes) as $key) {
            $label = trans()->has("audit.fields.{$key}") ? __("audit.fields.{$key}") : $key;

            $lines[] = isset($changes[$key]) && ! in_array($key, UpdateStudioSetting::WORDING, true)
                ? "{$label}: ".self::value($changes[$key][0], $key).' → '.self::value($changes[$key][1], $key)
                : $label;
        }

        return $lines;
    }

    private static function value(mixed $value, string $key = ''): string
    {
        if (is_string($value) && str_ends_with($key, '_family') && $value !== '') {
            $value = DocumentTemplate::query()->where('family_id', $value)->orderByDesc('version')->value('name') ?? $value;
        }

        if (is_string($value) && strlen($value) > 4 && (preg_match('/iban|token|secret|_key$|password/i', $key) || preg_match('/^[A-Z]{2}\d{2}(\s?[A-Z0-9]{4}){2,7}\s?[A-Z0-9]{1,4}$/', $value))) {
            return '… '.substr($value, -4);
        }

        return match (true) {
            $value === null || $value === '' => '—',
            is_bool($value) => $value ? 'Ja' : 'Nein',
            is_string($value) && trans()->has("audit.values.{$value}") => __("audit.values.{$value}"),
            $value === [] => '—',
            is_array($value) && $key === 'retention_policy' => implode(', ', array_map(fn ($part) => __("audit.parts.{$part}"), $value)),
            is_array($value) && $key === 'working_days' => implode(', ', array_map(fn ($day) => ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'][$day - 1], $value)),
            is_array($value) => implode(', ', array_map(fn ($item) => self::value($item), $value)),
            default => Str::limit(strip_tags((string) $value), 60),
        };
    }
}

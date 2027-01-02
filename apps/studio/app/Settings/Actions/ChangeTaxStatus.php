<?php

namespace App\Settings\Actions;

use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Models\Invoice;
use App\Support\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Leaving § 19 UStG is dated and final: from 1 January (at the latest of next year), or
 * mid-year only when the studio itself confirms the turnover limit was passed.
 */
class ChangeTaxStatus
{
    public function __construct(private readonly UpdateStudioSetting $update) {}

    public function __invoke(string $mode, ?CarbonImmutable $from, ?User $actor, bool $limitExceeded = false): void
    {
        $settings = StudioSettings::query()->firstOrFail();

        if ($mode === $settings->vat_mode) {
            return;
        }

        if ($mode === 'small_business') {
            if ($settings->taxed_since !== null || Invoice::query()->own()->where('vat_mode', 'standard')->exists()) {
                throw ValidationException::withMessages(['vat_mode' => __('payments.smallBusinessNotAgain')]);
            }

            ($this->update)('vat_mode', $mode, $actor);
            // A § 19 price is the end price, and stays one after a later switch.
            ($this->update)('prices_include_vat', true, $actor);

            return;
        }

        // Dated once, the switch is final, also while it still lies ahead.
        if ($settings->taxed_since !== null) {
            if ($from?->isSameDay($settings->taxed_since)) {
                return;
            }

            throw ValidationException::withMessages(['vat_valid_from' => __('payments.taxSwitchDated', ['date' => $settings->taxed_since->format('d.m.Y')])]);
        }

        if ($from === null) {
            throw ValidationException::withMessages(['vat_valid_from' => __('validation.required', ['attribute' => 'Gültig ab'])]);
        }

        if (! $from->isSameDay($from->startOfYear()) && ! $limitExceeded) {
            throw ValidationException::withMessages(['vat_limit_exceeded' => __('payments.taxSwitchNeedsLimit')]);
        }

        $nextYear = now()->addYear()->startOfYear();

        if ($from->isAfter(now()) && ! $from->isSameDay($nextYear)) {
            throw ValidationException::withMessages(['vat_valid_from' => __('payments.taxSwitchTooFar', ['date' => $nextYear->format('d.m.Y')])]);
        }

        DB::transaction(fn () => StudioSettings::query()->lockForUpdate()->firstOrFail()
            ->update(['vat_mode' => $mode, 'taxed_since' => $from->toDateString()]));
        StudioSettings::forgetCurrent();
        AuditLogger::record(
            event: 'studio_settings.updated',
            actor: $actor,
            context: ['key' => 'vat_mode', 'old' => 'small_business', 'new' => $mode, 'taxed_since' => $from->toDateString(), 'limit_exceeded' => $limitExceeded],
            subject: $settings->public_id,
        );
    }
}

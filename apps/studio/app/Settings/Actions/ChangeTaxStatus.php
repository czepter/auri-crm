<?php

namespace App\Settings\Actions;

use App\Models\StudioSettings;
use App\Models\User;
use App\Payments\Models\Invoice;
use App\Support\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** Leaving § 19 UStG is dated and final. */
class ChangeTaxStatus
{
    public function __construct(private readonly UpdateStudioSetting $update) {}

    public function __invoke(string $mode, CarbonImmutable $from, ?User $actor): void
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

            return;
        }

        if ($from->isAfter(now())) {
            throw ValidationException::withMessages(['vat_valid_from' => __('validation.before_or_equal', ['attribute' => 'Gültig ab', 'date' => now()->format('d.m.Y')])]);
        }

        $settings->update(['vat_mode' => $mode, 'taxed_since' => $from->toDateString()]);
        StudioSettings::forgetCurrent();
        AuditLogger::record(
            event: 'studio_settings.updated',
            actor: $actor,
            context: ['key' => 'vat_mode', 'old' => 'small_business', 'new' => $mode, 'taxed_since' => $from->toDateString()],
            subject: $settings->public_id,
        );
    }
}

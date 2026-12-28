<?php

namespace App\Staff\Actions;

use App\Enums\StaffRole;
use App\Models\StudioSettings;
use App\Models\User;
use App\Notifications\NotificationService;
use App\Staff\Notifications\StudioSetupPending;
use App\Support\AuditLogger;

/**
 * The two-day nudge, run daily. Only ever fires once per studio —
 * onboarding_reminder_sent_at is a one-way flag, the same pattern
 * payment_installments.overdue_notified_at already uses.
 */
class RemindOnboarding
{
    public function __construct(
        private readonly NotificationService $notifications,
    ) {}

    public function __invoke(): int
    {
        $settings = StudioSettings::current();

        if ($settings->onboardingCompleted() || $settings->onboardingReminderSent()) {
            return 0;
        }

        $owner = User::query()->where('role', StaffRole::Admin)->oldest('created_at')->first();

        if ($owner === null || $owner->created_at->gt(now()->subDays(2))) {
            return 0;
        }

        $sentAt = now();
        $claimed = StudioSettings::query()
            ->whereKey($settings->id)
            ->whereNull('onboarding_completed_at')
            ->whereNull('onboarding_reminder_sent_at')
            ->update(['onboarding_reminder_sent_at' => $sentAt]);

        if ($claimed === 0) {
            return 0;
        }

        StudioSettings::forgetCurrent();

        AuditLogger::record(
            event: 'studio_settings.updated',
            actor: null,
            context: ['key' => 'onboarding_reminder_sent_at', 'old' => null, 'new' => $sentAt],
            subject: $settings->public_id,
        );

        $this->notifications->send($owner, new StudioSetupPending($owner->name));

        return 1;
    }
}

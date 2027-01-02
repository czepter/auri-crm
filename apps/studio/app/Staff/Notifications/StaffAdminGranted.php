<?php

namespace App\Staff\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Models\StudioSettings;
use App\Models\User;
use App\Notifications\Contracts\Transactional;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Notifies both sides when a staff member receives Admin permissions. */
class StaffAdminGranted extends Notification implements Transactional
{
    use AppliesStudioMailIdentity;

    public function __construct(
        private readonly User $by,
        private readonly User $to,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $studio = StudioSettings::current()->display_name ?? 'das Studio';

        $message = (new MailMessage)
            ->subject('Admin-Rechte erteilt')
            ->greeting("Hallo {$notifiable->name},");

        $message = $notifiable->is($this->to)
            ? $message
                ->line("{$this->by->name} hat dir Admin-Rechte für {$studio} gegeben. Damit verwaltest du Einstellungen, Team und Export.")
                ->action('Zum Studio', url('/'))
            : $message
                ->line("Du hast {$this->to->name} Admin-Rechte für {$studio} gegeben.");

        $message->viewData['address'] = 'du';

        return $this->appendStudioMailIdentity($message);
    }
}

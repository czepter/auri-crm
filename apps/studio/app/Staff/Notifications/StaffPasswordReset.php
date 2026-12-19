<?php

namespace App\Staff\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Notifications\Contracts\IgnoresClientMailSwitch;
use App\Notifications\Contracts\Transactional;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class StaffPasswordReset extends Notification implements IgnoresClientMailSwitch, Transactional
{
    use AppliesStudioMailIdentity;

    public function __construct(public readonly string $token) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = url(route('password.reset', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ], false));

        $message = (new MailMessage)
            ->subject('Passwort zurücksetzen')
            ->greeting("Hallo {$notifiable->name},")
            ->line('Mit diesem Link legst du ein neues Passwort für Auri CRM fest.')
            ->action('Neues Passwort festlegen', $url)
            ->line('Der Link gilt '.config('auth.passwords.users.expire').' Minuten.')
            ->line('Wenn du das nicht angefordert hast, kannst du diese E-Mail ignorieren.');

        // Staff are "du" whatever the studio says to its clients.
        $message->viewData['address'] = 'du';

        return $this->appendStudioMailIdentity($message);
    }
}

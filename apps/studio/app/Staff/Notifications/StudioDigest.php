<?php

namespace App\Staff\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Notifications\Contracts\Transactional;
use App\Notifications\Models\InAppNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

/**
 * What happened since the last one, in one mail. Transactional: the per-event
 * preferences were already applied when each row was written — suppressing
 * the digest by them a second time would silence exactly the events it exists
 * to carry.
 *
 * @param  Collection<int, InAppNotification>  $rows
 */
class StudioDigest extends Notification implements Transactional
{
    use AppliesStudioMailIdentity;

    public function __construct(private readonly Collection $rows) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('Zusammenfassung — '.$this->rows->count().' Ereignisse')
            ->greeting("Hallo {$notifiable->name},");

        foreach ($this->rows as $row) {
            $title = $row->data['title'] ?? $row->data['gallery_title'] ?? class_basename($row->type);
            $body = $row->data['body'] ?? $row->data['gallery_title'] ?? '';
            $message->line($body !== '' ? "{$title}: {$body}" : (string) $title);
        }

        $message->action('Im Studio ansehen', url('/benachrichtigungen'));

        $message->viewData['address'] = 'du';

        return $this->appendStudioMailIdentity($message);
    }
}

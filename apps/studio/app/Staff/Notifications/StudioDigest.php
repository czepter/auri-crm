<?php

namespace App\Staff\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Gallery\Notifications\AssetCommented;
use App\Gallery\Notifications\AssetFavorited;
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

        $favorites = [];
        $other = [];

        foreach ($this->rows as $row) {
            if ($row->type === AssetFavorited::class) {
                $key = (string) ($row->data['gallery_public_id'] ?? $row->data['gallery_title'] ?? 'gallery');
                $label = (string) ($row->data['gallery_title'] ?? $row->data['body'] ?? 'Galerie');
                $favorites[$key] = [
                    'label' => $label,
                    'count' => ($favorites[$key]['count'] ?? 0) + 1,
                ];

                continue;
            }

            $other[] = $row;
        }

        foreach ($favorites as $group) {
            $prefix = $group['count'] === 1 ? 'Neuer Favorit' : "{$group['count']} neue Favoriten";
            $message->line("{$prefix}: {$group['label']}");
        }

        foreach ($other as $row) {
            $title = $row->data['title'] ?? match ($row->type) {
                AssetCommented::class => 'Neuer Kommentar',
                default => class_basename($row->type),
            };
            $body = (string) ($row->data['body'] ?? $row->data['gallery_title'] ?? '');
            $message->line($body !== '' && $body !== $title ? "{$title}: {$body}" : (string) $title);
        }

        $message->action('Im Studio ansehen', url('/benachrichtigungen'));

        $message->viewData['address'] = 'du';

        return $this->appendStudioMailIdentity($message);
    }
}

<?php

namespace App\Staff\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Models\User;
use App\Notifications\Contracts\ReportsDeliveryFailure;
use App\Notifications\Contracts\Transactional;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * What happened since the last one, in one mail. Transactional: the per-event
 * preferences were already applied when each row was written — suppressing
 * the digest by them a second time would silence exactly the events it exists
 * to carry.
 *
 * Carries pre-aggregated scalar lines rather than an Eloquent collection so
 * queue serialization and mail rendering stay bounded regardless of event volume.
 */
class StudioDigest extends Notification implements ReportsDeliveryFailure, Transactional
{
    use AppliesStudioMailIdentity;

    /** @param  list<string>  $lines */
    public function __construct(
        private readonly int $totalCount,
        private readonly array $lines,
        private readonly ?int $userId = null,
        private readonly ?string $previousSentAt = null,
        private readonly ?string $claimedSentAt = null,
    ) {}

    public function deliveryFailed(): void
    {
        if ($this->userId === null || $this->claimedSentAt === null) {
            return;
        }

        User::query()
            ->whereKey($this->userId)
            ->where('digest_sent_at', $this->claimedSentAt)
            ->update(['digest_sent_at' => $this->previousSentAt]);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('Zusammenfassung — '.$this->totalCount.' Ereignisse')
            ->greeting("Hallo {$notifiable->name},");

        foreach ($this->lines as $line) {
            $message->line(preg_replace('/\R+/u', ' ', $line) ?? $line);
        }

        $message->action('Im Studio ansehen', url('/benachrichtigungen'));

        $message->viewData['address'] = 'du';
        $message->viewData['plainIntroLines'] = true;

        return $this->appendStudioMailIdentity($message);
    }
}

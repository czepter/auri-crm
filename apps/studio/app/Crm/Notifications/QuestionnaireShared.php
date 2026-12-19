<?php

namespace App\Crm\Notifications;

use App\Concerns\AppliesStudioMailIdentity;
use App\Crm\Concerns\WritesComposedMail;
use App\Crm\Data\IssuedDeepLink;
use App\Crm\Models\FormInstance;
use App\Models\StudioSettings;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Not Transactional: news about the booking, which preferences and the unsubscribe may hold. */
class QuestionnaireShared extends Notification
{
    use AppliesStudioMailIdentity;
    use WritesComposedMail;

    public function __construct(
        private readonly FormInstance $form,
        private readonly IssuedDeepLink $link,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $case = $this->form->case;
        $for = [
            'sie' => 'Sie',
            'du' => 'dich',
            'ihr' => 'euch',
        ][StudioSettings::current()->clientAddress($case->contacts()->count())];

        $message = (new MailMessage)
            ->subject("Fragebogen: {$this->form->name}")
            ->greeting("Hallo {$notifiable->name},")
            ->line("für {$case->name} liegt ein Fragebogen für {$for} bereit: {$this->form->name}.")
            ->line('Vielen Dank vorab.')
            ->action('Fragebogen ausfüllen', $this->link->url)
            ->line($this->link->validityLine());

        return $this->appendStudioMailIdentity($this->appendUnsubscribe($message, $notifiable));
    }
}

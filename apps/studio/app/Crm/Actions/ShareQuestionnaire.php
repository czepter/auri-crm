<?php

namespace App\Crm\Actions;

use App\Crm\Enums\DeepLinkTarget;
use App\Crm\Models\FormInstance;
use App\Crm\Notifications\QuestionnaireShared;
use App\Models\StudioSettings;
use App\Notifications\NotificationService;

/** Opens a questionnaire in the portal; the first share mails the primary contact its link. */
class ShareQuestionnaire
{
    public function __construct(
        private readonly IssueClientDeepLink $issueLink,
        private readonly NotificationService $notifications,
    ) {}

    public function __invoke(FormInstance $formInstance, bool $shared): void
    {
        $firstShare = $shared && ! $formInstance->isShared();

        $formInstance->forceFill(['shared_at' => $shared ? now() : null])->save();

        $contact = $formInstance->case->primaryContact();

        if ($firstShare && filled($contact?->email) && StudioSettings::current()->mail_clients_enabled) {
            $link = ($this->issueLink)($contact, $formInstance->case, DeepLinkTarget::Questionnaire, $formInstance->public_id);

            $this->notifications->send($contact, new QuestionnaireShared($formInstance, $link));
        }
    }
}

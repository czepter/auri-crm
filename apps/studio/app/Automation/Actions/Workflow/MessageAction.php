<?php

namespace App\Automation\Actions\Workflow;

use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Notifications\AutomationReminder;
use App\Automation\Support\WorkflowAction;
use App\Automation\Support\WorkflowPlaceholders;
use App\Automation\Support\WorkflowStep;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Models\StudioSettings;
use App\Notifications\NotificationService;
use App\Notifications\Support\NotificationPreferences;
use App\Support\DraftImprover;
use Illuminate\Support\Collection;

/**
 * Only mail: the interpreter skips every other channel for want of consent
 * before a handler runs.
 */
class MessageAction implements WorkflowAction
{
    // Until #851 the standard templates typed the greeting into the body; copies seeded then still carry it.
    private const TYPED_GREETINGS = ["Hallo {Vorname},\n\n", "Guten Tag {Vorname} {Nachname},\n\n"];

    // AURIC-335: the standard templates' requests for a reply, dropped while no reply reaches the studio. A studio's own wording stays.
    private const REPLY_REQUESTS = [
        ' Antwortet einfach auf diese Mail, dann finden wir einen passenden Tag.',
        ' Antworten Sie einfach auf diese Mail, dann finden wir einen passenden Tag.',
        ' Wenn ihr ihn noch nutzen möchtet, antwortet einfach auf diese Mail.',
        ' Wenn Sie ihn noch nutzen möchten, antworten Sie einfach auf diese Mail.',
        ' Wenn ihr Lust auf ein Paarshooting habt, antwortet einfach auf diese Mail.',
        ' Wenn Sie Lust auf ein Paarshooting haben, antworten Sie einfach auf diese Mail.',
    ];

    public function __construct(
        private readonly WorkflowPlaceholders $placeholders,
        private readonly NotificationPreferences $preferences,
        private readonly NotificationService $notifications,
        private readonly DraftImprover $improve,
    ) {}

    public function missingFacts(array $params, ClientCase $case): array
    {
        $recipients = $this->recipients($case);
        $addressee = $this->addressee($case, $recipients);

        [, $missingSubject] = $this->placeholders->fill($params['subject'] ?? '', $case, $addressee);
        [, $missingBody] = $this->placeholders->fill(self::withoutTypedGreeting($params['body']), $case, $addressee);

        return array_values(array_unique([
            ...(trim($params['subject'] ?? '') === '' ? ['subject'] : []),
            ...$missingSubject,
            ...$missingBody,
        ]));
    }

    public function run(array $params, WorkflowStep $step): WorkflowStepResult
    {
        $case = $step->case;
        // Before the facts go in: the provider only ever sees the template.
        if ($params['ai'] ?? false) {
            $step->note->ai = ($this->improve)($step->run->tenant_id, $params['body']);
            $params['body'] = $step->note->ai->text;
        }

        ['subject' => $subject, 'body' => $body, 'recipients' => $recipients, 'missing' => $missing] = $this->write($params, $case);

        if (! $step->send) {
            WorkflowDraft::query()->firstOrCreate(['effect_key' => $step->effectKey], [
                'workflow_run_id' => $step->run->id,
                'case_id' => $case->id,
                'node_id' => $step->nodeId,
                'channel' => 'mail',
                'subject' => $subject,
                'body' => $body,
                'contact_ids' => $recipients->pluck('id')->all(),
                'missing' => $missing,
                'ai_used' => $step->note->ai?->aiUsed ?? false,
                'ai_notice' => $step->note->ai?->notice,
            ]);

            return WorkflowStepResult::Draft;
        }

        foreach ($recipients as $contact) {
            $this->notifications->send($contact, new AutomationReminder($subject, $body));
        }

        return WorkflowStepResult::Sent;
    }

    /**
     * The mail as the case stands now: also what a stale draft is written anew from.
     *
     * @return array{subject: string, body: string, recipients: Collection<int, Contact>, missing: list<string>}
     */
    public function write(array $params, ClientCase $case): array
    {
        $recipients = $this->recipients($case);
        $addressee = $this->addressee($case, $recipients);

        [$subject, $missingSubject] = $this->placeholders->fill($params['subject'] ?? '', $case, $addressee);
        [$body, $missingBody] = $this->placeholders->fill(self::withoutTypedGreeting($params['body']), $case, $addressee);

        if (StudioSettings::current()->replyAddress() === null) {
            $body = str_replace(self::REPLY_REQUESTS, '', $body);
        }

        return [
            'subject' => $subject,
            'body' => $this->compose($body, $recipients, ! str_contains($params['body'], '{Signatur}')),
            'recipients' => $recipients,
            'missing' => array_values(array_unique([...$missingSubject, ...$missingBody])),
        ];
    }

    public static function withoutTypedGreeting(string $body): string
    {
        foreach (self::TYPED_GREETINGS as $greeting) {
            if (str_starts_with($body, $greeting)) {
                return substr($body, strlen($greeting));
            }
        }

        return $body;
    }

    /** @return Collection<int, Contact> */
    private function recipients(ClientCase $case): Collection
    {
        return $case->contacts()->whereNotNull('email')->get()
            ->reject(fn (Contact $contact) => $this->preferences->unsubscribed($contact))
            ->values();
    }

    /** @param  Collection<int, Contact>  $recipients */
    private function addressee(ClientCase $case, Collection $recipients): ?Contact
    {
        $primary = $case->primaryContact();

        return $recipients->first(fn (Contact $contact) => $contact->is($primary)) ?? $recipients->first();
    }

    /** @param  Collection<int, Contact>  $recipients */
    private function compose(string $body, Collection $recipients, bool $close): string
    {
        return self::greeting($recipients)."\n\n".$body.($close ? "\n\n".WorkflowPlaceholders::closing() : '');
    }

    /** @param  Collection<int, Contact>  $recipients */
    public static function greeting(Collection $recipients): string
    {
        return StudioSettings::current()->clientAddress($recipients->count()) === 'sie'
            ? 'Guten Tag '.$recipients->pluck('name')->join(' und ').','
            : 'Hallo '.$recipients->map(fn (Contact $contact) => explode(' ', trim($contact->name), 2)[0])->join(' und ').',';
    }
}

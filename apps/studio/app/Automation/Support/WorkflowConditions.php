<?php

namespace App\Automation\Support;

use App\Automation\Enums\AutomationCondition;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Enums\WorkflowEventType;
use App\Gallery\Models\Gallery;
use App\Models\StudioSettings;
use App\Models\WorkflowEvent;
use App\Notifications\Support\NotificationPreferences;
use App\Quotes\Enums\QuoteStatus;
use Carbon\CarbonInterface;

/**
 * Evaluates a branch's rules when the run reaches it, never earlier.
 * null means a rule could not be answered; the run then stops instead of
 * guessing a side.
 */
class WorkflowConditions
{
    public function __construct(
        private readonly AutomationConditions $conditions,
        private readonly NotificationPreferences $preferences,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $rules
     * @param  CarbonInterface|null  $since  when the run started; a trigger filter has none, so a reply cannot be asked there
     */
    public function holds(string $match, array $rules, ClientCase $case, ?CarbonInterface $since = null): ?bool
    {
        $results = array_map(fn (array $rule) => $this->rule($rule, $case, $since), $rules);

        if (in_array(null, $results, true)) {
            return null;
        }

        return $match === 'all' ? ! in_array(false, $results, true) : in_array(true, $results, true);
    }

    /** The first reply since $since: a customer message, or a note that settled the matter. */
    public function reply(ClientCase $case, CarbonInterface $since): ?WorkflowEventType
    {
        return WorkflowEvent::query()
            ->where('case_id', $case->id)
            ->whereIn('type', [WorkflowEventType::MessageReceived, WorkflowEventType::CaseSettled])
            ->where('occurred_at', '>=', $since)
            ->orderBy('occurred_at')
            ->first()
            ?->type;
    }

    /** @param  array<string, mixed>  $rule */
    private function rule(array $rule, ClientCase $case, ?CarbonInterface $since): ?bool
    {
        $value = match ($rule['condition']) {
            'customer_replied' => $since === null ? null : $this->reply($case, $since) !== null,
            'appointment_exists' => $this->appointment($case, fn () => true),
            'appointment_past' => $this->appointment($case, fn (CarbonInterface $date) => $date->toDateString() < now(StudioSettings::current()->localTimezone())->toDateString()),
            'quote_accepted' => $case->quotes()->own()->where('status', QuoteStatus::Accepted)->exists(),
            'payment_open' => $this->conditions->holds(AutomationCondition::PaymentOpen, $case),
            'questionnaire_open' => $this->conditions->holds(AutomationCondition::QuestionnaireOpen, $case),
            'gallery_published' => $case->galleries()->with('currentVersion')->get()
                ->contains(fn (Gallery $gallery) => in_array($gallery->lifecycle(), ['published', 'expired'], true)),
            'care_mail_allowed' => $this->careMail($case),
            'project_type' => in_array($case->type?->key, $rule['values'], true),
            default => null,
        };

        return $value === null || ! array_key_exists('is', $rule) ? $value : $value === $rule['is'];
    }

    /**
     * The primary shoot's date, asked $question. No shoot or a cancelled
     * one is a firm no; a shoot without a date cannot be answered.
     *
     * @param  callable(CarbonInterface): bool  $question
     */
    private function appointment(ClientCase $case, callable $question): ?bool
    {
        $shoot = $case->primaryShoot;

        if ($shoot === null) {
            return $case->shoots()->exists() ? null : false;
        }

        if ($shoot->isCancelled()) {
            return false;
        }

        return $shoot->date === null ? null : $question($shoot->date);
    }

    /**
     * Unsubscribed is a firm no. Anything else needs the consent setting and
     * the stored opt-in of WF-9 (AURIC-149), which do not exist yet, so it
     * cannot be answered.
     */
    private function careMail(ClientCase $case): ?bool
    {
        $contacts = $case->contacts()->whereNotNull('email')->get();

        if ($contacts->isNotEmpty() && $contacts->every(fn (Contact $contact) => $this->preferences->unsubscribed($contact))) {
            return false;
        }

        return null;
    }
}

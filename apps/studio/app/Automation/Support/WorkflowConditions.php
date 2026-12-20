<?php

namespace App\Automation\Support;

use App\Automation\Enums\AutomationCondition;
use App\Automation\Models\WorkflowRun;
use App\Crm\Enums\ConsentPurpose;
use App\Crm\Enums\ConsentStatus;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\ContactConsent;
use App\Engagement\Models\Message;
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
        private readonly WishDateCalendar $calendar,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $rules
     * @param  CarbonInterface|null  $since  when the run started; a trigger filter has none, so a reply cannot be asked there
     */
    public function holds(string $match, array $rules, ClientCase $case, ?CarbonInterface $since = null, ?WorkflowRun $run = null): ?bool
    {
        $results = array_map(fn (array $rule) => $this->rule($rule, $case, $since, $run), $rules);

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
    private function rule(array $rule, ClientCase $case, ?CarbonInterface $since, ?WorkflowRun $run): ?bool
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
            'wish_date_known' => $this->calendar->status($case) !== 'unknown',
            'calendar_free' => $this->calendarIs($case, 'free'),
            'calendar_conflict' => $this->calendarIs($case, 'conflict'),
            'short_notice' => $this->calendar->shortNotice($case),
            'contact_within_days' => $this->contactWithin($case, $rule['days']),
            'review_marked' => $case->review_marked_at !== null,
            'care_mail_allowed' => $this->careMailAllowed($case),
            'sales_opt_in' => $this->salesAllowed($case),
            'project_type' => in_array($case->type?->key, $rule['values'], true),
            'voucher_open' => $case->voucher?->isOpen() === true,
            'first_occurrence' => $run?->occurrence === null ? null : $run->occurrence === 1,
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

    /** A message either way in the case's threads; a scheduled one counts once it is due. */
    private function contactWithin(ClientCase $case, int $days): bool
    {
        return Message::query()
            ->whereHas('thread', fn ($query) => $query->where('case_id', $case->id))
            ->whereRaw('coalesce(scheduled_for, created_at) between ? and ?', [now()->subDays($days), now()])
            ->exists();
    }

    private function calendarIs(ClientCase $case, string $status): ?bool
    {
        $actual = $this->calendar->status($case);

        return $actual === 'unknown' ? null : $actual === $status;
    }

    /**
     * AURIC-149: every contact with an address must allow it, so one partner's
     * objection holds back the mail to both. Opt-out studios rest on
     * legitimate interest; opt-in studios need a stored consent.
     */
    public function careMailAllowed(ClientCase $case): bool
    {
        $optIn = StudioSettings::current()->care_mail_basis !== 'opt_out';

        return $this->everyContact($case, fn (?ContactConsent $care) => $optIn
            ? $care?->status === ConsentStatus::Granted
            : $care?->status !== ConsentStatus::Objected, ConsentPurpose::Care);
    }

    /** Selling needs opt-in from every contact with an address, whatever the studio's basis. */
    public function salesAllowed(ClientCase $case): bool
    {
        return $this->everyContact($case, fn (?ContactConsent $sales) => $sales?->status === ConsentStatus::Granted, ConsentPurpose::Sales);
    }

    /** @param  callable(?ContactConsent): bool  $allows */
    private function everyContact(ClientCase $case, callable $allows, ConsentPurpose $purpose): bool
    {
        $contacts = $case->contacts()->whereNotNull('email')->get();

        return $contacts->isNotEmpty() && $contacts->every(
            fn (Contact $contact) => ! $this->preferences->unsubscribed($contact) && $allows($contact->consent($purpose)),
        );
    }
}

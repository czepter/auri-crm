<?php

namespace App\Automation\Support;

use App\Automation\Enums\AutomationCondition;
use App\Crm\Enums\TaskAudience;
use App\Crm\Models\ClientCase;
use App\Engagement\Models\Message;
use App\Gallery\Models\GalleryView;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\PaymentInstallment;
use App\Quotes\Enums\QuoteStatus;

/**
 * E-15: whether a rule's one condition holds for the project it is about to
 * fire against. Each is a question over state that already exists — no
 * expression language, and another case arrives as another arm.
 *
 * A rule without a condition always holds: the check is an addition to E-08,
 * never a new hurdle in front of the rules that already ran.
 */
class AutomationConditions
{
    public function holds(?AutomationCondition $condition, ?ClientCase $project): bool
    {
        if ($condition === null) {
            return true;
        }

        if ($project === null) {
            return false;
        }

        return match ($condition) {
            AutomationCondition::PaymentOpen => $project->paymentPlan
                ?->installments()
                ->whereNull('cancelled_at')
                ->where('status', '!=', PaymentInstallmentStatus::Paid)
                ->with(['invoice.items', 'invoice.creditNotes', 'invoice.installments'])
                ->get()
                ->contains(fn (PaymentInstallment $row) => $row->openAmountAfterCredits() > 0) ?? false,

            AutomationCondition::QuestionnaireOpen => $project->tasks()
                ->open()
                ->where('audience', TaskAudience::Client)
                ->exists(),

            // Published and never opened. GalleryView is folded to one row
            // per visitor per day (C-21), so "no row at all" is the only
            // reading of "nobody has looked".
            AutomationCondition::GalleryUnopened => $project->galleries()
                ->whereHas('currentVersion')
                ->whereNotIn('id', GalleryView::query()->select('gallery_id'))
                ->exists(),

            AutomationCondition::QuoteUnanswered => $this->quoteUnanswered($project),
        };
    }

    /** An accepted or superseded quote is no longer Sent. */
    private function quoteUnanswered(ClientCase $project): bool
    {
        $sentAt = $project->quotes()->own()->where('status', QuoteStatus::Sent)->max('sent_at');

        return $sentAt !== null && ! Message::query()
            ->whereNotNull('contact_id')
            ->where('created_at', '>', $sentAt)
            ->whereRelation('thread', 'case_id', $project->id)
            ->exists();
    }
}

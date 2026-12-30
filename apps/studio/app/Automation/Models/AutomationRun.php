<?php

namespace App\Automation\Models;

use App\Automation\Enums\AutomationRunStatus;
use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Enums\Capability;
use App\Gallery\Models\Gallery;
use App\Models\User;
use App\Payments\Enums\PaymentInstallmentStatus;
use App\Payments\Models\PaymentInstallment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A client mail waiting for the studio: DraftPaymentReminders writes it, the
 * Posteingang sends or discards it. Rows with a rule id are the history of the
 * removed rules (AURIC-226); those with OVERDUE were sent to nobody.
 */
class AutomationRun extends Model
{
    use BelongsToTenant;
    use HasPublicId;

    public const OVERDUE = 'cutover_overdue';

    protected $fillable = [
        'anchorable_type',
        'anchorable_id',
        'idempotency_key',
        'fired_at',
        'status',
        'error',
        'subject',
        'body',
        'contact_ids',
    ];

    protected function casts(): array
    {
        return [
            'fired_at' => 'immutable_datetime',
            'status' => AutomationRunStatus::class,
            'contact_ids' => 'array',
        ];
    }

    /** @return Collection<int, Contact> */
    public function contacts(): Collection
    {
        return Contact::query()->whereIn('id', $this->contact_ids ?? [])->get();
    }

    /**
     * The client mails waiting for a send that this user may open; the
     * Posteingang list and the sidebar badge both read it.
     *
     * @return Collection<int, AutomationRun>
     */
    public static function awaitingFor(User $user): Collection
    {
        return static::query()
            ->where('status', AutomationRunStatus::AwaitingApproval)
            ->with('anchorable')
            ->latest('fired_at')
            ->get()
            ->filter(fn (AutomationRun $run) => $run->anchorable === null
                ? $user->can(Capability::ViewAllCases->value)
                : (($project = self::projectOf($run->anchorable)) === null
                    ? $run->paymentDraftOpenFor($user, null)
                    : ($user->can('view', $project) && $run->draftOpenFor($user, $project))))
            ->values();
    }

    public function draftOpenFor(User $user, ClientCase $project): bool
    {
        return $this->paymentDraftOpenFor($user, $project)
            && $this->albumReminderOpenFor($project);
    }

    public function albumReminderOpenFor(ClientCase $project): bool
    {
        if (! $this->anchorable instanceof Gallery || $this->automation_rule_id !== null) {
            return true;
        }

        $gallery = $this->anchorable;

        return ! $gallery->isWithdrawn()
            && ! $gallery->isExpired()
            && $gallery->view_mode !== 'locked'
            && $project->portal_visible
            && $gallery->allows('favorites', true)
            && ! $gallery->hasLockedAlbum();
    }

    /**
     * A reminder draft is the client's money chase: it stays with whoever may
     * manage the payment plan, and ends when the rate is no longer owed. A
     * draft written before AURIC-326 for a rate without an invoice waits
     * until the invoice is issued.
     */
    public function paymentDraftOpenFor(User $user, ?ClientCase $project): bool
    {
        return ! $this->anchorable instanceof PaymentInstallment
            || (in_array($this->anchorable->status, PaymentInstallmentStatus::open(), true)
                && ! $this->anchorable->isCancelled()
                && $this->anchorable->isInvoiced()
                && $this->anchorable->remaining() > 0
                && ($project === null
                    ? $user->can(Capability::ManageContracts->value)
                    : $user->can('managePaymentPlan', $project)));
    }

    public function label(): string
    {
        if ($this->automation_rule_id !== null) {
            return __('automation.rule');
        }

        return match (true) {
            $this->anchorable instanceof Gallery => __('automation.album_selection_reminder'),
            $this->anchorable instanceof ClientCase => __('automation.booking_decline_draft'),
            default => __('automation.reminder'),
        };
    }

    public function anchorable(): MorphTo
    {
        return $this->morphTo();
    }

    /** AURIC-185: the runs whose anchor belongs to this case, whatever projectOf() resolves to it. */
    public function scopeForCase(Builder $query, ClientCase $case): void
    {
        $query->where(fn (Builder $runs) => $runs->whereNull('error')->orWhere('error', '!=', self::OVERDUE))
            ->whereHasMorph('anchorable', [ClientCase::class, Shoot::class, Gallery::class, Task::class, PaymentInstallment::class], fn (Builder $anchor, string $type) => match ($type) {
                ClientCase::class => $anchor->whereKey($case->id),
                PaymentInstallment::class => $anchor->where(fn (Builder $rate) => $rate
                    ->whereHas('plan', fn (Builder $plan) => $plan->where('case_id', $case->id))
                    ->orWhereHas('invoice', fn (Builder $invoice) => $invoice->where('case_id', $case->id))),
                default => $anchor->where('case_id', $case->id),
            });
    }

    /** The project every anchor hangs off — a ClientCase is one, the rest name theirs. */
    public static function projectOf(Model $anchor): ?ClientCase
    {
        return match (true) {
            $anchor instanceof ClientCase => $anchor,
            $anchor instanceof Shoot, $anchor instanceof Gallery,
            $anchor instanceof Task => $anchor->case,
            $anchor instanceof PaymentInstallment => $anchor->case(),
            default => null,
        };
    }
}

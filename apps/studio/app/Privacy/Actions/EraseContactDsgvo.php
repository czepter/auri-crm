<?php

namespace App\Privacy\Actions;

use App\Automation\Enums\AutomationRunStatus;
use App\Automation\Enums\WorkflowReason;
use App\Automation\Enums\WorkflowStepResult;
use App\Automation\Models\AutomationRun;
use App\Automation\Models\WorkflowDraft;
use App\Automation\Models\WorkflowRun;
use App\Catalog\Models\ServiceSuggestion;
use App\Contracts\Models\Contract;
use App\Contracts\Models\ContractSigner;
use App\Crm\Actions\NotifyStudio;
use App\Crm\Actions\RemoveCaseContact;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\ClientDeepLink;
use App\Crm\Models\Contact;
use App\Crm\Models\FormAnswer;
use App\Crm\Models\FormInstanceField;
use App\Crm\Models\FormInstanceFile;
use App\Crm\Models\InternalNote;
use App\Crm\Models\Lead;
use App\Crm\Models\Shoot;
use App\Crm\Models\Task;
use App\Documents\Enums\LegacyDocumentType;
use App\Documents\Jobs\PurgeDocumentObjects;
use App\Documents\Models\LegacyDocument;
use App\Engagement\Models\ErasedInboundMessage;
use App\Engagement\Models\InboundMessage;
use App\Engagement\Models\Message;
use App\Engagement\Models\MessageDelivery;
use App\Engagement\Models\Thread;
use App\Engagement\Models\ThreadParticipant;
use App\Gallery\Actions\DeleteGallery;
use App\Gallery\Jobs\PurgeGalleryObjects;
use App\Gallery\Jobs\ScrubGalleryExports;
use App\Gallery\Models\AssetComment;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\AssetHide;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryEmailVerification;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GalleryPrereleaseSignup;
use App\Gallery\Models\GalleryVersion;
use App\Gallery\Models\GalleryView;
use App\Gallery\Models\PrivateAsset;
use App\Gallery\Notifications\AssetCommented;
use App\Gallery\Notifications\AssetFavorited;
use App\Gallery\Support\GallerySlug;
use App\Media\Models\DownloadEvent;
use App\Models\AuditLog;
use App\Models\StudioSettings;
use App\Models\User;
use App\Notifications\Models\InAppNotification;
use App\Notifications\Models\NotificationPreference;
use App\Notifications\Models\TelegramPending;
use App\Payments\Models\CreditNote;
use App\Payments\Models\CreditNoteDraft;
use App\Payments\Models\Invoice;
use App\Payments\Models\InvoiceDraft;
use App\Payments\Models\PaymentInstallment;
use App\Portal\Models\ClientAccess;
use App\Portal\Models\EmailChange;
use App\Privacy\Data\RetentionPolicyData;
use App\Privacy\Notifications\Studio\DsgvoRequested;
use App\Privacy\Notifications\Studio\RetentionFailed;
use App\Privacy\Notifications\Studio\ShareLinksInvalidated;
use App\Quotes\Models\Quote;
use App\Quotes\Models\QuoteAcceptance;
use App\Support\AuditLogger;
use App\Support\RecordVisit;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * X-04's write half: erases one Contact and everything reachable from them.
 *
 * The Contact row itself is never dropped. quotes.accepted_by_contact_id
 * restrictOnDelete a contact who has accepted something and the database
 * enforces it, so erasure means scrubbing this row's identifying columns in
 * place, never removing it. Every table this contact's projects touch is
 * purged outright, storage objects included, except a booked project's
 * invoices and signed contracts (see purgeSoleContactProject) and uploaded
 * contracts (see purgeLegacyDocuments).
 *
 * A project shared with another contact (a partner, a payer, a planner) is
 * never touched beyond this contact's own fingerprints on it — the other
 * party's lawful basis for the studio holding that data does not end when
 * this one asks to be forgotten.
 *
 * The retention run passes a narrower policy: only the parts it names go, and
 * without `order` the lead and its project stay behind so the reports keep
 * counting them.
 */
class EraseContactDsgvo
{
    // Ordinary German words too: alone they would match almost any draft.
    private const NAME_PARTICLES = ['von', 'van', 'de', 'der', 'den', 'zu', 'vom', 'zum', 'zur', 'di', 'da', 'du', 'del', 'la', 'le', 'ten', 'ter'];

    // "Anna und Tom Berg" names two people; the word between them names neither.
    private const NAME_CONJUNCTIONS = ['und', 'oder', 'sowie', 'and'];

    /** @var list<string> Favorite and comment files of deleted galleries that go whole. */
    private array $purgedExports = [];

    /** @var list<string> Files of deleted galleries in this contact's projects that stay, title included. */
    private array $untitledExports = [];

    /** @var list<string> public_ids of AssetComment rows removed by this erasure. */
    private array $erasedCommentPublicIds = [];

    /** @var array<string, string> Old project title => new title for projects erased or retitled. */
    private array $projectRenames = [];

    /** @var list<string> public_ids of deleted sole-contact projects. */
    private array $deletedProjectPublicIds = [];

    public function __invoke(Contact $contact, ?User $actor = null, ?RetentionPolicyData $policy = null): void
    {
        $policy ??= RetentionPolicyData::everything();

        DB::transaction(function () use ($contact, $actor, $policy) {
            $contact = Contact::query()->whereKey($contact->id)->lockForUpdate()->firstOrFail();
            $this->purgedExports = [];
            $this->untitledExports = [];
            $this->erasedCommentPublicIds = [];
            $this->projectRenames = [];
            $this->deletedProjectPublicIds = [];

            if ($policy->name) {
                $this->erasedCommentPublicIds = AssetComment::query()
                    ->where('contact_id', $contact->id)
                    ->pluck('public_id')
                    ->all();

                $this->purgeGuestGalleryActivity($contact);
                $this->scrubWorkflowDrafts($contact, $policy);
                $this->scrubAutomationRuns($contact);
                $this->scrubManualSendTasks($contact, $policy);
            }

            $handledProjectIds = [];

            foreach ($contact->cases()->get() as $project) {
                $handledProjectIds[] = $project->id;
                $sharedWithSomeoneElse = $project->contacts()->whereKeyNot($contact->id)->exists();

                if ($sharedWithSomeoneElse) {
                    if ($policy->name) {
                        $oldProjectName = $project->name;
                        $this->retitle($project, $contact);
                        $this->untitleDeletedGalleries($project);
                        $project->handPrimaryOverFrom($contact);
                        $this->handSharedAlbumsOverFrom($project, $contact);
                        $this->scrubCaseNotifications($project, $contact, $oldProjectName, $project->name);

                        if ($project->name !== $oldProjectName) {
                            $this->projectRenames[$oldProjectName] = $project->name;
                        }
                    }

                    if ($policy->order) {
                        $hadShareTokens = $policy->name && $this->hasShareTokens($project);
                        app(RemoveCaseContact::class)($project, $contact);
                        $hadShareTokens && $this->recordShareLinksRotated($project, $actor);
                    } elseif ($policy->name) {
                        $this->rotateShareTokens($project, $actor);
                    }

                    continue;
                }

                $this->purgeSoleContactProject($project, $contact, $policy, $actor);
            }

            if ($policy->messages) {
                $projectlessThreadIds = Thread::query()
                    ->whereNull('case_id')
                    ->whereHas('participants', fn (Builder $q) => $q->where('contact_id', $contact->id))
                    ->pluck('id');

                Task::where('contact_id', $contact->id)->update(['contact_id' => null]);
                MessageDelivery::where('contact_id', $contact->id)->delete();
                Message::where('contact_id', $contact->id)->delete();
                ThreadParticipant::where('contact_id', $contact->id)->delete();

                if ($projectlessThreadIds->isNotEmpty()) {
                    $orphanedThreadIds = Thread::query()
                        ->whereIn('id', $projectlessThreadIds)
                        ->whereNull('case_id')
                        ->whereDoesntHave('participants', fn (Builder $q) => $q->whereNotNull('contact_id'))
                        ->pluck('id');

                    if ($orphanedThreadIds->isNotEmpty()) {
                        Task::whereIn('thread_id', $orphanedThreadIds)->update(['thread_id' => null]);
                        Message::whereIn('thread_id', $orphanedThreadIds)->delete();
                        ThreadParticipant::whereIn('thread_id', $orphanedThreadIds)->delete();
                        Thread::whereIn('id', $orphanedThreadIds)->delete();
                    }
                }

                $inbound = InboundMessage::query()
                    ->where(fn ($q) => $q->where('contact_id', $contact->id)
                        ->when($contact->email, fn ($q, $email) => $q->orWhereRaw('lower(from_address) = ?', [mb_strtolower($email)])));

                foreach ((clone $inbound)->whereNotNull('message_id')->pluck('message_id') as $messageId) {
                    ErasedInboundMessage::firstOrCreate(['message_id_hash' => ErasedInboundMessage::hash($messageId)]);
                }

                $inbound->delete();
            }

            if (! $policy->name) {
                return;
            }

            $this->handDetachedAlbumsOverFrom($contact, $handledProjectIds);
            $this->scrubAlbumNotesMentioning($contact);

            Task::where('contact_id', $contact->id)->update(['contact_id' => null]);
            Lead::where('referred_by_contact_id', $contact->id)->update(['referred_by_contact_id' => null]);
            FormAnswer::where('contact_id', $contact->id)->update(['contact_id' => null]);
            FormInstanceFile::where('contact_id', $contact->id)->update(['contact_id' => null]);
            ContractSigner::where('contact_id', $contact->id)->whereNull('signed_at')->delete();
            AssetHide::where('contact_id', $contact->id)->delete();
            PrivateAsset::where('contact_id', $contact->id)->delete();

            // Past the model: sent, accepted and superseded quotes refuse Eloquent updates.
            Quote::query()
                ->where('recipient_contact_id', $contact->id)
                ->toBase()
                ->update([
                    'recipient_contact_id' => null,
                    'recipient_street' => null,
                    'recipient_postcode' => null,
                    'recipient_city' => null,
                ]);
            Quote::query()
                ->where('accepted_by_contact_id', $contact->id)
                ->toBase()
                ->update(['accepted_ip' => null]);

            InvoiceDraft::query()
                ->where(fn ($q) => $q
                    ->where('contact_id', $contact->id)
                    ->when(filled($contact->email), fn ($q) => $q->orWhereRaw(
                        "lower(trim(payload->'contact'->>'email')) = ?",
                        [mb_strtolower(trim($contact->email))]
                    )))
                ->delete();
            $this->purgeUnlinkedInvoiceDrafts($contact);
            $this->scrubCreditNoteDrafts($contact);

            $this->purgeLegacyDocuments($contact);
            $this->scrubImportedFileNames($contact);
            $this->scrubGalleryExports($contact);

            AssetComment::where('contact_id', $contact->id)->delete();
            AssetFavorite::where('contact_id', $contact->id)->delete();
            GalleryList::where('contact_id', $contact->id)->delete();
            GalleryList::where('sent_by_contact_id', $contact->id)->update(['sent_by_contact_id' => null, 'submitted_note' => null]);
            GalleryView::where('contact_id', $contact->id)->delete();
            ClientAccess::where('contact_id', $contact->id)->delete();
            ClientDeepLink::where('contact_id', $contact->id)->delete();
            EmailChange::where('contact_id', $contact->id)->delete();
            // Time, version and way stay as evidence of the contract; only what identifies the person goes.
            QuoteAcceptance::where('contact_id', $contact->id)->update(['ip' => null, 'user_agent' => null, 'signature_name' => null]);

            // Der Satz, den jemand über diese Person geschrieben hat, ist
            // personenbezogen wie jede Notiz zu ihr.
            ServiceSuggestion::where('contact_id', $contact->id)->delete();
            // By address, not contact_id — GalleryPrereleaseSignup carries
            // no foreign key to a Contact at all (same reasoning as
            // GalleryEmailVerification), so this is the one place erasure
            // can still find it. Global rather than scoped to the projects
            // above: purgeSoleContactProject's Gallery::delete() already
            // cascades this away for a sole-contact project, but a shared
            // project's gallery is never dropped (erasure only detaches
            // this contact from it), and a contact
            // may have signed up for a gallery's pre-release that belongs
            // to no project of theirs at all.
            if ($contact->email !== null) {
                $normalizedEmail = mb_strtolower(trim($contact->email));
                GalleryPrereleaseSignup::where('email', GalleryPrereleaseSignup::normalizeEmail($contact->email))->delete();
                // Cascades to the download links mailed to this address and the builds it waits on.
                GalleryGuest::whereRaw('lower(trim(email)) = ?', [$normalizedEmail])->delete();
                GalleryEmailVerification::query()
                    ->where('tenant_id', $contact->tenant_id)
                    ->whereRaw('lower(trim(email)) = ?', [$normalizedEmail])
                    ->delete();
            }
            $contact->tokens()->delete();
            InAppNotification::where('notifiable_type', Contact::class)->where('notifiable_id', $contact->id)->delete();
            NotificationPreference::where('notifiable_type', Contact::class)->where('notifiable_id', $contact->id)->delete();
            $this->scrubStudioNotifications($contact);

            $contact->forceFill([
                'name' => '[gelöscht]',
                'email' => null,
                'phone' => null,
                'street' => null,
                'postcode' => null,
                'city' => null,
                'portal_overrides' => null,
                'social_profiles' => null,
                'portal_access_revoked_at' => $contact->portal_access_revoked_at ?? now(),
                'dsgvo_erased_at' => now(),
            ])->save();

            // The contact's identity survives here only as an already-opaque
            // public_id (AuditLogger's own convention, e.g. AcceptQuote) —
            // no name, email or phone ever reaches an audit row, so nothing
            // above needs redacting for this one to be safe to keep forever.
            AuditLogger::record(
                event: 'contact.dsgvo_erased',
                actor: $actor,
                subject: $contact->public_id,
            );
            // Two erasures with imports moving between their projects can deadlock
            // on the quote rows; the retry runs against what the other committed.
        }, 3);
    }

    /**
     * Purges every erasable table under this project — the whole fan-out:
     * quotes/items, galleries/assets/derivatives/zip builds/download events/
     * favorites/comments (and their storage objects), threads/messages,
     * form instances/fields/answers, tasks, notes, shoots and everything
     * under one (crew, timeline, shot list), the lead, and any automation run
     * anchored to the project or a shoot of it, then the project row itself.
     *
     * A project with a payment plan stays, booking included, under a
     * scrubbed name: the plan carries allocated invoice numbers and issued
     * invoices, which § 147 AO requires kept (Art. 17(3)(b) DSGVO) and which
     * UnbookCase refuses to drop for the same reason. A signed contract keeps
     * its project the same way: the signature refuses the delete.
     */
    private function purgeSoleContactProject(ClientCase $project, Contact $contact, RetentionPolicyData $policy, ?User $actor): void
    {
        if (! $policy->order) {
            $this->purgeParts($project, $contact, $policy, $actor);

            return;
        }

        $oldName = $project->name;
        $keepsProject = $project->paymentPlan()->exists() || $project->contracts()->whereHas('signature')->exists();

        $this->purgeStorageObjects($project);

        AutomationRun::query()
            ->whereHasMorph(
                'anchorable',
                [ClientCase::class, Shoot::class, Gallery::class, Task::class, PaymentInstallment::class],
                fn (Builder $anchor, string $type) => match ($type) {
                    ClientCase::class => $anchor->whereKey($project->id),
                    PaymentInstallment::class => $anchor->where(fn (Builder $rate) => $rate
                        ->whereHas('plan', fn (Builder $plan) => $plan->where('case_id', $project->id))
                        ->orWhereHas('invoice', fn (Builder $invoice) => $invoice->where('case_id', $project->id))),
                    default => $anchor->where('case_id', $project->id),
                },
            )
            ->delete();

        $this->purgeQuotes($project);
        $this->purgeUnsignedContracts($project);
        InvoiceDraft::where('case_id', $project->id)->delete();
        Thread::where('case_id', $project->id)->delete();
        $this->deleteGalleries($project);
        $this->purgeFormFiles($project);
        $project->formInstances()->delete();
        Task::where('case_id', $project->id)->delete();
        InternalNote::where('case_id', $project->id)->delete();
        Shoot::where('case_id', $project->id)->delete();
        Lead::where('case_id', $project->id)->delete();

        $this->projectRenames[$oldName] = '[gelöscht]';

        if ($keepsProject) {
            $project->forceFill(['name' => '[gelöscht]', 'type_other' => null, 'field_values' => null, 'close_reason' => null])->save();
            $this->scrubCaseNotifications($project, $contact, $oldName, '[gelöscht]');

            return;
        }

        $this->deletedProjectPublicIds[] = $project->public_id;
        $project->delete();
    }

    /**
     * AURIC-344: shared projects whose title stays as it is and may still
     * carry this contact's name. The erasure dialog names them beforehand.
     *
     * @return Collection<int, ClientCase>
     */
    public static function keptTitles(Contact $contact): Collection
    {
        return $contact->cases()->get()
            ->filter(fn (ClientCase $project) => $project->contacts()->whereKeyNot($contact->id)->exists()
                && $project->titleWithout($contact) === null)
            ->values();
    }

    /**
     * Candidate name tokens for $contact: full name, first+last, surname tail,
     * space-separated words and hyphen-split parts, without particles or conjunctions.
     *
     * @return Collection<int, string>
     */
    private function candidateNameTerms(Contact $contact): Collection
    {
        $words = str($contact->name)->squish()->explode(' ');
        $parts = collect(preg_split('/[\s-]+/u', trim($contact->name), -1, PREG_SPLIT_NO_EMPTY) ?: []);

        // As the greeting, {Vorname} and {Nachname} write a name.
        return collect([
            trim($contact->name),
            $words->first().' '.$words->last(),
            $words->slice(1)->join(' '),
            ...$words,
            ...$parts,
        ])
            ->filter(fn (string $name) => mb_strlen($name) > 1 && ! in_array(mb_strtolower($name), [...self::NAME_PARTICLES, ...self::NAME_CONJUNCTIONS], true))
            ->unique()
            ->values();
    }

    /**
     * Builds a predicate checking whether $text mentions $contact while sparing
     * any token (or +s genitive form) carried by a remaining contact on the project.
     *
     * @param  Collection<int, string>  $others
     * @return Closure(string): bool
     */
    private function mentionsContact(Contact $contact, Collection $others): Closure
    {
        $occursExact = fn (string $term, string $text): bool => preg_match('/(?<![\pL\pN])'.preg_quote($term, '/').'(?![\pL\pN])/iu', $text) === 1;
        $occursGenitive = fn (string $term, string $text): bool => preg_match('/(?<![\pL\pN])'.preg_quote($term, '/')."(?:s|['’]s?)?(?![\\pL\\pN])/iu", $text) === 1;
        $occursApostrophe = fn (string $term, string $text): bool => preg_match('/(?<![\pL\pN])'.preg_quote($term, '/')."(?:['’]s?)?(?![\\pL\\pN])/iu", $text) === 1;

        $own = $this->candidateNameTerms($contact)
            ->reject(fn (string $name) => $others->contains(fn (string $other) => $occursExact($name, $other)))
            ->map(fn (string $name) => [
                'term' => $name,
                'genitiveBlocked' => $others->contains(fn (string $other) => $occursExact($name.'s', $other)),
            ])
            ->values();

        return function (string $text) use ($contact, $own, $occursExact, $occursGenitive, $occursApostrophe): bool {
            if (filled($contact->email) && $occursExact(trim($contact->email), $text)) {
                return true;
            }

            return $own->contains(fn (array $entry) => $entry['genitiveBlocked']
                ? $occursApostrophe($entry['term'], $text)
                : $occursGenitive($entry['term'], $text));
        };
    }

    /**
     * Open drafts to or naming this person are deleted; sent/discarded drafts
     * are redacted in place so workflow history survives without PII.
     */
    private function scrubWorkflowDrafts(Contact $contact, RetentionPolicyData $policy): void
    {
        $drafts = WorkflowDraft::query()
            ->where(fn ($q) => $q->whereIn('case_id', $contact->cases()->select('cases.id'))
                ->orWhereJsonContains('contact_ids', $contact->id))
            ->with(['case', 'run.definition'])
            ->lockForUpdate()
            ->get();

        foreach ($drafts as $draft) {
            $others = $draft->case->contacts()->whereKeyNot($contact->id)->whereNull('dsgvo_erased_at')->pluck('name');
            $mentions = $this->mentionsContact($contact, $others);
            $hasContact = in_array($contact->id, $draft->contact_ids ?? [], true);

            if (! $hasContact && ! $mentions(($draft->subject ?? '')."\n".$draft->body)) {
                continue;
            }

            if ($draft->status === 'open') {
                // A project that goes with the person takes its log with it.
                if (! $policy->order || $draft->case->contacts()->whereKeyNot($contact->id)->exists()) {
                    $reason = $mentions($draft->run->definition->name) ? WorkflowReason::ContactErasedUnnamed : WorkflowReason::ContactErased;
                    // The draft's own time: which mail the others still wait for.
                    $written = $draft->created_at->timezone(StudioSettings::current()->localTimezone())->format('d.m.Y, H:i');
                    $draft->run->log($draft->node_id, WorkflowStepResult::Skipped, $reason, text: "{$reason->label()} · Entwurf vom {$written}");
                }

                $draft->delete();

                continue;
            }

            $reason = $mentions($draft->run->definition->name) ? WorkflowReason::ContactErasedUnnamed : WorkflowReason::ContactErased;
            $draft->update([
                'subject' => null,
                'body' => '',
                'contact_ids' => array_values(array_diff($draft->contact_ids ?? [], [$contact->id])),
                'stale_reason' => $draft->stale_reason === WorkflowReason::ContactErasedUnnamed
                    ? WorkflowReason::ContactErasedUnnamed
                    : $reason,
            ]);
        }

        // Album-selection reminder drafts anchored to galleries of this contact's
        // projects (or addressed directly to them) carry the contact's name in
        // greeting/subject and must be removed on erasure without touching sent runs.
        $galleryIds = Gallery::query()->whereIn('case_id', $contact->cases()->select('cases.id'))->pluck('id');
        $galleryDrafts = AutomationRun::query()
            ->where('anchorable_type', Gallery::class)
            ->where('status', AutomationRunStatus::AwaitingApproval)
            ->whereNull('automation_rule_id')
            ->where(fn ($q) => $q->whereIn('anchorable_id', $galleryIds)
                ->orWhereJsonContains('contact_ids', $contact->id))
            ->with('anchorable.case')
            ->lockForUpdate()
            ->get();

        foreach ($galleryDrafts as $run) {
            $case = $run->anchorable instanceof Gallery ? $run->anchorable->case : null;
            $others = $case === null
                ? collect()
                : $case->contacts()->whereKeyNot($contact->id)->whereNull('dsgvo_erased_at')->pluck('name');
            $mentions = $this->mentionsContact($contact, $others);

            if (! in_array($contact->id, $run->contact_ids ?? [], true) && ! $mentions(($run->subject ?? '')."\n".($run->body ?? ''))) {
                continue;
            }

            $run->delete();
        }
    }

    private function scrubAutomationRuns(Contact $contact): void
    {
        $caseIds = $contact->cases()->pluck('cases.id');

        $runs = AutomationRun::query()
            ->where(function (Builder $query) use ($contact, $caseIds) {
                $query->whereJsonContains('contact_ids', $contact->id);

                if ($caseIds->isNotEmpty()) {
                    $query->orWhereHasMorph(
                        'anchorable',
                        [ClientCase::class, Shoot::class, Gallery::class, Task::class, PaymentInstallment::class],
                        fn (Builder $anchor, string $type) => match ($type) {
                            ClientCase::class => $anchor->whereIn('id', $caseIds),
                            PaymentInstallment::class => $anchor->where(fn (Builder $rate) => $rate
                                ->whereHas('plan', fn (Builder $plan) => $plan->whereIn('case_id', $caseIds))
                                ->orWhereHas('invoice', fn (Builder $invoice) => $invoice->whereIn('case_id', $caseIds))),
                            default => $anchor->whereIn('case_id', $caseIds),
                        },
                    );
                }
            })
            ->with('anchorable')
            ->lockForUpdate()
            ->get();

        foreach ($runs as $run) {
            $project = $run->anchorable === null ? null : AutomationRun::projectOf($run->anchorable);
            $others = $project === null
                ? collect()
                : $project->contacts()->whereKeyNot($contact->id)->whereNull('dsgvo_erased_at')->pluck('name');
            $mentions = $this->mentionsContact($contact, $others);

            if (! in_array($contact->id, $run->contact_ids ?? [], true)
                && ! $mentions(($run->subject ?? '')."\n".($run->body ?? ''))) {
                continue;
            }

            if (in_array($run->status, [AutomationRunStatus::AwaitingApproval, AutomationRunStatus::Pending], true)) {
                $run->delete();

                continue;
            }

            $run->update([
                'subject' => null,
                'body' => null,
                'contact_ids' => array_values(array_diff($run->contact_ids ?? [], [$contact->id])),
            ]);
        }
    }

    private function scrubManualSendTasks(Contact $contact, RetentionPolicyData $policy): void
    {
        $caseIds = $contact->cases()->pluck('cases.id');

        $tasks = Task::query()
            ->where(fn (Builder $q) => $q->whereNotNull('send_channel')->orWhereNotNull('workflow_run_id'))
            ->where(fn (Builder $q) => $q->where('contact_id', $contact->id)
                ->when($caseIds->isNotEmpty(), fn (Builder $sub) => $sub->orWhereIn('case_id', $caseIds)))
            ->with('case')
            ->lockForUpdate()
            ->get();

        foreach ($tasks as $task) {
            $others = $task->case === null
                ? collect()
                : $task->case->contacts()->whereKeyNot($contact->id)->whereNull('dsgvo_erased_at')->pluck('name');
            $mentions = $this->mentionsContact($contact, $others);

            if ($task->contact_id !== $contact->id && ! $mentions(($task->title ?? '')."\n".($task->description ?? ''))) {
                continue;
            }

            if ($task->completed_at === null) {
                if ($task->workflow_run_id !== null && $task->case !== null
                    && (! $policy->order || $task->case->contacts()->whereKeyNot($contact->id)->exists()
                        || $task->case->paymentPlan()->exists() || $task->case->contracts()->whereHas('signature')->exists())) {
                    $run = WorkflowRun::query()->with('definition')->find($task->workflow_run_id);

                    if ($run !== null) {
                        $reason = $mentions($run->definition->name) ? WorkflowReason::ContactErasedUnnamed : WorkflowReason::ContactErased;
                        $run->log($task->workflow_node_id ?? 'manual', WorkflowStepResult::Skipped, $reason, channel: $task->send_channel);
                    }
                }

                $task->delete();

                continue;
            }

            if ($task->send_channel !== null) {
                $task->update(['description' => null]);
            }
        }
    }

    private function purgeGuestGalleryActivity(Contact $contact): void
    {
        $clientIdentifier = 'client-'.$contact->id;

        AssetComment::query()
            ->where('guest_identifier', $clientIdentifier)
            ->delete();

        AssetFavorite::query()
            ->where('guest_identifier', $clientIdentifier)
            ->delete();

        DownloadEvent::query()
            ->where('requester_identifier', $clientIdentifier)
            ->update(['requester_identifier' => '[gelöscht]', 'ip' => null]);

        if (! filled($contact->email)) {
            return;
        }

        $normalizedEmail = mb_strtolower(trim($contact->email));
        $guests = GalleryGuest::query()
            ->whereRaw('lower(trim(email)) = ?', [$normalizedEmail])
            ->get(['gallery_id', 'identifier']);

        $pairs = $guests->map(fn (GalleryGuest $guest) => [$guest->gallery_id, $guest->identifier]);

        $contact->cases()->with('galleries:id,case_id,public_id')->get()
            ->flatMap->galleries
            ->each(function (Gallery $gallery) use ($normalizedEmail, &$pairs) {
                $pairs->push([$gallery->id, GalleryGuest::identifierFor($gallery, $normalizedEmail)]);
            });

        $pairs = $pairs->unique(fn (array $pair) => "{$pair[0]}:{$pair[1]}")->values();

        foreach ($pairs as [$galleryId, $identifier]) {
            $versionIds = GalleryVersion::query()->where('gallery_id', $galleryId)->pluck('id');

            if ($versionIds->isEmpty()) {
                continue;
            }

            $commentIds = AssetComment::query()
                ->whereIn('gallery_version_id', $versionIds)
                ->where('guest_identifier', $identifier)
                ->pluck('public_id')
                ->all();

            $this->erasedCommentPublicIds = [...$this->erasedCommentPublicIds, ...$commentIds];

            AssetComment::query()
                ->whereIn('gallery_version_id', $versionIds)
                ->where('guest_identifier', $identifier)
                ->delete();

            AssetFavorite::query()
                ->whereIn('gallery_version_id', $versionIds)
                ->where('guest_identifier', $identifier)
                ->delete();

            DownloadEvent::query()
                ->whereIn('gallery_version_id', $versionIds)
                ->where('requester_identifier', $identifier)
                ->update(['requester_identifier' => '[gelöscht]', 'ip' => null]);
        }
    }

    private function purgeUnlinkedInvoiceDrafts(Contact $contact): void
    {
        $normalizedName = mb_strtolower(trim((string) $contact->name));

        if ($normalizedName === '') {
            return;
        }

        $nameShared = Contact::query()
            ->whereRaw('lower(trim(name)) = ?', [$normalizedName])
            ->whereKeyNot($contact->id)
            ->whereNull('dsgvo_erased_at')
            ->exists();

        $drafts = InvoiceDraft::query()
            ->whereNull('contact_id')
            ->whereNull('case_id')
            ->lockForUpdate()
            ->get();

        foreach ($drafts as $draft) {
            $draftContact = is_array($draft->payload['contact'] ?? null) ? $draft->payload['contact'] : null;

            if ($draftContact === null) {
                continue;
            }

            $draftEmail = trim((string) ($draftContact['email'] ?? ''));

            if ($draftEmail !== '') {
                continue;
            }

            $draftName = mb_strtolower(trim((string) ($draftContact['name'] ?? '')));

            if ($draftName !== $normalizedName) {
                continue;
            }

            $addressMatches = filled($contact->street)
                && mb_strtolower(trim((string) ($draftContact['street'] ?? ''))) === mb_strtolower(trim((string) $contact->street));

            if (! $nameShared || $addressMatches) {
                $draft->delete();
            }
        }
    }

    private function scrubCreditNoteDrafts(Contact $contact): void
    {
        $caseIds = $contact->cases()->pluck('cases.id');

        $drafts = CreditNoteDraft::query()
            ->whereHas('invoice', fn (Builder $invoice) => $invoice
                ->where('contact_id', $contact->id)
                ->when($caseIds->isNotEmpty(), fn (Builder $q) => $q->orWhereIn('case_id', $caseIds)))
            ->with('invoice.case')
            ->lockForUpdate()
            ->get();

        foreach ($drafts as $draft) {
            $project = $draft->invoice?->case;
            $others = $project === null
                ? collect()
                : $project->contacts()->whereKeyNot($contact->id)->whereNull('dsgvo_erased_at')->pluck('name');
            $payload = $draft->payload ?? [];
            $scrubbed = $this->scrubPayloadStrings($payload, $contact, $others);

            if ($scrubbed !== $payload) {
                $draft->update(['payload' => $scrubbed]);
            }
        }
    }

    /**
     * @param  array<mixed>  $payload
     * @param  Collection<int, string>  $others
     * @return array<mixed>
     */
    private function scrubPayloadStrings(array $payload, Contact $contact, Collection $others): array
    {
        $terms = collect(array_filter([
            filled($contact->email) ? trim($contact->email) : null,
            ...$this->candidateNameTerms($contact)->all(),
        ]))
            ->reject(fn (string $term) => $others->contains(fn (string $other) => preg_match('/(?<![\pL\pN])'.preg_quote($term, '/').'(?![\pL\pN])/iu', $other) === 1))
            ->sortByDesc(fn (string $term) => mb_strlen($term))
            ->values();

        $scrub = function (mixed $value) use (&$scrub, $terms, $others): mixed {
            if (is_array($value)) {
                return array_map($scrub, $value);
            }

            if (! is_string($value) || $value === '') {
                return $value;
            }

            foreach ($terms as $term) {
                $genitiveBlocked = $others->contains(fn (string $other) => preg_match('/(?<![\pL\pN])'.preg_quote($term.'s', '/').'(?![\pL\pN])/iu', $other) === 1);
                $suffix = str_contains($term, '@') ? '' : ($genitiveBlocked ? "(?:['’]s?)?" : "(?:s|['’]s?)?");
                $value = preg_replace('/(?<![\pL\pN])'.preg_quote($term, '/').$suffix.'(?![\pL\pN])/iu', '[gelöscht]', $value) ?? $value;
            }

            return $value;
        };

        return $scrub($payload);
    }

    /** An automatic title loses the name with the person, and the galleries follow. */
    private function retitle(ClientCase $project, Contact $leaving): void
    {
        [$title, $origin] = $project->titleWithout($leaving) ?? [null, null];

        if ($title === null || $title === $project->name) {
            return;
        }

        $this->retitleGalleries($project, $title);
        $project->forceFill(['name' => $title, 'name_origin' => $origin])->save();
    }

    /**
     * Before the project's own title changes: a gallery title copied from it,
     * in the draft and in every version on its own, the shared prefix built
     * from it, and a slug built from the copied title. A slug the studio
     * chose stays. A version keeps everything else, unpublished changes
     * stay unpublished (see GalleryVersion).
     */
    private function retitleGalleries(ClientCase $project, string $title): void
    {
        $taken = fn (string $prefix) => fn (string $candidate) => Gallery::query()->withoutGlobalScope('tenant')
            ->where('prefix', $prefix)->where('slug', $candidate)->exists();
        $prefix = GallerySlug::unique($title, fn (string $candidate) => Gallery::query()->withoutGlobalScope('tenant')->where('prefix', $candidate)->exists());

        $project->galleries()->get()
            ->sortBy(fn (Gallery $gallery) => self::sluggedFrom($gallery->slug, $project->name))
            ->each(function (Gallery $gallery) use ($project, $title, $prefix, $taken) {
                if ($gallery->title === $project->name) {
                    $gallery->update(['title' => $title]);
                    $this->retitleGalleryNotifications($gallery->public_id, $project->name, $title);
                }

                $gallery->versions()->where('title', $project->name)->update(['title' => $title]);

                $gallery->moveAddressUnreadably($prefix, self::sluggedFrom($gallery->slug, $project->name)
                    ? GallerySlug::unique($gallery->title ?? $title, $taken($prefix))
                    : $gallery->slug);
            });
    }

    private function retitleGalleryNotifications(string $galleryPublicId, string $oldTitle, string $newTitle): void
    {
        InAppNotification::query()
            ->where('notifiable_type', User::class)
            ->whereRaw("data->>'gallery_public_id' = ?", [$galleryPublicId])
            ->whereRaw("data->>'gallery_title' = ?", [$oldTitle])
            ->get()
            ->each(function (InAppNotification $notification) use ($oldTitle, $newTitle) {
                $data = $notification->data;
                $data['gallery_title'] = $newTitle;
                if (($data['body'] ?? null) === $oldTitle) {
                    $data['body'] = $newTitle;
                }
                $notification->update(['data' => $data]);
            });
    }

    /** Whether GallerySlug::unique() made $slug from $name, suffix and shortening included. */
    private static function sluggedFrom(string $slug, string $name): bool
    {
        $base = GallerySlug::format($name);

        return $slug === $base
            || (preg_match('/^(.+)-\d+$/', $slug, $match) === 1 && str_starts_with($base, $match[1])
                && ($match[1] === $base || strlen($slug) === GallerySlug::MAX));
    }

    /**
     * Hands the couple's shared (or locked/reopened legacy) album selection on a
     * shared project over to a remaining non-erased client contact (active
     * contacts first, then client-side roles) before personal GalleryLists are
     * deleted, while scrubbing any sender link or note PII.
     */
    private function handSharedAlbumsOverFrom(ClientCase $project, Contact $leaving): void
    {
        $galleryIds = $project->galleries()->pluck('id');
        if ($galleryIds->isEmpty()) {
            return;
        }

        $remaining = $project->clientContacts()
            ->whereKeyNot($leaving->id)
            ->whereNull('contacts.dsgvo_erased_at')
            ->orderByRaw('CASE WHEN contacts.portal_access_revoked_at IS NULL THEN 0 ELSE 1 END')
            ->orderByRaw(
                'CASE case_contacts.role WHEN ? THEN 0 WHEN ? THEN 1 WHEN ? THEN 2 ELSE 3 END',
                [CaseContactRole::Primary->value, CaseContactRole::Partner->value, CaseContactRole::Payer->value],
            )
            ->orderBy('contacts.id')
            ->first();

        $albums = GalleryList::query()
            ->whereIn('gallery_id', $galleryIds)
            ->where('is_album', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($albums->isEmpty()) {
            return;
        }

        $mentions = $this->mentionMatcher($leaving, $project);

        foreach ($albums->groupBy('gallery_id') as $galleryAlbums) {
            $remainingHasOwn = $remaining !== null
                && $galleryAlbums->contains(fn (GalleryList $list) => $list->contact_id === $remaining->id);

            foreach ($galleryAlbums as $album) {
                $scrubSender = $album->sent_by_contact_id === $leaving->id;
                $scrubNote = $scrubSender
                    || ($album->contact_id === $leaving->id && $album->sent_by_contact_id === null)
                    || (filled($album->submitted_note) && $mentions($album->submitted_note));

                if ($album->contact_id === $leaving->id) {
                    $keep = $remaining !== null
                        && (! $remainingHasOwn || $album->isLocked() || $album->reopened_at !== null);

                    if (! $keep) {
                        continue;
                    }

                    $changes = ['contact_id' => $remaining->id];

                    if ($scrubSender) {
                        $changes['sent_by_contact_id'] = null;
                    }

                    if ($scrubNote) {
                        $changes['submitted_note'] = null;
                    }

                    $album->forceFill($changes)->save();

                    continue;
                }

                $changes = [];

                if ($scrubSender) {
                    $changes['sent_by_contact_id'] = null;
                }

                if ($scrubNote) {
                    $changes['submitted_note'] = null;
                }

                if ($changes !== []) {
                    $album->forceFill($changes)->save();
                }
            }
        }
    }

    /**
     * Projects from which $leaving was previously detached via RemoveCaseContact
     * may still hold shared album lists referencing $leaving as owner or sender.
     *
     * @param  list<int>  $handledProjectIds
     */
    private function handDetachedAlbumsOverFrom(Contact $leaving, array $handledProjectIds): void
    {
        $galleryIds = GalleryList::query()
            ->where('is_album', true)
            ->where(fn ($q) => $q->where('contact_id', $leaving->id)
                ->orWhere('sent_by_contact_id', $leaving->id))
            ->distinct()
            ->pluck('gallery_id');

        if ($galleryIds->isEmpty()) {
            return;
        }

        $projectIds = Gallery::query()
            ->whereIn('id', $galleryIds)
            ->whereNotNull('case_id')
            ->when($handledProjectIds !== [], fn ($q) => $q->whereNotIn('case_id', $handledProjectIds))
            ->distinct()
            ->pluck('case_id');

        if ($projectIds->isEmpty()) {
            return;
        }

        ClientCase::query()
            ->whereIn('id', $projectIds)
            ->orderBy('id')
            ->get()
            ->each(fn (ClientCase $project) => $this->handSharedAlbumsOverFrom($project, $leaving));
    }

    /**
     * Clears album submission notes tenant-wide when they carry the erased
     * contact's full name or email (covers projects the contact was previously
     * detached from; other notes and free texts stay untouched).
     */
    private function scrubAlbumNotesMentioning(Contact $leaving): void
    {
        $fullName = str($leaving->name)->squish()->toString();
        $email = trim((string) $leaving->email);
        $hasName = mb_strlen($fullName) > 1 && $fullName !== '[gelöscht]';
        $hasEmail = $email !== '';

        if (! $hasName && ! $hasEmail) {
            return;
        }

        $occurs = fn (string $term, string $text): bool => preg_match('/(?<![\pL\pN])'.preg_quote($term, '/').'(?![\pL\pN])/iu', $text) === 1;

        $ids = GalleryList::query()
            ->where('is_album', true)
            ->whereNotNull('submitted_note')
            ->lockForUpdate()
            ->get(['id', 'submitted_note'])
            ->filter(function (GalleryList $album) use ($hasName, $fullName, $hasEmail, $email, $occurs): bool {
                $note = (string) $album->submitted_note;

                return ($hasName && $occurs($fullName, str($note)->squish()->toString()))
                    || ($hasEmail && $occurs($email, $note));
            })
            ->pluck('id');

        if ($ids->isNotEmpty()) {
            GalleryList::query()->whereIn('id', $ids)->update(['submitted_note' => null]);
        }
    }

    /** @return Closure(string): bool */
    private function mentionMatcher(Contact $contact, ?ClientCase $case): Closure
    {
        $words = str($contact->name)->squish()->explode(' ');
        $names = collect([trim($contact->name), $words->first().' '.$words->last(), $words->slice(1)->join(' '), ...$words])
            ->filter(fn (string $name) => mb_strlen($name) > 1 && ! in_array(mb_strtolower($name), [...self::NAME_PARTICLES, ...self::NAME_CONJUNCTIONS], true))
            ->unique();
        $occurs = fn (string $term, string $text) => preg_match('/(?<![\pL\pN])'.preg_quote($term, '/').'(?![\pL\pN])/iu', $text) === 1;
        $others = $case === null
            ? collect()
            : $case->contacts()->whereKeyNot($contact->id)->whereNull('dsgvo_erased_at')->pluck('name');
        $own = $names->reject(fn (string $name) => $others->contains(fn (string $other) => $occurs($name, $other)));

        return fn (string $text): bool => $own->contains(fn (string $name) => $occurs($name, $text))
            || (filled($contact->email) && $occurs(trim($contact->email), $text));
    }

    /** In bulk, so without model events: the palette rows and gallery reminder drafts go by hand. */
    private function deleteGalleries(ClientCase $project): void
    {
        $galleries = Gallery::where('case_id', $project->id)->get(['id', 'public_id', 'title']);
        if ($galleries->isEmpty()) {
            return;
        }

        $galleryIds = $galleries->pluck('id');
        $ids = $galleries->pluck('public_id')->all();

        foreach ($galleries as $gallery) {
            if ($gallery->title === $project->name) {
                $this->retitleGalleryNotifications($gallery->public_id, $project->name, '[gelöscht]');
            }
        }

        AutomationRun::query()
            ->where('anchorable_type', Gallery::class)
            ->whereIn('anchorable_id', $galleryIds)
            ->where('status', AutomationRunStatus::AwaitingApproval)
            ->whereNull('automation_rule_id')
            ->delete();

        Gallery::whereIn('id', $galleryIds)->delete();
        DB::afterCommit(fn () => RecordVisit::forget($ids));
    }

    /** The original stays as the record to keep; its name may carry the person's. */
    private function scrubImportedFileNames(Contact $contact): void
    {
        Invoice::query()->imported()->where('contact_id', $contact->id)->whereNotNull('file_path')->get()
            ->each(fn (Invoice $invoice) => $invoice->forceFill(['file_name' => 'dokument.'.pathinfo($invoice->file_path, PATHINFO_EXTENSION)])->save());

        CreditNote::query()->imported()->whereNotNull('file_path')->whereHas('invoice', fn ($invoice) => $invoice->where('contact_id', $contact->id))->get()
            ->each(fn (CreditNote $note) => $note->forceFill(['file_name' => 'dokument.'.pathinfo($note->file_path, PATHINFO_EXTENSION)])->save());
    }

    /** Uploaded contracts stay; other files go with their objects. */
    private function purgeLegacyDocuments(Contact $contact): void
    {
        $documents = LegacyDocument::where('contact_id', $contact->id)->ofTypes([LegacyDocumentType::Other])->lockForUpdate()->get();
        $paths = $documents->pluck('file_path')->filter()->values()->all();
        $documents->each->delete();

        PurgeDocumentObjects::dispatchIf($paths !== [], $paths)->afterCommit();
    }

    private function purgeParts(ClientCase $project, Contact $contact, RetentionPolicyData $policy, ?User $actor): void
    {
        $policy->text && Lead::where('case_id', $project->id)->update(['inquiry_text' => null]);

        if ($policy->messages) {
            Thread::where('case_id', $project->id)->delete();
            Task::where('case_id', $project->id)->delete();
            InternalNote::where('case_id', $project->id)->delete();
        }

        if ($policy->offers) {
            $this->purgeQuotes($project);
            $this->purgeFormFiles($project);
            $project->formInstances()->delete();
            InvoiceDraft::where('case_id', $project->id)->delete();
        }

        if ($policy->offers || $policy->name) {
            $this->purgeUnsignedContracts($project);
        }

        if ($policy->galleries) {
            $this->purgeStorageObjects($project);
            $this->deleteGalleries($project);
        }

        if ($policy->name) {
            $oldName = $project->name;
            $this->untitleDeletedGalleries($project);
            $this->retitleGalleries($project, 'Galerie');
            Shoot::where('case_id', $project->id)->update(['cancelled_reason' => null]);
            $project->forceFill(['name' => '[gelöscht]', 'type_other' => null, 'field_values' => null, 'close_reason' => null])->save();
            $this->scrubCaseNotifications($project, $contact, $oldName, '[gelöscht]');
            $this->projectRenames[$oldName] = '[gelöscht]';
            $this->rotateShareTokens($project, $actor);
        }
    }

    private function hasShareTokens(ClientCase $project): bool
    {
        return $project->quotes()->whereNotNull('share_token')->whereNotNull('sent_at')->exists()
            || $project->formInstances()->whereNotNull('share_token')->whereNotNull('shared_at')->exists();
    }

    /** Past the model: sent and accepted quotes refuse Eloquent updates. */
    private function rotateShareTokens(ClientCase $project, ?User $actor): void
    {
        $notifiable = 0;

        foreach (['quotes' => 'sent_at', 'formInstances' => 'shared_at'] as $relation => $sharedColumn) {
            $rows = $project->{$relation}()->whereNotNull('share_token')->get(['id', $sharedColumn]);

            foreach ($rows as $row) {
                $project->{$relation}()->whereKey($row->id)->toBase()->update(['share_token' => Str::random(40)]);

                if ($row->{$sharedColumn} !== null) {
                    $notifiable++;
                }
            }
        }

        if ($notifiable > 0) {
            $this->recordShareLinksRotated($project, $actor);
        }
    }

    private function recordShareLinksRotated(ClientCase $project, ?User $actor): void
    {
        AuditLogger::record(
            event: 'project.share_links_rotated',
            actor: $actor,
            subject: $project->public_id,
            projectId: $project->id,
        );

        app(NotifyStudio::class)(new ShareLinksInvalidated($project));
    }

    /** AURIC-344: the title of a deleted gallery may carry the name, in its note and in its file. */
    private function untitleDeletedGalleries(ClientCase $project): void
    {
        DeleteGallery::untitleNotes($project->id);
        $this->untitledExports = [...$this->untitledExports, ...$this->deletedGalleryExports($project->id)];
    }

    /** An import's original goes with its row. */
    private function purgeQuotes(ClientCase $project): void
    {
        // Quote rows, then the project row, then the quote rows again: an import
        // still being written holds a key share on the project, and the second
        // read sees it once it has committed. The project first would deadlock
        // with the actions that hold a quote row and audit against the project.
        Quote::where('case_id', $project->id)->lockForUpdate()->get(['id']);
        ClientCase::query()->whereKey($project->id)->lockForUpdate()->first();
        $quotes = Quote::where('case_id', $project->id)->lockForUpdate()->get(['id', 'file_path']);
        $paths = $quotes->pluck('file_path')->filter()->values()->all();
        Quote::whereIn('id', $quotes->pluck('id'))->delete();

        PurgeDocumentObjects::dispatchIf($paths !== [], $paths)->afterCommit();
    }

    /** Signed contracts stay for legal retention; unsigned renders go with their PDFs. */
    private function purgeUnsignedContracts(ClientCase $project): void
    {
        $contracts = $project->contracts()->whereDoesntHave('signature')->lockForUpdate()->get(['id', 'artifact_path']);
        $paths = $contracts->pluck('artifact_path')->filter()->values()->all();
        Contract::whereIn('id', $contracts->pluck('id'))->delete();

        PurgeDocumentObjects::dispatchIf($paths !== [], $paths)->afterCommit();
    }

    private function purgeFormFiles(ClientCase $project): void
    {
        $files = FormInstanceFile::query()
            ->whereIn('form_instance_field_id', FormInstanceField::query()
                ->whereIn('form_instance_id', $project->formInstances()->select('form_instances.id'))
                ->select('id'))
            ->get(['id', 'path']);
        $paths = $files->pluck('path')->all();
        FormInstanceFile::whereIn('id', $files->pluck('id'))->delete();

        PurgeDocumentObjects::dispatchIf($paths !== [], $paths)->afterCommit();
    }

    private function purgeStorageObjects(ClientCase $project): void
    {
        foreach ($project->galleries as $gallery) {
            PurgeGalleryObjects::for($gallery)->dispatchTwice();
        }

        $paths = $this->deletedGalleryExports($project->id);
        $this->purgedExports = [...$this->purgedExports, ...$paths];

        PurgeDocumentObjects::dispatchIf($paths !== [], $paths)->afterCommit();
    }

    private function scrubCaseNotifications(ClientCase $project, Contact $contact, string $oldProjectName, string $newProjectName): void
    {
        $nameSharedOnProject = $project->contacts()
            ->whereKeyNot($contact->id)
            ->whereNull('dsgvo_erased_at')
            ->where('name', $contact->name)
            ->exists();
        $genitiveSharedOnProject = $project->contacts()
            ->whereKeyNot($contact->id)
            ->whereNull('dsgvo_erased_at')
            ->where('name', $contact->name.'s')
            ->exists();

        $nameReplacement = $newProjectName !== $oldProjectName ? $newProjectName : '[gelöscht]';

        InAppNotification::query()
            ->where('notifiable_type', User::class)
            ->where('case_id', $project->id)
            ->whereNotIn('type', [AssetCommented::class, AssetFavorited::class])
            ->get()
            ->each(function (InAppNotification $notification) use ($contact, $oldProjectName, $newProjectName, $nameSharedOnProject, $genitiveSharedOnProject, $nameReplacement) {
                $data = $notification->data;
                $changed = false;

                foreach (['body', 'title'] as $key) {
                    if (! is_string($data[$key] ?? null)) {
                        continue;
                    }

                    $value = $data[$key];

                    if ($oldProjectName !== '' && $oldProjectName !== $newProjectName && str_contains($value, $oldProjectName)) {
                        $value = str_replace($oldProjectName, $newProjectName, $value);
                    }

                    if (! $nameSharedOnProject && $contact->name !== '') {
                        $value = $value === $contact->name
                            ? $nameReplacement
                            : $this->replaceWholeWord($value, $contact->name, '[gelöscht]', ! $genitiveSharedOnProject);
                    }

                    if (filled($contact->email) && stripos($value, trim($contact->email)) !== false) {
                        $value = str_ireplace(trim($contact->email), '[gelöscht]', $value);
                    }

                    if ($value !== $data[$key]) {
                        $data[$key] = $value;
                        $changed = true;
                    }
                }

                if ($changed) {
                    $notification->update(['data' => $data]);
                }
            });
    }

    private function scrubStudioNotifications(Contact $contact): void
    {
        $commentIds = array_values(array_unique($this->erasedCommentPublicIds));

        if ($commentIds !== []) {
            InAppNotification::query()
                ->where('notifiable_type', User::class)
                ->whereIn(DB::raw("data->>'comment_public_id'"), $commentIds)
                ->delete();
        }

        $contactUrl = "/kontakte/{$contact->public_id}";

        InAppNotification::query()
            ->where('notifiable_type', User::class)
            ->whereIn('type', [DsgvoRequested::class, RetentionFailed::class])
            ->where(fn (Builder $q) => $q->whereRaw("data->>'contact' = ?", [$contact->public_id])
                ->orWhereRaw("data->>'url' = ?", [$contactUrl]))
            ->delete();

        $nameShared = Contact::query()
            ->where('name', $contact->name)
            ->whereKeyNot($contact->id)
            ->whereNull('dsgvo_erased_at')
            ->exists();
        $genitiveShared = Contact::query()
            ->where('name', $contact->name.'s')
            ->whereKeyNot($contact->id)
            ->whereNull('dsgvo_erased_at')
            ->exists();

        InAppNotification::query()
            ->where('notifiable_type', User::class)
            ->whereNull('case_id')
            ->whereNotIn('type', [AssetCommented::class, AssetFavorited::class])
            ->get()
            ->each(function (InAppNotification $notification) use ($contact, $nameShared, $genitiveShared) {
                $data = $notification->data;
                $changed = false;

                foreach (['body', 'title'] as $key) {
                    if (! is_string($data[$key] ?? null)) {
                        continue;
                    }

                    $value = $this->replaceErasedStrings($data[$key], $contact, $nameShared, $genitiveShared);

                    if ($value !== $data[$key]) {
                        $data[$key] = $value;
                        $changed = true;
                    }
                }

                if ($changed) {
                    $notification->update(['data' => $data]);
                }
            });

        TelegramPending::query()
            ->get()
            ->each(function (TelegramPending $row) use ($contact, $contactUrl, $nameShared, $genitiveShared) {
                $url = (string) ($row->url ?? '');

                if (str_contains($url, $contactUrl)
                    || array_any($this->deletedProjectPublicIds, fn (string $id) => str_contains($url, $id))) {
                    $row->delete();

                    return;
                }

                $title = $this->replaceErasedStrings($row->title, $contact, $nameShared, $genitiveShared);
                $line = $row->line === null ? null : $this->replaceErasedStrings($row->line, $contact, $nameShared, $genitiveShared);

                if ($title !== $row->title || $line !== $row->line) {
                    if ($line === '[gelöscht]') {
                        $row->delete();
                    } else {
                        $row->update(['title' => $title, 'line' => $line]);
                    }
                }
            });
    }

    private function replaceErasedStrings(string $value, Contact $contact, bool $nameShared, bool $genitiveShared = false): string
    {
        foreach ($this->projectRenames as $old => $new) {
            if ($old !== '' && $old !== $new && str_contains($value, $old)) {
                $value = str_replace($old, $new, $value);
            }
        }

        if (! $nameShared && $contact->name !== '') {
            $value = $this->replaceWholeWord($value, $contact->name, '[gelöscht]', ! $genitiveShared);
        }

        if (filled($contact->email) && stripos($value, trim($contact->email)) !== false) {
            $value = str_ireplace(trim($contact->email), '[gelöscht]', $value);
        }

        return $value;
    }

    private function replaceWholeWord(string $text, string $term, string $replacement, bool $allowGenitiveS = true): string
    {
        $suffix = $allowGenitiveS ? "(?:s|['’]s?)?" : "(?:['’]s?)?";

        return preg_replace('/(?<![\pL\pN])'.preg_quote($term, '/').$suffix.'(?![\pL\pN])/u', $replacement, $text) ?? $text;
    }

    /**
     * Every file of a deleted gallery in this studio, wherever it hung:
     * shared projects, other projects and galleries without one.
     */
    private function scrubGalleryExports(Contact $contact): void
    {
        $paths = array_values(array_diff($this->deletedGalleryExports(), $this->purgedExports));
        $untitled = array_values(array_diff(array_unique($this->untitledExports), $this->purgedExports));
        $nameShared = Contact::query()->where('name', $contact->name)->whereKeyNot($contact->id)->exists();

        ScrubGalleryExports::dispatchIf($paths !== [], $paths, $contact->public_id, $nameShared ? null : hash('sha256', $contact->name), $untitled)->afterCommit();
    }

    /**
     * The audit row is the only trace of a deleted gallery, its export path
     * carries no studio and no project.
     *
     * @return list<string>
     */
    private function deletedGalleryExports(?int $projectId = null): array
    {
        return AuditLog::query()
            ->where('event', 'gallery.deleted')
            ->when($projectId, fn ($query) => $query->where('case_id', $projectId))
            ->pluck('subject')
            ->filter()
            ->unique()
            ->map(fn (string $gallery) => DeleteGallery::exportPath($gallery))
            ->values()
            ->all();
    }
}

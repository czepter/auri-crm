<?php

namespace App\Crm\Actions;

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\Contact;
use App\Crm\Models\Voucher;
use App\Crm\Support\SocialProfiles;
use App\Models\RecentView;
use App\Models\User;
use App\Support\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Visus\Cuid2\Cuid2;

class MergeContacts
{
    public const FIELDS = ['name', 'email', 'phone', 'street', 'postcode', 'city'];

    /** table.column of every foreign key to contacts, re-pointed to the survivor as is. */
    public const MOVED = [
        'leads.referred_by_contact_id',
        'tasks.contact_id',
        'quotes.accepted_by_contact_id',
        'quotes.recipient_contact_id',
        'quote_acceptances.contact_id',
        'messages.contact_id',
        'asset_favorites.contact_id',
        'private_assets.contact_id',
        'form_answers.contact_id',
        'asset_comments.contact_id',
        'inbound_messages.contact_id',
        'gallery_lists.contact_id',
        'gallery_lists.sent_by_contact_id',
        'gallery_views.contact_id',
        'form_instance_files.contact_id',
        'invoices.contact_id',
        'invoice_drafts.contact_id',
        'legacy_documents.contact_id',
        'contract_signatures.contact_id',
        'dsgvo_requests.contact_id',
        'contact_consents.contact_id',
        'vouchers.buyer_contact_id',
        'vouchers.recipient_contact_id',
    ];

    /**
     * Same, but a unique index spans the column: the duplicate's row is
     * dropped where the survivor already holds one with the same scope.
     *
     * @var array<string, list<string>>
     */
    public const MOVED_UNIQUE = [
        'case_contacts.contact_id' => ['case_id'],
        'thread_participants.contact_id' => ['thread_id'],
        'message_deliveries.contact_id' => ['message_id'],
        'contract_signers.contact_id' => ['contract_id'],
        'service_suggestions.contact_id' => ['package_id'],
        'asset_hides.contact_id' => ['gallery_id', 'asset_key'],
    ];

    /** Portal access is revoked, never transferred. */
    public const REVOKED = [
        'client_accesses.contact_id',
        'client_deep_links.contact_id',
        'contact_email_changes.contact_id',
    ];

    /** table.prefix of polymorphic references: tokens revoked, notifications moved. */
    public const MORPHS = [
        'personal_access_tokens.tokenable',
        'in_app_notifications.notifiable',
        'notification_preferences.notifiable',
    ];

    public const JSON_LISTS = ['automation_runs.contact_ids', 'workflow_drafts.contact_ids'];

    private const ADDRESS = ['street', 'postcode', 'city'];

    /** @return array<string, array<int, mixed>> */
    public static function rules(Contact $survivor): array
    {
        return [
            'duplicate' => [
                'required', 'string', 'size:24', Rule::notIn([$survivor->public_id]),
                Rule::exists('contacts', 'public_id')->where('tenant_id', config('tenancy.tenant_id')),
            ],
            'choices' => ['array:'.implode(',', self::FIELDS)],
            'choices.*' => ['in:survivor,duplicate'],
        ];
    }

    /** @param array<string, 'survivor'|'duplicate'> $choices */
    public function __invoke(Contact $survivor, Contact $duplicate, array $choices, ?User $actor = null): Contact
    {
        if ($survivor->is($duplicate)) {
            throw new InvalidArgumentException('A contact cannot be merged into itself.');
        }

        // A client accepting a quote locks quote then contact, this locks contact then quote: a deadlock retries.
        return DB::transaction(function () use ($survivor, $duplicate, $choices, $actor) {
            $locked = Contact::query()->whereIn('id', [$survivor->id, $duplicate->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            if ($locked->count() < 2 || $locked->contains(fn (Contact $contact) => $contact->isDsgvoErased())) {
                throw ValidationException::withMessages(['duplicate' => __('validation.contact_merge_unavailable')]);
            }

            $survivor = $locked[$survivor->id];
            $duplicate = $locked[$duplicate->id];
            $choices = $this->resolve($survivor, $duplicate, $choices);
            $attributes = [];

            foreach (self::FIELDS as $field) {
                if ($choices[$field] === 'duplicate') {
                    $attributes[$field] = $duplicate->{$field};
                }
            }

            $attributes['social_profiles'] = SocialProfiles::union($survivor->social_profiles, $duplicate->social_profiles);
            $attributes['portal_access_revoked_at'] = $survivor->portal_access_revoked_at ?? $duplicate->portal_access_revoked_at;

            if (array_key_exists('email', $attributes) && $attributes['email'] !== $survivor->email) {
                AuditLogger::record(
                    event: 'contact.email_changed',
                    actor: $actor,
                    subject: $survivor->public_id,
                );
            }

            $this->promoteCaseRoles($survivor, $duplicate);
            $this->mergeHearts($survivor, $duplicate);
            $this->mergeGalleryLists($survivor, $duplicate);
            $this->reconcileThreadParticipantGaps($survivor, $duplicate);

            foreach (self::MOVED_UNIQUE as $reference => $scope) {
                [$table, $column] = explode('.', $reference);
                $this->dropDuplicatesHeldBySurvivor($table, $column, $scope, $survivor, $duplicate);
            }

            foreach ([...self::MOVED, ...array_keys(self::MOVED_UNIQUE)] as $reference) {
                [$table, $column] = explode('.', $reference);
                DB::table($table)->where($column, $duplicate->id)->update([$column => $survivor->id]);
            }

            foreach (self::REVOKED as $reference) {
                [$table, $column] = explode('.', $reference);
                DB::table($table)->where($column, $duplicate->id)->delete();
            }

            $duplicate->tokens()->delete();
            $this->moveNotifications($survivor, $duplicate);
            $this->rewriteAutomationRuns($survivor, $duplicate);
            RecentView::query()->where('subject_id', $duplicate->public_id)->delete();

            $held = [$survivor->email, $duplicate->email];

            $duplicate->delete();
            $survivor->forceFill($attributes)->save();
            $this->moveSignups($held, $survivor->email, $survivor);

            AuditLogger::record(
                event: 'contact.merged',
                actor: $actor,
                context: [
                    'duplicate' => $duplicate->public_id,
                    'choices' => $choices,
                ],
                subject: $survivor->public_id,
            );

            return $survivor;
        }, 3);
    }

    /**
     * Explicit choices win. Otherwise the survivor keeps its value unless blank;
     * street, postcode and city go together so no address is stitched from two.
     *
     * @param  array<string, 'survivor'|'duplicate'>  $choices
     * @return array<string, 'survivor'|'duplicate'>
     */
    private function resolve(Contact $survivor, Contact $duplicate, array $choices): array
    {
        $blank = fn (Contact $contact, string $field) => trim((string) $contact->{$field}) === '';
        $addressEmpty = collect(self::ADDRESS)->every(fn (string $field) => $blank($survivor, $field));

        return collect(self::FIELDS)->mapWithKeys(fn (string $field) => [
            $field => $choices[$field] ?? ((in_array($field, self::ADDRESS) ? $addressEmpty : $blank($survivor, $field)) ? 'duplicate' : 'survivor'),
        ])->all();
    }

    /**
     * Keyed by address, stored lowercased (GalleryPrereleaseSignup::normalizeEmail), and Crm may not reach into Gallery.
     *
     * @param  list<?string>  $held
     */
    private function moveSignups(array $held, ?string $surviving, Contact $survivor): void
    {
        $tenantId = config('tenancy.tenant_id');
        $normalize = fn (string $email) => mb_strtolower(trim($email));
        $signups = fn () => DB::table('gallery_prerelease_signups')->where('tenant_id', $tenantId);
        $caseGalleries = DB::table('galleries')
            ->join('case_contacts', 'case_contacts.case_id', '=', 'galleries.case_id')
            ->where('galleries.tenant_id', $tenantId)
            ->where('case_contacts.contact_id', $survivor->id)
            ->distinct()
            ->get(['galleries.id', 'galleries.public_id']);

        if ($surviving === null) {
            $clientIdentifier = 'client-'.$survivor->id;

            foreach (collect($held)->filter()->map($normalize)->unique() as $address) {
                $signups()->where('email', $address)->delete();

                DB::table('gallery_email_verifications')
                    ->where('tenant_id', $tenantId)
                    ->whereRaw('lower(trim(email)) = ?', [$address])
                    ->delete();

                $oldGuests = DB::table('gallery_guests')
                    ->where('tenant_id', $tenantId)
                    ->whereRaw('lower(trim(email)) = ?', [$address])
                    ->get(['id', 'gallery_id', 'identifier']);

                $rewrittenGalleries = [];

                foreach ($oldGuests as $oldGuest) {
                    $rewrittenGalleries[$oldGuest->gallery_id] = true;
                    $this->rekeyGuestRowsToClient($tenantId, $oldGuest->identifier, $clientIdentifier, $survivor->id);
                    DB::table('gallery_guests')->where('id', $oldGuest->id)->delete();
                }

                foreach ($caseGalleries as $gallery) {
                    if (isset($rewrittenGalleries[$gallery->id])) {
                        continue;
                    }

                    $oldIdentifier = hash_hmac('sha256', $address, (string) $gallery->public_id);
                    $this->rekeyGuestRowsToClient($tenantId, $oldIdentifier, $clientIdentifier, $survivor->id);
                }
            }

            return;
        }

        $target = $normalize($surviving);

        foreach (collect($held)->filter()->map($normalize)->unique()->reject($target) as $address) {
            $signups()->where('email', $address)
                ->whereIn('gallery_id', $signups()->where('email', $target)->select('gallery_id'))
                ->delete();

            $signups()->where('email', $address)->update(['email' => $target]);

            DB::table('gallery_email_verifications')
                ->where('tenant_id', $tenantId)
                ->whereRaw('lower(trim(email)) = ?', [$address])
                ->update(['email' => $target]);

            $oldGuests = DB::table('gallery_guests')
                ->where('tenant_id', $tenantId)
                ->whereRaw('lower(trim(email)) = ?', [$address])
                ->get(['id', 'gallery_id', 'identifier', 'name', 'confirmed_at']);

            $rewrittenGalleries = [];

            foreach ($oldGuests as $oldGuest) {
                $galleryPublicId = (string) DB::table('galleries')->where('id', $oldGuest->gallery_id)->value('public_id');
                $newIdentifier = hash_hmac('sha256', $target, $galleryPublicId);
                $rewrittenGalleries[$oldGuest->gallery_id] = true;

                DB::table('asset_comments')
                    ->where('tenant_id', $tenantId)
                    ->where('guest_identifier', $oldGuest->identifier)
                    ->update(['guest_identifier' => $newIdentifier]);

                DB::table('asset_favorites')
                    ->where('tenant_id', $tenantId)
                    ->where('guest_identifier', $oldGuest->identifier)
                    ->whereExists(fn ($kept) => $kept->from('asset_favorites as kept')
                        ->where('kept.tenant_id', $tenantId)
                        ->where('kept.guest_identifier', $newIdentifier)
                        ->whereColumn('kept.gallery_version_id', 'asset_favorites.gallery_version_id')
                        ->whereColumn('kept.asset_key', 'asset_favorites.asset_key'))
                    ->delete();

                DB::table('asset_favorites')
                    ->where('tenant_id', $tenantId)
                    ->where('guest_identifier', $oldGuest->identifier)
                    ->update(['guest_identifier' => $newIdentifier]);

                DB::table('download_events')
                    ->where('tenant_id', $tenantId)
                    ->where('requester_identifier', $oldGuest->identifier)
                    ->update(['requester_identifier' => $newIdentifier]);

                $existingTarget = DB::table('gallery_guests')
                    ->where('tenant_id', $tenantId)
                    ->where('gallery_id', $oldGuest->gallery_id)
                    ->whereRaw('lower(trim(email)) = ?', [$target])
                    ->first(['id', 'name', 'confirmed_at']);

                if ($existingTarget !== null) {
                    DB::table('gallery_download_links')
                        ->where('gallery_guest_id', $oldGuest->id)
                        ->update(['gallery_guest_id' => $existingTarget->id]);

                    DB::table('zip_build_waiters')
                        ->where('tenant_id', $tenantId)
                        ->where('gallery_guest_id', $oldGuest->id)
                        ->whereExists(fn ($kept) => $kept->from('zip_build_waiters as kept')
                            ->where('kept.tenant_id', $tenantId)
                            ->where('kept.gallery_guest_id', $existingTarget->id)
                            ->whereColumn('kept.zip_build_id', 'zip_build_waiters.zip_build_id'))
                        ->delete();

                    DB::table('zip_build_waiters')
                        ->where('tenant_id', $tenantId)
                        ->where('gallery_guest_id', $oldGuest->id)
                        ->update(['gallery_guest_id' => $existingTarget->id]);

                    $patch = [];
                    if ($existingTarget->name === null && $oldGuest->name !== null) {
                        $patch['name'] = $oldGuest->name;
                    }
                    if ($existingTarget->confirmed_at === null && $oldGuest->confirmed_at !== null) {
                        $patch['confirmed_at'] = $oldGuest->confirmed_at;
                    }
                    if ($patch !== []) {
                        DB::table('gallery_guests')->where('id', $existingTarget->id)->update($patch);
                    }

                    DB::table('gallery_guests')->where('id', $oldGuest->id)->delete();
                } else {
                    DB::table('gallery_guests')
                        ->where('id', $oldGuest->id)
                        ->update(['email' => $target, 'identifier' => $newIdentifier]);
                }
            }

            foreach ($caseGalleries as $gallery) {
                if (isset($rewrittenGalleries[$gallery->id])) {
                    continue;
                }

                $oldIdentifier = hash_hmac('sha256', $address, (string) $gallery->public_id);
                $newIdentifier = hash_hmac('sha256', $target, (string) $gallery->public_id);

                DB::table('download_events')
                    ->where('tenant_id', $tenantId)
                    ->where('requester_identifier', $oldIdentifier)
                    ->update(['requester_identifier' => $newIdentifier]);
            }
        }
    }

    private function rekeyGuestRowsToClient(string $tenantId, string $oldIdentifier, string $clientIdentifier, int $survivorId): void
    {
        DB::table('asset_comments')
            ->where('tenant_id', $tenantId)
            ->where('guest_identifier', $oldIdentifier)
            ->update(['contact_id' => $survivorId, 'guest_identifier' => $clientIdentifier]);

        DB::table('asset_favorites')
            ->where('tenant_id', $tenantId)
            ->where('guest_identifier', $oldIdentifier)
            ->whereExists(fn ($kept) => $kept->from('asset_favorites as kept')
                ->where('kept.tenant_id', $tenantId)
                ->where(fn ($q) => $q->where('kept.guest_identifier', $clientIdentifier)->orWhere('kept.contact_id', $survivorId))
                ->whereColumn('kept.gallery_version_id', 'asset_favorites.gallery_version_id')
                ->whereColumn('kept.asset_key', 'asset_favorites.asset_key'))
            ->delete();

        DB::table('asset_favorites')
            ->where('tenant_id', $tenantId)
            ->where('guest_identifier', $oldIdentifier)
            ->update(['contact_id' => $survivorId, 'guest_identifier' => $clientIdentifier]);

        DB::table('download_events')
            ->where('tenant_id', $tenantId)
            ->where('requester_identifier', $oldIdentifier)
            ->update(['requester_identifier' => $clientIdentifier]);
    }

    /** A client's heart is keyed by 'client-<contact id>' (Portal GalleryController::heartMark), unique per picture. */
    private function mergeHearts(Contact $survivor, Contact $duplicate): void
    {
        $hearts = fn () => DB::table('asset_favorites')->where('tenant_id', config('tenancy.tenant_id'));

        $hearts()->where('guest_identifier', 'client-'.$duplicate->id)
            ->whereExists(fn ($kept) => $kept->from('asset_favorites as kept')
                ->where('kept.guest_identifier', 'client-'.$survivor->id)
                ->whereColumn('kept.gallery_version_id', 'asset_favorites.gallery_version_id')
                ->whereColumn('kept.asset_key', 'asset_favorites.asset_key'))
            ->delete();

        $hearts()->where('guest_identifier', 'client-'.$duplicate->id)->update(['guest_identifier' => 'client-'.$survivor->id]);
    }

    /**
     * One unnamed list and one album per contact and gallery (GalleryList::unnamedFor/albumFor).
     * Where both hold one, the unnamed lists fuse and the album furthest along stays the album.
     */
    private function mergeGalleryLists(Contact $survivor, Contact $duplicate): void
    {
        $tenantId = config('tenancy.tenant_id');
        $lists = fn (int $contact) => DB::table('gallery_lists')->where('tenant_id', $tenantId)->where('contact_id', $contact)->orderBy('id')->get();
        $unnamed = fn ($list) => $list->name === null && ! $list->is_album;
        $kept = $lists($survivor->id);

        foreach ($lists($duplicate->id) as $theirs) {
            if (! $unnamed($theirs)) {
                continue;
            }

            $mine = $kept->first(fn ($list) => $list->gallery_id === $theirs->gallery_id && $unnamed($list));
            if ($mine === null) {
                continue;
            }

            $position = (int) DB::table('gallery_list_items')->where('gallery_list_id', $mine->id)->max('position');

            DB::table('gallery_list_items')
                ->where('gallery_list_id', $theirs->id)
                ->whereNotIn('asset_key', DB::table('gallery_list_items')->where('gallery_list_id', $mine->id)->select('asset_key'))
                ->orderBy('position')->orderBy('id')->get(['id'])
                ->each(fn ($item, int $index) => DB::table('gallery_list_items')->where('id', $item->id)->update(['gallery_list_id' => $mine->id, 'position' => $position + $index + 1]));

            DB::table('tasks')->where('gallery_list_id', $theirs->id)->update(['gallery_list_id' => $mine->id]);
            DB::table('gallery_lists')->where('id', $theirs->id)->delete();
        }

        $rank = fn ($list): array => [
            match (true) {
                $list->accepted_at !== null => 3,
                $list->sent_at !== null => 2,
                $list->reopened_at !== null => 1,
                default => 0,
            },
            $list->reopened_at !== null ? (strtotime((string) $list->reopened_at) ?: 0) : 0,
            $list->contact_id === $survivor->id ? 1 : 0,
            -$list->id,
        ];

        DB::table('gallery_lists')
            ->where('tenant_id', $tenantId)
            ->whereIn('contact_id', [$survivor->id, $duplicate->id])
            ->where('is_album', true)
            ->orderBy('id')
            ->get()
            ->groupBy('gallery_id')
            ->filter(fn ($group) => $group->count() > 1)
            ->each(function ($group) use ($rank): void {
                $winner = $group->sortByDesc($rank)->first();
                $loserIds = $group->where('id', '!=', $winner->id)->pluck('id')->all();

                DB::table('gallery_lists')->whereIn('id', $loserIds)->update([
                    'is_album' => false,
                    'sent_at' => null,
                    'sent_by_contact_id' => null,
                    'accepted_at' => null,
                    'accepted_by_user_id' => null,
                    'submitted_note' => null,
                    'reopened_at' => null,
                ]);
            });
    }

    /** On a case both sit on, the survivor keeps one row, with the more significant role. */
    private function promoteCaseRoles(Contact $survivor, Contact $duplicate): void
    {
        $rank = array_flip(array_column(CaseContactRole::cases(), 'value'));
        $rankOf = fn (string $role): int => $rank[$role] ?? count($rank);
        $held = DB::table('case_contacts')->where('contact_id', $survivor->id)->get(['id', 'case_id', 'role'])->groupBy('case_id');

        DB::table('case_contacts')
            ->where('contact_id', $duplicate->id)
            ->whereIn('case_id', $held->keys())
            ->get(['id', 'case_id', 'role'])
            ->each(function ($row) use ($held, $rankOf) {
                $best = $held[$row->case_id]->sortBy(fn ($kept) => $rankOf($kept->role))->first();

                if ($rankOf($row->role) < $rankOf($best->role)) {
                    DB::table('case_contacts')->where('id', $row->id)->delete();
                    DB::table('case_contacts')->where('id', $best->id)->update(['role' => $row->role]);
                }
            });
    }

    /**
     * Reconciles participant gaps across both contacts: excludes voucher
     * recipients (Beschenkt), preserves intervals where both were absent, and
     * closes open gaps only when the merged contact stays an active case client
     * or inherits an active participant on the thread.
     */
    private function reconcileThreadParticipantGaps(Contact $survivor, Contact $duplicate): void
    {
        $activeCaseIds = DB::table('case_contacts')
            ->whereIn('contact_id', [$survivor->id, $duplicate->id])
            ->where('role', '!=', Voucher::RECIPIENT_ROLE)
            ->distinct()
            ->pluck('case_id')
            ->all();

        $survivorParticipants = DB::table('thread_participants as p')
            ->join('threads as t', 't.id', '=', 'p.thread_id')
            ->where('p.contact_id', $survivor->id)
            ->get(['p.id', 'p.thread_id', 'p.contact_id', 'p.created_at', 't.case_id'])
            ->keyBy('thread_id');

        $duplicateParticipants = DB::table('thread_participants as p')
            ->join('threads as t', 't.id', '=', 'p.thread_id')
            ->where('p.contact_id', $duplicate->id)
            ->get(['p.id', 'p.thread_id', 'p.contact_id', 'p.created_at', 't.case_id'])
            ->keyBy('thread_id');

        $tenantId = config('tenancy.tenant_id');
        $now = CarbonImmutable::now();

        foreach ($survivorParticipants as $threadId => $sp) {
            $dp = $duplicateParticipants->get($threadId);

            if ($dp !== null) {
                $merged = $this->intersectParticipantGaps(
                    $this->effectiveParticipantGaps($threadId, $sp),
                    $this->effectiveParticipantGaps($threadId, $dp),
                );

                $isActiveOnCase = $sp->case_id !== null && in_array($sp->case_id, $activeCaseIds, true);

                if ($isActiveOnCase) {
                    $maxId = (int) (DB::table('messages')->where('thread_id', $threadId)->max('id') ?? 0);
                    $merged = array_map(
                        fn (array $gap) => $gap['ended_at'] === null
                            ? [...$gap, 'ended_at' => $now, 'until_message_id' => $maxId]
                            : $gap,
                        $merged,
                    );
                }

                DB::table('thread_participant_gaps')->where('thread_participant_id', $sp->id)->delete();

                foreach ($merged as $gap) {
                    DB::table('thread_participant_gaps')->insert([
                        'tenant_id' => $tenantId,
                        'public_id' => (string) new Cuid2,
                        'thread_participant_id' => $sp->id,
                        'started_at' => $gap['started_at'],
                        'after_message_id' => $gap['after_message_id'],
                        'ended_at' => $gap['ended_at'],
                        'until_message_id' => $gap['until_message_id'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                continue;
            }

            if ($sp->case_id !== null && in_array($sp->case_id, $activeCaseIds, true)) {
                $this->closeOpenParticipantGap($sp->id, $threadId, $now);
            }
        }

        foreach ($duplicateParticipants as $threadId => $dp) {
            if ($survivorParticipants->has($threadId)) {
                continue;
            }

            if ($dp->case_id !== null && in_array($dp->case_id, $activeCaseIds, true)) {
                $this->closeOpenParticipantGap($dp->id, $threadId, $now);
            }
        }
    }

    /**
     * @return list<array{after_message_id: int, until_message_id: ?int, started_at: CarbonImmutable, ended_at: ?CarbonImmutable}>
     */
    private function effectiveParticipantGaps(int $threadId, object $participant): array
    {
        $gaps = DB::table('thread_participant_gaps')
            ->where('thread_participant_id', $participant->id)
            ->orderBy('after_message_id')
            ->get(['after_message_id', 'until_message_id', 'started_at', 'ended_at'])
            ->map(fn ($row) => [
                'after_message_id' => (int) $row->after_message_id,
                'until_message_id' => $row->until_message_id === null ? null : (int) $row->until_message_id,
                'started_at' => CarbonImmutable::parse($row->started_at),
                'ended_at' => $row->ended_at === null ? null : CarbonImmutable::parse($row->ended_at),
            ])
            ->all();

        $firstOwn = DB::table('messages')
            ->where('thread_id', $threadId)
            ->where('contact_id', $participant->contact_id)
            ->orderBy('id')
            ->first(['id', 'created_at']);

        // Strict `<` prevents hiding a staff reply created in the same second as this participant.
        $beforeCreated = (int) (DB::table('messages')
            ->where('thread_id', $threadId)
            ->where('created_at', '<', $participant->created_at)
            ->max('id') ?? 0);

        if ($firstOwn !== null && $firstOwn->created_at === $participant->created_at) {
            $beforeOwn = (int) (DB::table('messages')
                ->where('thread_id', $threadId)
                ->where('id', '<', $firstOwn->id)
                ->where('created_at', '<=', $participant->created_at)
                ->max('id') ?? 0);
            $beforeCreated = max($beforeCreated, $beforeOwn);
        }

        if ($firstOwn !== null) {
            $beforeCreated = min($beforeCreated, (int) $firstOwn->id - 1);
        }

        if ($beforeCreated > 0) {
            array_unshift($gaps, [
                'after_message_id' => 0,
                'until_message_id' => $beforeCreated,
                'started_at' => CarbonImmutable::createFromTimestampUTC(0),
                'ended_at' => CarbonImmutable::parse($participant->created_at),
            ]);
        }

        return $gaps;
    }

    /**
     * @param  list<array{after_message_id: int, until_message_id: ?int, started_at: CarbonImmutable, ended_at: ?CarbonImmutable}>  $left
     * @param  list<array{after_message_id: int, until_message_id: ?int, started_at: CarbonImmutable, ended_at: ?CarbonImmutable}>  $right
     * @return list<array{after_message_id: int, until_message_id: ?int, started_at: CarbonImmutable, ended_at: ?CarbonImmutable}>
     */
    private function intersectParticipantGaps(array $left, array $right): array
    {
        $result = [];

        foreach ($left as $a) {
            foreach ($right as $b) {
                $after = max($a['after_message_id'], $b['after_message_id']);
                $until = match (true) {
                    $a['until_message_id'] === null => $b['until_message_id'],
                    $b['until_message_id'] === null => $a['until_message_id'],
                    default => min($a['until_message_id'], $b['until_message_id']),
                };

                $started = $a['started_at']->greaterThan($b['started_at']) ? $a['started_at'] : $b['started_at'];
                $ended = match (true) {
                    $a['ended_at'] === null => $b['ended_at'],
                    $b['ended_at'] === null => $a['ended_at'],
                    default => $a['ended_at']->lessThan($b['ended_at']) ? $a['ended_at'] : $b['ended_at'],
                };

                if ($ended !== null) {
                    if ($ended->lessThan($started)) {
                        $ended = $started;
                    }

                    if ($until !== null && $until <= $after && $ended->lessThanOrEqualTo($started)) {
                        continue;
                    }
                }

                $result[] = [
                    'after_message_id' => $after,
                    'until_message_id' => $until,
                    'started_at' => $started,
                    'ended_at' => $ended,
                ];
            }
        }

        return $result;
    }

    private function closeOpenParticipantGap(int $participantId, int $threadId, CarbonImmutable $now): void
    {
        $hasOpen = DB::table('thread_participant_gaps')
            ->where('thread_participant_id', $participantId)
            ->whereNull('ended_at')
            ->exists();

        if (! $hasOpen) {
            return;
        }

        $maxId = (int) (DB::table('messages')->where('thread_id', $threadId)->max('id') ?? 0);

        DB::table('thread_participant_gaps')
            ->where('thread_participant_id', $participantId)
            ->whereNull('ended_at')
            ->update([
                'ended_at' => $now,
                'until_message_id' => $maxId,
                'updated_at' => $now,
            ]);
    }

    /** @param list<string> $scope */
    private function dropDuplicatesHeldBySurvivor(string $table, string $column, array $scope, Contact $survivor, Contact $duplicate): void
    {
        DB::table($table)
            ->where($column, $duplicate->id)
            ->whereExists(function ($kept) use ($table, $column, $scope, $survivor) {
                $kept->from("{$table} as kept")->where("kept.{$column}", $survivor->id);

                foreach ($scope as $key) {
                    $kept->whereColumn("kept.{$key}", "{$table}.{$key}");
                }
            })
            ->delete();
    }

    private function moveNotifications(Contact $survivor, Contact $duplicate): void
    {
        DB::table('notification_preferences')
            ->where('notifiable_type', Contact::class)
            ->where('notifiable_id', $duplicate->id)
            ->whereExists(fn ($kept) => $kept->from('notification_preferences as kept')
                ->where('kept.notifiable_type', Contact::class)
                ->where('kept.notifiable_id', $survivor->id)
                ->whereColumn('kept.notification_class', 'notification_preferences.notification_class')
                ->whereColumn('kept.channel', 'notification_preferences.channel'))
            ->delete();

        foreach (['notification_preferences', 'in_app_notifications'] as $table) {
            DB::table($table)
                ->where('notifiable_type', Contact::class)
                ->where('notifiable_id', $duplicate->id)
                ->update(['notifiable_id' => $survivor->id]);
        }
    }

    private function rewriteAutomationRuns(Contact $survivor, Contact $duplicate): void
    {
        foreach (['automation_runs', 'workflow_drafts'] as $table) {
            DB::table($table)
                ->whereJsonContains('contact_ids', $duplicate->id)
                ->get(['id', 'contact_ids'])
                ->each(fn ($row) => DB::table($table)->where('id', $row->id)->update([
                    'contact_ids' => json_encode(collect(json_decode($row->contact_ids))
                        ->map(fn (int $id) => $id === $duplicate->id ? $survivor->id : $id)
                        ->unique()->values()->all()),
                ]));
        }
    }
}

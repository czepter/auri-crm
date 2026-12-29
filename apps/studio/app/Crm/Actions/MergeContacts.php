<?php

namespace App\Crm\Actions;

use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\Contact;
use App\Crm\Support\SocialProfiles;
use App\Models\RecentView;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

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
            $this->moveSignups($held, $survivor->email);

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
    private function moveSignups(array $held, ?string $surviving): void
    {
        if ($surviving === null) {
            return;
        }

        $normalize = fn (string $email) => mb_strtolower(trim($email));
        $target = $normalize($surviving);
        $signups = fn () => DB::table('gallery_prerelease_signups')->where('tenant_id', config('tenancy.tenant_id'));

        foreach (collect($held)->filter()->map($normalize)->unique()->reject($target) as $address) {
            $signups()->where('email', $address)
                ->whereIn('gallery_id', $signups()->where('email', $target)->select('gallery_id'))
                ->delete();

            $signups()->where('email', $address)->update(['email' => $target]);
        }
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
     * Closes open participant gaps when the merge re-attaches a contact to a
     * case or absorbs an active duplicate participant on the same thread.
     */
    private function reconcileThreadParticipantGaps(Contact $survivor, Contact $duplicate): void
    {
        $survivorCaseIds = DB::table('case_contacts')->where('contact_id', $survivor->id)->pluck('case_id')->all();
        $duplicateCaseIds = DB::table('case_contacts')->where('contact_id', $duplicate->id)->pluck('case_id')->all();

        $survivorOpenGaps = DB::table('thread_participant_gaps as g')
            ->join('thread_participants as p', 'p.id', '=', 'g.thread_participant_id')
            ->join('threads as t', 't.id', '=', 'p.thread_id')
            ->where('p.contact_id', $survivor->id)
            ->whereNull('g.ended_at')
            ->select(['g.id', 'g.started_at', 'g.after_message_id', 'p.thread_id', 't.case_id'])
            ->get();

        foreach ($survivorOpenGaps as $gap) {
            $dupParticipant = DB::table('thread_participants as p')
                ->where('p.thread_id', $gap->thread_id)
                ->where('p.contact_id', $duplicate->id)
                ->whereNotExists(fn ($sub) => $sub
                    ->from('thread_participant_gaps as dg')
                    ->whereColumn('dg.thread_participant_id', 'p.id')
                    ->whereNull('dg.ended_at'))
                ->first(['p.id', 'p.created_at']);

            if ($dupParticipant !== null) {
                $firstDupMsgId = DB::table('messages')
                    ->where('thread_id', $gap->thread_id)
                    ->where('contact_id', $duplicate->id)
                    ->min('id');
                $beforeDupCreated = (int) (DB::table('messages')
                    ->where('thread_id', $gap->thread_id)
                    ->where('created_at', '<=', $dupParticipant->created_at)
                    ->max('id') ?? 0);
                $untilId = $firstDupMsgId !== null
                    ? min($beforeDupCreated, (int) $firstDupMsgId - 1)
                    : $beforeDupCreated;

                if ($untilId <= (int) $gap->after_message_id) {
                    DB::table('thread_participant_gaps')->where('id', $gap->id)->delete();
                } else {
                    $endedAt = $dupParticipant->created_at >= $gap->started_at ? $dupParticipant->created_at : $gap->started_at;
                    DB::table('thread_participant_gaps')->where('id', $gap->id)->update([
                        'ended_at' => $endedAt,
                        'until_message_id' => $untilId,
                        'updated_at' => now(),
                    ]);
                }

                continue;
            }

            if ($gap->case_id !== null && in_array($gap->case_id, $duplicateCaseIds, true)) {
                $maxId = (int) (DB::table('messages')->where('thread_id', $gap->thread_id)->max('id') ?? 0);
                DB::table('thread_participant_gaps')->where('id', $gap->id)->update([
                    'ended_at' => now(),
                    'until_message_id' => $maxId,
                    'updated_at' => now(),
                ]);
            }
        }

        if ($survivorCaseIds === []) {
            return;
        }

        $duplicateOpenGaps = DB::table('thread_participant_gaps as g')
            ->join('thread_participants as p', 'p.id', '=', 'g.thread_participant_id')
            ->join('threads as t', 't.id', '=', 'p.thread_id')
            ->where('p.contact_id', $duplicate->id)
            ->whereNull('g.ended_at')
            ->whereIn('t.case_id', $survivorCaseIds)
            ->whereNotExists(fn ($sub) => $sub
                ->from('thread_participants as sp')
                ->whereColumn('sp.thread_id', 'p.thread_id')
                ->where('sp.contact_id', $survivor->id))
            ->select(['g.id', 'p.thread_id'])
            ->get();

        foreach ($duplicateOpenGaps as $gap) {
            $maxId = (int) (DB::table('messages')->where('thread_id', $gap->thread_id)->max('id') ?? 0);
            DB::table('thread_participant_gaps')->where('id', $gap->id)->update([
                'ended_at' => now(),
                'until_message_id' => $maxId,
                'updated_at' => now(),
            ]);
        }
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

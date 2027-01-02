<?php

use App\Crm\Actions\MergeContacts;
use App\Crm\Actions\RemoveCaseContact;
use App\Crm\Enums\CaseContactRole;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\Lead;
use App\Crm\Models\Task;
use App\Crm\Models\Voucher;
use App\Engagement\Actions\PostMessage;
use App\Engagement\Actions\StartThread;
use App\Engagement\Models\Message;
use App\Engagement\Models\ThreadParticipant;
use App\Engagement\Notifications\StaffReplyPosted;
use App\Enums\StaffRole;
use App\Gallery\Models\AssetFavorite;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryGuest;
use App\Gallery\Models\GalleryList;
use App\Gallery\Models\GalleryListItem;
use App\Gallery\Models\GalleryPrereleaseSignup;
use App\Gallery\Models\GalleryVersion;
use App\Media\Models\DownloadEvent;
use App\Media\Models\ZipBuild;
use App\Models\AuditLog;
use App\Models\RecentView;
use App\Models\User;
use App\Portal\Models\ClientAccess;
use App\Privacy\Actions\EraseContactDsgvo;
use App\Privacy\Actions\ExportContactDsgvoData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function references(string $sql): array
{
    return collect(DB::select($sql))->pluck('ref')->sort()->values()->all();
}

it('handles every foreign key that points at contacts', function () {
    $foreignKeys = references(<<<'SQL'
        select k.conrelid::regclass::text || '.' || a.attname as ref
        from pg_constraint k
        join pg_attribute a on a.attrelid = k.conrelid and a.attnum = any (k.conkey)
        where k.contype = 'f' and k.confrelid = 'contacts'::regclass
    SQL);

    $handled = collect([...MergeContacts::MOVED, ...array_keys(MergeContacts::MOVED_UNIQUE), ...MergeContacts::REVOKED])->sort()->values()->all();

    expect($foreignKeys)->toBe($handled);
});

it('handles every polymorphic and json reference to a contact', function () {
    $morphs = references(<<<'SQL'
        select t.table_name || '.' || regexp_replace(t.column_name, '_type$', '') as ref
        from information_schema.columns t
        join information_schema.columns i
          on i.table_schema = t.table_schema and i.table_name = t.table_name
         and i.column_name = regexp_replace(t.column_name, '_type$', '') || '_id'
        where t.table_schema = 'public' and t.column_name like '%\_type'
    SQL);

    // Morphs that never hold a Contact: shoot/case anchors, staff principals, spatie roles.
    $foreign = ['automation_runs.anchorable', 'idempotency_keys.principal', 'model_has_permissions.model', 'model_has_roles.model'];

    $lists = references(<<<'SQL'
        select table_name || '.' || column_name as ref
        from information_schema.columns
        where table_schema = 'public' and data_type in ('json', 'jsonb') and column_name like '%contact%'
    SQL);

    expect(array_values(array_diff($morphs, $foreign)))->toBe(collect(MergeContacts::MORPHS)->sort()->values()->all())
        ->and($lists)->toBe(MergeContacts::JSON_LISTS);
});

it('merges the chosen fields, drops colliding rows and revokes the duplicate portal access', function () {
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);

    $survivor = Contact::factory()->create([
        'name' => 'Anna Beispiel', 'email' => 'anna@example.test', 'phone' => '0171 111', 'city' => 'Jena',
        'social_profiles' => [['platform' => 'instagram', 'value' => '@anna']],
    ]);
    $duplicate = Contact::factory()->create([
        'name' => 'Anna B.', 'email' => 'anna.b@example.test', 'phone' => '0171 222', 'city' => 'Berlin',
        'social_profiles' => [['platform' => 'instagram', 'value' => '@ANNA'], ['platform' => 'tiktok', 'value' => '@anna.b']],
    ]);

    $shared = ClientCase::factory()->create();
    $shared->attachContact($survivor, CaseContactRole::Partner);
    $shared->attachContact($duplicate, CaseContactRole::Partner);
    $only = ClientCase::factory()->create();
    $only->attachContact($duplicate, CaseContactRole::Primary);

    $task = Task::factory()->create(['contact_id' => $duplicate->id]);

    $link = ClientAccess::create(['contact_id' => $duplicate->id, 'token_hash' => ClientAccess::hash('dup'), 'expires_at' => now()->addHour()]);
    $keep = ClientAccess::create(['contact_id' => $survivor->id, 'token_hash' => ClientAccess::hash('keep'), 'expires_at' => now()->addHour()]);
    $duplicate->createToken('guest');

    $this->actingAs($staff, 'staff')
        ->post("/kontakte/{$survivor->public_id}/zusammenfuehren", [
            'duplicate' => $duplicate->public_id,
            'choices' => ['name' => 'duplicate', 'email' => 'duplicate', 'phone' => 'survivor'],
        ])
        ->assertRedirect("/kontakte/{$survivor->public_id}");

    $merged = $survivor->fresh();

    expect(Contact::find($duplicate->id))->toBeNull()
        ->and($merged->only(['name', 'email', 'phone', 'city']))->toBe(['name' => 'Anna B.', 'email' => 'anna.b@example.test', 'phone' => '0171 111', 'city' => 'Jena'])
        ->and($merged->social_profiles)->toEqual([['platform' => 'instagram', 'value' => '@anna'], ['platform' => 'tiktok', 'value' => '@anna.b']])
        ->and($shared->contacts()->pluck('contacts.id')->all())->toBe([$survivor->id])
        ->and($only->contacts()->pluck('contacts.id')->all())->toBe([$survivor->id])
        ->and($task->fresh()->contact_id)->toBe($survivor->id)
        ->and(ClientAccess::find($link->id))->toBeNull()
        ->and(ClientAccess::find($keep->id))->not->toBeNull()
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $duplicate->id)->where('tokenable_type', Contact::class)->exists())->toBeFalse()
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $survivor->id)->exists())->toBeFalse();

    $audit = AuditLog::where('event', 'contact.merged')->sole();

    expect($audit->subject)->toBe($survivor->public_id)
        ->and($audit->context['duplicate'])->toBe($duplicate->public_id)
        ->and($audit->context['choices'])->toMatchArray(['name' => 'duplicate', 'email' => 'duplicate', 'phone' => 'survivor']);
});

it('refuses a contributor, the same contact twice and an erased contact', function () {
    $survivor = Contact::factory()->create();
    $duplicate = Contact::factory()->create();
    $erased = Contact::factory()->create(['dsgvo_erased_at' => now()]);

    $this->actingAs(User::factory()->withMfa()->create(['role' => StaffRole::Contributor]), 'staff')
        ->post("/kontakte/{$survivor->public_id}/zusammenfuehren", ['duplicate' => $duplicate->public_id])
        ->assertForbidden();

    $this->actingAs(User::factory()->withMfa()->create(['role' => StaffRole::Admin]), 'staff')
        ->post("/kontakte/{$survivor->public_id}/zusammenfuehren", ['duplicate' => $survivor->public_id])
        ->assertSessionHasErrors('duplicate');

    $this->post("/kontakte/{$survivor->public_id}/zusammenfuehren", ['duplicate' => $erased->public_id])
        ->assertSessionHasErrors('duplicate');

    $this->post("/kontakte/{$survivor->public_id}/zusammenfuehren", ['duplicate' => $duplicate->public_id, 'choices' => ['salary' => 'duplicate']])
        ->assertSessionHasErrors('choices');

    expect(Contact::count())->toBe(3);
});

it('keeps one case row with the more significant role, audits the email and caps the profiles', function () {
    $survivor = Contact::factory()->create([
        'email' => 'a@example.test',
        'social_profiles' => collect(range(1, 8))->map(fn (int $n) => ['platform' => 'instagram', 'value' => "@a{$n}"])->all(),
    ]);
    $duplicate = Contact::factory()->create([
        'email' => 'b@example.test',
        'social_profiles' => collect(range(1, 8))->map(fn (int $n) => ['platform' => 'tiktok', 'value' => "@b{$n}"])->all(),
    ]);

    $case = ClientCase::factory()->create();
    $case->attachContact($survivor, CaseContactRole::Partner);
    $case->attachContact($duplicate, CaseContactRole::Primary);

    $admin = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);

    $this->actingAs($admin, 'staff')
        ->post("/kontakte/{$survivor->public_id}/zusammenfuehren", ['duplicate' => $duplicate->public_id, 'choices' => ['email' => 'duplicate']])
        ->assertRedirect();

    $rows = DB::table('case_contacts')->where('case_id', $case->id)->get();
    $emailAudit = AuditLog::where('event', 'contact.email_changed')->sole();

    expect($rows)->toHaveCount(1)
        ->and($rows->sole()->contact_id)->toBe($survivor->id)
        ->and($rows->sole()->role)->toBe('primary')
        ->and($survivor->fresh()->social_profiles)->toHaveCount(10)
        ->and($survivor->fresh()->social_profiles[0])->toEqual(['platform' => 'instagram', 'value' => '@a1'])
        ->and($emailAudit->actor_id)->toBe($admin->id)
        ->and($emailAudit->subject)->toBe($survivor->public_id)
        ->and($emailAudit->created_at)->not->toBeNull()
        ->and($emailAudit->context)->toBe([])
        ->and(AuditLog::query()->get()->toJson())->not->toContain('a@example.test')->not->toContain('b@example.test');
});

it('refuses a manager without the DSGVO capability', function () {
    $survivor = Contact::factory()->create();
    $duplicate = Contact::factory()->create();
    $manager = User::factory()->withMfa()->create(['role' => StaffRole::Manager]);

    $this->actingAs($manager, 'staff')
        ->post("/kontakte/{$survivor->public_id}/zusammenfuehren", ['duplicate' => $duplicate->public_id])
        ->assertForbidden();
    $this->get("/kontakte/{$survivor->public_id}/zusammenfuehren/{$duplicate->public_id}")->assertForbidden();

    expect(Contact::count())->toBe(2);
});

it('keeps the survivor unless blank and takes an address only as a whole', function () {
    $survivor = Contact::factory()->create(['name' => 'Anna', 'email' => 'anna@example.test', 'phone' => null, 'street' => null, 'postcode' => null, 'city' => 'Jena']);
    $duplicate = Contact::factory()->create(['name' => 'Anna B.', 'email' => 'b@example.test', 'phone' => '0171 222', 'street' => 'Weg 1', 'postcode' => '07743', 'city' => 'Berlin']);
    $empty = Contact::factory()->create(['street' => null, 'postcode' => null, 'city' => null]);
    $other = Contact::factory()->create(['street' => 'Ring 2', 'postcode' => '10115', 'city' => 'Berlin']);

    app(MergeContacts::class)($survivor, $duplicate, []);
    app(MergeContacts::class)($empty, $other, ['postcode' => 'survivor']);

    expect($survivor->fresh()->only(['name', 'email', 'phone', 'street', 'postcode', 'city']))
        ->toBe(['name' => 'Anna', 'email' => 'anna@example.test', 'phone' => '0171 222', 'street' => null, 'postcode' => null, 'city' => 'Jena'])
        ->and($empty->fresh()->only(['street', 'postcode', 'city']))->toBe(['street' => 'Ring 2', 'postcode' => null, 'city' => 'Berlin'])
        ->and(AuditLog::where('subject', $survivor->public_id)->where('event', 'contact.merged')->sole()->context['choices'])
        ->toMatchArray(['name' => 'survivor', 'phone' => 'duplicate', 'street' => 'survivor']);
});

it('moves pre-release signups to the surviving address in both directions and drops collisions', function (string $choice, string $kept, string $gone) {
    $gallery = Gallery::factory()->create();
    $other = Gallery::factory()->create();
    $survivor = Contact::factory()->create(['email' => 'anna@example.test']);
    $duplicate = Contact::factory()->create(['email' => 'b@example.test']);

    $signup = fn (Gallery $gallery, string $email) => GalleryPrereleaseSignup::query()->insert([
        'tenant_id' => $gallery->tenant_id, 'gallery_id' => $gallery->id, 'email' => $email, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $signup($gallery, 'anna@example.test');
    $signup($gallery, 'b@example.test');
    $signup($other, 'b@example.test');

    app(MergeContacts::class)($survivor, $duplicate, ['email' => $choice]);

    expect(GalleryPrereleaseSignup::query()->where('email', $gone)->count())->toBe(0)
        ->and(GalleryPrereleaseSignup::query()->where('email', $kept)->pluck('gallery_id')->sort()->values()->all())->toBe(collect([$gallery->id, $other->id])->sort()->values()->all());
})->with([
    'duplicate address replaces the survivor' => ['duplicate', 'b@example.test', 'anna@example.test'],
    'survivor address stays' => ['survivor', 'anna@example.test', 'b@example.test'],
]);

it('forgets what the duplicate recently opened', function () {
    $survivor = Contact::factory()->create();
    $duplicate = Contact::factory()->create();
    $staff = User::factory()->create();

    foreach ([$duplicate, $survivor] as $contact) {
        RecentView::create(['user_id' => $staff->id, 'kind' => 'contact', 'subject_id' => $contact->public_id, 'title' => $contact->name, 'viewed_at' => now()]);
    }

    app(MergeContacts::class)($survivor, $duplicate, []);

    expect(RecentView::pluck('subject_id')->all())->toBe([$survivor->public_id]);
});

it('refuses a contact erased after it was loaded', function () {
    $survivor = Contact::factory()->create();
    $duplicate = Contact::factory()->create();
    Contact::whereKey($duplicate->id)->update(['dsgvo_erased_at' => now()]);

    expect(fn () => app(MergeContacts::class)($survivor, $duplicate, []))->toThrow(ValidationException::class)
        ->and(Contact::count())->toBe(2);
});

it('revokes the survivor when only the duplicate was revoked, even as its address fills a blank one', function () {
    $survivor = Contact::factory()->create(['email' => null]);
    $duplicate = Contact::factory()->create(['email' => 'b@example.test']);
    $duplicate->forceFill(['portal_access_revoked_at' => now()])->save();

    app(MergeContacts::class)($survivor, $duplicate, []);

    expect($survivor->fresh()->only('email'))->toBe(['email' => 'b@example.test'])
        ->and($survivor->fresh()->portal_access_revoked_at)->not->toBeNull();
});

it('moves a client\'s hearts to the survivor and drops those the survivor already holds', function () {
    $survivor = Contact::factory()->create();
    $duplicate = Contact::factory()->create();
    $version = GalleryVersion::factory()->create();
    $heart = fn (Contact $contact, string $key) => AssetFavorite::factory()->create([
        'gallery_version_id' => $version->id, 'asset_key' => $key, 'guest_identifier' => 'client-'.$contact->id,
    ]);
    $heart($survivor, 'a');
    $heart($duplicate, 'a');
    $heart($duplicate, 'b');

    app(MergeContacts::class)($survivor, $duplicate, []);

    expect(AssetFavorite::orderBy('asset_key')->get()->map(fn ($row) => [$row->asset_key, $row->guest_identifier])->all())
        ->toBe([['a', 'client-'.$survivor->id], ['b', 'client-'.$survivor->id]]);
});

it('keeps one unnamed list and one album per gallery', function () {
    $survivor = Contact::factory()->create();
    $duplicate = Contact::factory()->create();
    $both = Gallery::factory()->create();
    $onlyDuplicate = Gallery::factory()->create();
    $item = fn (GalleryList $list, string $key, int $position) => GalleryListItem::create(['gallery_list_id' => $list->id, 'asset_key' => $key, 'position' => $position]);

    $mine = GalleryList::unnamedFor($both, $survivor);
    $theirs = GalleryList::unnamedFor($both, $duplicate);
    $item($mine, 'a', 1);
    $item($theirs, 'a', 1);
    $item($theirs, 'd', 3);
    $item($theirs, 'b', 2);
    $task = Task::factory()->create(['gallery_list_id' => $theirs->id]);

    $survivorAlbum = GalleryList::create(['gallery_id' => $both->id, 'contact_id' => $survivor->id, 'is_album' => true, 'name' => GalleryList::ALBUM, 'sent_at' => now()]);
    $duplicateAlbum = GalleryList::create(['gallery_id' => $both->id, 'contact_id' => $duplicate->id, 'is_album' => true, 'name' => GalleryList::ALBUM, 'sent_at' => now(), 'sent_by_contact_id' => $duplicate->id, 'accepted_at' => now()]);
    $item($survivorAlbum, 'c', 1);

    $sole = GalleryList::albumFor($onlyDuplicate, $duplicate);

    $tied = Gallery::factory()->create();
    $tiedDuplicate = GalleryList::create(['gallery_id' => $tied->id, 'contact_id' => $duplicate->id, 'is_album' => true, 'name' => GalleryList::ALBUM]);
    $tiedSurvivor = GalleryList::create(['gallery_id' => $tied->id, 'contact_id' => $survivor->id, 'is_album' => true, 'name' => GalleryList::ALBUM]);

    app(MergeContacts::class)($survivor, $duplicate, []);

    expect(GalleryList::find($theirs->id))->toBeNull()
        ->and($mine->items()->pluck('asset_key', 'position')->all())->toBe([1 => 'a', 2 => 'b', 3 => 'd'])
        ->and($task->fresh()->gallery_list_id)->toBe($mine->id)
        ->and(GalleryList::unnamedFor($both, $survivor)->is($mine))->toBeTrue()
        ->and(GalleryList::albumFor($both, $survivor)->is($duplicateAlbum))->toBeTrue()
        ->and($duplicateAlbum->fresh()->sent_by_contact_id)->toBe($survivor->id)
        ->and($survivorAlbum->fresh()->only(['is_album', 'name', 'sent_at', 'accepted_at']))->toBe(['is_album' => false, 'name' => GalleryList::ALBUM, 'sent_at' => null, 'accepted_at' => null])
        ->and($survivorAlbum->fresh()->items()->pluck('asset_key')->all())->toBe(['c'])
        ->and(GalleryList::albumFor($onlyDuplicate, $survivor)->is($sole))->toBeTrue()
        ->and($tiedSurvivor->fresh()->is_album)->toBeTrue()
        ->and($tiedDuplicate->fresh()->is_album)->toBeFalse();
});

it('N-4b: closes open ThreadParticipantGaps on survivor when merging an active duplicate on the same case or thread', function () {
    Notification::fake();
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $survivor = Contact::factory()->create(['name' => 'Lena Alt', 'email' => 'lena.alt@example.test']);
    $duplicate = Contact::factory()->create(['name' => 'Lena Neu', 'email' => 'lena.neu@example.test']);
    $partner = Contact::factory()->create(['name' => 'Tom', 'email' => 'tom@example.test']);

    $case = ClientCase::factory()->create();
    $case->attachContact($survivor, CaseContactRole::Primary);
    $case->attachContact($partner, CaseContactRole::Partner);

    $thread = app(StartThread::class)($case, $survivor, 'Hochzeit', 'Erste Nachricht');
    app(RemoveCaseContact::class)($case, $survivor);

    // Message during gap while neither survivor nor duplicate is attached.
    $gapMessage = Message::factory()->for($thread)->fromStaff($staff)->create(['body' => 'Geheim während Lücke']);

    // Duplicate joins case and participates actively in the thread.
    $case->attachContact($duplicate, CaseContactRole::Partner);
    $dupMessage = app(PostMessage::class)($thread, $duplicate, 'Nachricht als Duplikat');

    app(MergeContacts::class)($survivor, $duplicate, []);

    $participant = ThreadParticipant::query()
        ->where('thread_id', $thread->id)
        ->where('contact_id', $survivor->id)
        ->sole();

    expect($participant->isActive())->toBeTrue();

    // Survivor can reply in the portal again (no 403), receives staff replies, and sees duplicate's message + new ones while gap message stays hidden.
    app(PostMessage::class)($thread, $survivor->fresh(), 'Antwort nach Merge');
    $afterStaff = app(PostMessage::class)($thread, $staff, 'Studio-Antwort nach Merge');

    Notification::assertSentTo($survivor->fresh(), StaffReplyPosted::class);

    $visibleBodies = Message::query()->visibleToParticipant($participant)->pluck('body')->all();
    expect($visibleBodies)
        ->toContain('Erste Nachricht', 'Nachricht als Duplikat', 'Antwort nach Merge', 'Studio-Antwort nach Merge')
        ->not->toContain('Geheim während Lücke');
});

it('B-5: merges contacts sharing a case with custom free-text roles without throwing', function () {
    $survivor = Contact::factory()->create();
    $duplicate = Contact::factory()->create();
    $case = ClientCase::factory()->create();

    $case->attachContact($survivor, 'Trauredner');
    $case->attachContact($duplicate, 'Beschenkt');

    $case2 = ClientCase::factory()->create();
    $case2->attachContact($survivor, 'Trauredner');
    $case2->attachContact($duplicate, CaseContactRole::Partner);

    app(MergeContacts::class)($survivor, $duplicate, []);

    expect(DB::table('case_contacts')->where('case_id', $case->id)->sole()->role)->toBe('Trauredner')
        ->and(DB::table('case_contacts')->where('case_id', $case2->id)->sole()->role)->toBe(CaseContactRole::Partner->value);
});

it('N-4b: keeps open ThreadParticipantGaps open when the merged contact only holds the Beschenkt role on the case', function () {
    Notification::fake();
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $buyer = Contact::factory()->create(['email' => 'buyer@example.test']);

    // Direction 1: survivor has open gap, duplicate is only Beschenkt on the case.
    $survivor1 = Contact::factory()->create(['email' => 's1@example.test']);
    $duplicate1 = Contact::factory()->create(['email' => 'd1@example.test']);
    $case1 = ClientCase::factory()->create();
    $case1->attachContact($buyer, CaseContactRole::Primary);
    $case1->attachContact($survivor1, CaseContactRole::Partner);
    $thread1 = app(StartThread::class)($case1, $survivor1, 'Gutschein 1', 'Vor Entfernung');
    app(RemoveCaseContact::class)($case1, $survivor1);
    $case1->attachContact($duplicate1, Voucher::RECIPIENT_ROLE);

    app(MergeContacts::class)($survivor1, $duplicate1, []);

    $p1 = ThreadParticipant::query()->where('thread_id', $thread1->id)->where('contact_id', $survivor1->id)->sole();
    expect($p1->isActive())->toBeFalse();

    app(PostMessage::class)($thread1, $staff, 'Nur für Käufer 1');
    Notification::assertNotSentTo($survivor1->fresh(), StaffReplyPosted::class);

    // Direction 2: duplicate has open gap, survivor is only Beschenkt on the case.
    $survivor2 = Contact::factory()->create(['email' => 's2@example.test']);
    $duplicate2 = Contact::factory()->create(['email' => 'd2@example.test']);
    $case2 = ClientCase::factory()->create();
    $case2->attachContact($buyer, CaseContactRole::Primary);
    $case2->attachContact($duplicate2, CaseContactRole::Partner);
    $thread2 = app(StartThread::class)($case2, $duplicate2, 'Gutschein 2', 'Vor Entfernung 2');
    app(RemoveCaseContact::class)($case2, $duplicate2);
    $case2->attachContact($survivor2, Voucher::RECIPIENT_ROLE);

    app(MergeContacts::class)($survivor2, $duplicate2, []);

    $p2 = ThreadParticipant::query()->where('thread_id', $thread2->id)->where('contact_id', $survivor2->id)->sole();
    expect($p2->isActive())->toBeFalse();
});

it('N-4b: keeps same-second ReplyToInquiry staff reply visible after merging survivor with open gap and duplicate participant', function () {
    Notification::fake();
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $survivor = Contact::factory()->create(['name' => 'Lena Alt', 'email' => 'lena.alt@example.test']);
    $duplicate = Contact::factory()->create(['name' => 'Lena Neu', 'email' => 'lena.neu@example.test']);

    $this->travelTo('2026-08-20 10:00:00');
    $case = ClientCase::factory()->create();
    Lead::factory()->for($case, 'case')->create();
    $case->attachContact($survivor, CaseContactRole::Primary);

    $thread = app(StartThread::class)($case, $survivor, 'Hochzeit', 'Erste Nachricht');
    app(RemoveCaseContact::class)($case, $survivor);

    $this->travelTo('2026-08-20 10:00:05');
    Message::factory()->for($thread)->fromStaff($staff)->create(['body' => 'Geheim während Lücke']);

    $this->travelTo('2026-08-20 10:00:10');
    $case->attachContact($duplicate, CaseContactRole::Primary);
    // Duplicate joins the thread and receives a staff reply in the exact same second.
    $thread->participants()->firstOrCreate(['contact_id' => $duplicate->id]);
    app(PostMessage::class)($thread, $staff, 'Antwort ans Duplikat');

    app(MergeContacts::class)($survivor, $duplicate, []);

    $participant = ThreadParticipant::query()
        ->where('thread_id', $thread->id)
        ->where('contact_id', $survivor->id)
        ->sole();

    $visibleBodies = Message::query()->visibleToParticipant($participant)->pluck('body')->all();
    expect($participant->isActive())->toBeTrue()
        ->and($visibleBodies)->toContain('Erste Nachricht', 'Antwort ans Duplikat')
        ->and($visibleBodies)->not->toContain('Geheim während Lücke');

    $exportedBodies = collect(app(ExportContactDsgvoData::class)($survivor->fresh())['projects'])
        ->flatMap(fn (array $p) => $p['threads'])
        ->flatMap(fn (array $t) => $t['messages'])
        ->pluck('body')
        ->all();
    expect($exportedBodies)->toContain('Erste Nachricht', 'Antwort ans Duplikat')
        ->and($exportedBodies)->not->toContain('Geheim während Lücke');
});

it('N-4b: preserves closed gaps held by both survivor and duplicate when both already have thread_participants rows', function () {
    Notification::fake();
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $survivor = Contact::factory()->create(['email' => 's@example.test']);
    $duplicate = Contact::factory()->create(['email' => 'd@example.test']);
    $other = Contact::factory()->create(['email' => 'other@example.test']);

    $this->travelTo('2026-08-20 10:00:00');
    $case = ClientCase::factory()->create();
    $case->attachContact($survivor, CaseContactRole::Primary);
    $case->attachContact($duplicate, CaseContactRole::Partner);
    $case->attachContact($other, CaseContactRole::Partner);

    $thread = app(StartThread::class)($case, $survivor, 'Projekt', 'Startnachricht');
    $thread->participants()->firstOrCreate(['contact_id' => $duplicate->id]);

    // Both contacts are removed -> both get open gaps after M1.
    app(RemoveCaseContact::class)($case, $survivor);
    app(RemoveCaseContact::class)($case, $duplicate);

    $this->travelTo('2026-08-20 10:00:05');
    Message::factory()->for($thread)->fromStaff($staff)->create(['body' => 'Geheim während beide weg waren']);

    // Duplicate is re-attached -> duplicate's gap closes (M1, M2], survivor's stays open (M1, ∞).
    $this->travelTo('2026-08-20 10:00:10');
    $case->attachContact($duplicate, CaseContactRole::Partner);
    app(PostMessage::class)($thread, $staff, 'Nach Wiederaufnahme');

    app(MergeContacts::class)($survivor, $duplicate, []);

    $participant = ThreadParticipant::query()
        ->where('thread_id', $thread->id)
        ->where('contact_id', $survivor->id)
        ->sole();

    $visibleBodies = Message::query()->visibleToParticipant($participant)->pluck('body')->all();
    expect($participant->isActive())->toBeTrue()
        ->and($visibleBodies)->toContain('Startnachricht', 'Nach Wiederaufnahme')
        ->and($visibleBodies)->not->toContain('Geheim während beide weg waren');
});

it('N-02: rewrites download_events.requester_identifier on merge so DSGVO export and erasure cover merged downloads and IP', function () {
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $survivor = Contact::factory()->create(['email' => 'keep@example.test']);
    $duplicate = Contact::factory()->create(['email' => 'dup@example.test']);
    $partner = Contact::factory()->create(['email' => 'partner@example.test']);

    $case = ClientCase::factory()->create();
    $case->attachContact($survivor, CaseContactRole::Primary);
    $case->attachContact($partner, CaseContactRole::Partner);

    $gallery = Gallery::factory()->for($case, 'case')->create();
    $version = GalleryVersion::factory()->for($gallery)->create();
    $build = ZipBuild::factory()->for($version)->create();

    $dupGuest = GalleryGuest::create([
        'gallery_id' => $gallery->id,
        'email' => 'dup@example.test',
        'identifier' => GalleryGuest::identifierFor($gallery, 'dup@example.test'),
        'name' => 'Duplikat Gast',
    ]);

    $event = DownloadEvent::factory()->for($version)->for($build)->create([
        'requester_identifier' => $dupGuest->identifier,
        'ip' => '198.51.100.77',
    ]);

    app(MergeContacts::class)($survivor, $duplicate, ['email' => 'survivor'], $staff);

    $exported = app(ExportContactDsgvoData::class)($survivor->fresh());
    expect(collect($exported['download_events'])->pluck('id')->all())->toContain($event->public_id)
        ->and(collect($exported['download_events'])->firstWhere('id', $event->public_id)['ip'])->toBe('198.51.100.77');

    app(EraseContactDsgvo::class)($survivor->fresh(), $staff);

    $erasedEvent = $event->fresh();
    expect($erasedEvent->requester_identifier)->toBe('[gelöscht]')
        ->and($erasedEvent->ip)->toBeNull();
});

it('L-02: never orphans guest rows or download IPs when merging into a survivor without email', function () {
    $staff = User::factory()->withMfa()->create(['role' => StaffRole::Admin]);
    $survivor = Contact::factory()->create(['email' => null]);
    $duplicate = Contact::factory()->create(['email' => 'dup-orphan@example.test']);
    $partner = Contact::factory()->create(['email' => 'partner-keep@example.test']);

    $case = ClientCase::factory()->create();
    $case->attachContact($survivor, CaseContactRole::Primary);
    $case->attachContact($partner, CaseContactRole::Partner);

    $gallery = Gallery::factory()->for($case, 'case')->create();
    $version = GalleryVersion::factory()->for($gallery)->create();
    $build = ZipBuild::factory()->for($version)->create();

    $dupGuest = GalleryGuest::create([
        'gallery_id' => $gallery->id,
        'email' => 'dup-orphan@example.test',
        'identifier' => GalleryGuest::identifierFor($gallery, 'dup-orphan@example.test'),
        'name' => 'Verwaister Gast',
    ]);
    GalleryPrereleaseSignup::create([
        'gallery_id' => $gallery->id,
        'email' => 'dup-orphan@example.test',
    ]);
    $event = DownloadEvent::factory()->for($version)->for($build)->create([
        'requester_identifier' => $dupGuest->identifier,
        'ip' => '203.0.113.55',
    ]);

    app(MergeContacts::class)($survivor, $duplicate, ['email' => 'survivor'], $staff);

    expect($survivor->fresh()->email)->toBeNull()
        ->and(GalleryGuest::query()->where('email', 'dup-orphan@example.test')->exists())->toBeFalse()
        ->and(GalleryPrereleaseSignup::query()->where('email', 'dup-orphan@example.test')->exists())->toBeFalse();

    $exported = app(ExportContactDsgvoData::class)($survivor->fresh());
    expect(collect($exported['download_events'])->pluck('id')->all())->toContain($event->public_id)
        ->and(collect($exported['download_events'])->firstWhere('id', $event->public_id)['ip'])->toBe('203.0.113.55');

    app(EraseContactDsgvo::class)($survivor->fresh(), $staff);

    $erasedEvent = $event->fresh();
    expect($erasedEvent->requester_identifier)->toBe('[gelöscht]')
        ->and($erasedEvent->ip)->toBeNull();
});

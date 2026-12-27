<?php

namespace App\Crm\Models;

use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Crm\Enums\ConsentPurpose;
use App\Engagement\Models\Thread;
use App\Gallery\Models\GalleryDownloadLink;
use App\Models\StudioSettings;
use App\Quotes\Models\Quote;
use App\Support\RecordVisit;
use Database\Factories\Crm\ContactFactory;
use Illuminate\Auth\Authenticatable as AuthenticatableTrait;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

/**
 * A person, role-agnostic. One row per address: a household sharing an inbox
 * is one contact, a partner with their own address is a second contact, and a
 * contact with no address has no portal access at all.
 *
 * Contacts outlive projects. Portal access in P2 hangs off this model rather
 * than off ClientCase, so a repeat client — a portrait sitting one year, a
 * wedding the next — signs in once and switches between them.
 *
 * T-11: Notifiable — routeNotificationForMail()'s default reads $this->email,
 * exactly the column this model already carries, so a client-facing send can
 * name a Contact as its notifiable (App\Quotes\Notifications\QuoteSent) and
 * still reach the same inbox an on-demand route would have. Adopted here
 * rather than left on-demand everywhere, because client preferences
 * (App\Notifications\Support\NotificationPreferences) key on an identity an
 * on-demand address does not carry.
 *
 * G-01 gives it a second, independent way to prove that same identity:
 * HasApiTokens, for the api surface's guest tokens (Sanctum bearer tokens,
 * scoped to whichever contact created them) rather than the portal's session
 * cookie. Neither grants the other — a magic link never mints a token, and a
 * token never opens a portal session — they just happen to authenticate the
 * same row.
 */
class Contact extends Model implements Authenticatable
{
    use AuthenticatableTrait;
    use BelongsToTenant;
    use HasApiTokens;
    use HasFactory;
    use HasPublicId;
    use Notifiable;

    protected $fillable = ['name', 'email', 'phone', 'street', 'postcode', 'city', 'social_profiles'];

    /**
     * Neuanlage: the studio's greeting is written onto the contact as their
     * own text, so it can be rewritten for them later without touching
     * anybody else's. Only the greeting travels — the switches beside it stay
     * three-valued and keep inheriting (P-09, #228).
     *
     * A caller that names portal_overrides itself, even as null, keeps what
     * it named; an import bringing its own greetings is not overwritten.
     */
    protected static function booted(): void
    {
        static::creating(function (self $contact) {
            if (array_key_exists('portal_overrides', $contact->getAttributes())) {
                return;
            }

            $welcome = array_filter([
                'welcome_inquiry' => StudioSettings::current()->portal_welcome_inquiry,
                'welcome_active' => StudioSettings::current()->portal_welcome_active,
                'welcome_done' => StudioSettings::current()->portal_welcome_done,
            ], 'filled');

            if ($welcome !== []) {
                $contact->portal_overrides = $welcome;
            }
        });

        static::updated(function (self $contact) {
            if ($contact->wasChanged('name')) {
                RecordVisit::retitle($contact->public_id, $contact->name);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'portal_access_revoked_at' => 'immutable_datetime',
            'dsgvo_erased_at' => 'immutable_datetime',
            'retention_failed_at' => 'immutable_datetime',
            'sessions_valid_from' => 'immutable_datetime',
            // P-09 (#228): this contact's departures from the studio's portal
            // defaults. An absent key means inherit — see PortalSettings.
            'portal_overrides' => 'array',
            'social_profiles' => 'array',
        ];
    }

    /** One key of this client's portal_overrides, or the default where the studio's applies. */
    public function portalOverride(string $key, mixed $default = null): mixed
    {
        return ($this->portal_overrides ?? [])[$key] ?? $default;
    }

    /** X-04: has App\Privacy\Actions\EraseContactDsgvo already scrubbed this row? */
    public function isDsgvoErased(): bool
    {
        return $this->dsgvo_erased_at !== null;
    }

    /**
     * Ends this contact's portal access outright — every live magic link and
     * any session already open elsewhere is denied on the very next request.
     * Leaves case_contacts untouched: revocation is not the same as never
     * having been involved (A-04).
     */
    public function revokePortalAccess(): void
    {
        DB::transaction(function () {
            $this->forceFill(['portal_access_revoked_at' => now()])->save();
            $this->tokens()->delete();

            $caseIds = $this->cases()
                ->wherePivot('role', '!=', Voucher::RECIPIENT_ROLE)
                ->pluck('cases.id');

            // Past the model: a sent or accepted quote refuses updates.
            Quote::query()
                ->whereNotNull('share_token')
                ->where(fn ($query) => $query
                    ->whereIn('case_id', $caseIds)
                    ->orWhere('recipient_contact_id', $this->id))
                ->pluck('id')
                ->each(fn (int $id) => Quote::query()
                    ->where('tenant_id', $this->tenant_id)
                    ->whereKey($id)
                    ->toBase()
                    ->update(['share_token' => Str::random(40)]));

            if ($caseIds->isNotEmpty()) {
                FormInstance::query()
                    ->whereIn('case_id', $caseIds)
                    ->whereNotNull('share_token')
                    ->pluck('id')
                    ->each(fn (int $id) => FormInstance::query()
                        ->where('tenant_id', $this->tenant_id)
                        ->whereKey($id)
                        ->toBase()
                        ->update(['share_token' => Str::random(40)]));
            }

            $email = filled($this->email) ? mb_strtolower(trim($this->email)) : null;

            GalleryDownloadLink::query()
                ->where(function ($query) use ($caseIds, $email) {
                    $query->whereHas('zipBuild.galleryList', fn ($q) => $q->where('contact_id', $this->id));

                    if ($email !== null) {
                        $query->orWhere(fn ($q) => $q
                            ->whereHas('guest', fn ($guest) => $guest->where('email', $email))
                            ->where(fn ($scope) => $scope
                                ->whereHas('zipBuild', fn ($build) => $build->where('guests', false))
                                ->when($caseIds->isNotEmpty(), fn ($caseScope) => $caseScope
                                    ->orWhereHas('gallery', fn ($gallery) => $gallery->whereIn('case_id', $caseIds)))));
                    }
                })
                ->delete();
        });
    }

    /**
     * Authenticatable so the portal guard has something to hold, and nothing
     * more. There is no password column here and there never will be: a client
     * proves an inbox through a magic link, which is the whole of A-02.
     * getAuthPassword() therefore answers with a value no hash can match.
     */
    public function getAuthPassword(): string
    {
        return '';
    }

    /**
     * P-04 (#223): every conversation this contact is on, whether or not it
     * names a booking. Joined through thread_participants rather than through
     * projects, because a thread's project is a reference it may not carry —
     * the portal's one mailbox is this relation, not a per-project lookup.
     */
    public function threads(): BelongsToMany
    {
        return $this->belongsToMany(Thread::class, 'thread_participants');
    }

    /**
     * Only projects the studio has chosen to show (vision §3.1). A voucher
     * recipient sits on the buyer's case for the reminders alone; any other
     * role on the same case still counts.
     */
    public function visibleProjects(): BelongsToMany
    {
        return $this->cases()->where('portal_visible', true)->wherePivot('role', '!=', Voucher::RECIPIENT_ROLE);
    }

    public function deepLinks(): HasMany
    {
        return $this->hasMany(ClientDeepLink::class);
    }

    public function consents(): HasMany
    {
        return $this->hasMany(ContactConsent::class);
    }

    /** The latest word on $purpose; the older rows stay as the proof. */
    public function consent(ConsentPurpose $purpose): ?ContactConsent
    {
        return $this->consents()->where('purpose', $purpose)->orderByDesc('recorded_at')->orderByDesc('id')->first();
    }

    public function cases(): BelongsToMany
    {
        return $this->belongsToMany(ClientCase::class, 'case_contacts')
            ->using(CaseContact::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * Declared explicitly: Laravel resolves Database\Factories\ContactFactory
     * from App\Models\Contact, and finds nothing for App\Crm\Models\Contact.
     */
    protected static function newFactory(): Factory
    {
        return ContactFactory::new();
    }
}

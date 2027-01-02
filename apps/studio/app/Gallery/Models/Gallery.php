<?php

namespace App\Gallery\Models;

use App\Automation\Models\AutomationRun;
use App\Concerns\BelongsToTenant;
use App\Concerns\HasPublicId;
use App\Crm\Models\ClientCase;
use App\Crm\Models\Contact;
use App\Crm\Models\ProjectType;
use App\Crm\Models\Shoot;
use App\Gallery\Actions\RemindGalleryExpiry;
use App\Gallery\Support\GalleryPermissions;
use App\Gallery\Support\GallerySettings;
use App\Gallery\Support\GallerySlug;
use App\Media\Models\Asset;
use App\Media\Models\MultipartUpload;
use App\Models\StudioSettings;
use App\Payments\Models\Invoice;
use App\Portal\Support\ReturnTo;
use App\Support\RecordVisit;
use Carbon\CarbonImmutable;
use Database\Factories\Gallery\GalleryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * A delivery gallery's draft state, plus the family every GalleryVersion
 * belongs to. shoot_id is nullable because a gallery frequently spans the
 * whole project rather than one shoot (G-05).
 *
 * title here is the working copy — freely editable, never what a guest is
 * served. draftAssets() is its counterpart for pictures, read live off the
 * assets table rather than stored on this row. publish() is the only way
 * their contents reach a GalleryVersion, and once written that row never
 * changes again, save the erased name in its title (see GalleryVersion);
 * see publish() for why, and G-08 (version-scoped caching) for the story
 * that relies on it.
 *
 * G-06's three gates (view password, download PIN, verified email) live here
 * too, deliberately outside $fillable — the only way to set or clear one is
 * through its own rotate*() method below, so a version bump can never be
 * forgotten the way it could be from a plain attribute write.
 */
class Gallery extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use HasPublicId;

    protected $fillable = [
        'case_id', 'shoot_id', 'title', 'slug', 'design',
        'is_external', 'external_url', 'info', 'external_password', 'expires_at',
        'downloads_enabled', 'lists_enabled', 'comments_enabled',
        'event_date', 'cover_asset_id', 'cover_focal_x', 'cover_focal_y',
        'permissions', 'intro_enabled',
        'view_mode', 'watermark_text', 'download_rule', 'download_invoice_id', 'download_sizes', 'expiry_reminder',
        'gallery_preset_id', 'copy_source_id', 'copy_total', 'copy_asset_ids',
        'listed_on_home', 'home_pinned', 'project_type_id',
        'album_limit', 'album_deadline_on', 'album_extra_price_cents', 'album_reminder_after_days',
    ];

    protected $attributes = [
        'is_external' => false,
        'listed_on_home' => false,
        'home_pinned' => false,
        'downloads_enabled' => true,
        'lists_enabled' => true,
        'comments_enabled' => true,
        'requires_verified_email' => false,
        'intro_enabled' => false,
        'view_mode' => 'none',
        'download_sizes' => '["original","web"]',
        'expiry_reminder' => false,
        'view_password_version' => 1,
        'download_pin_version' => 1,
        'email_verification_version' => 1,
        'preview_pass_version' => 1,
    ];

    protected function casts(): array
    {
        return [
            // C-19 (#255): cover variant, typeface, colour and grid. Null
            // means "as the studio has it", so a studio changing its own
            // default still reaches every gallery that never overrode one.
            'design' => 'array',
            'downloads_enabled' => 'boolean',
            'lists_enabled' => 'boolean',
            'comments_enabled' => 'boolean',
            'permissions' => 'array',
            'copy_asset_ids' => 'array',
            'intro_enabled' => 'boolean',
            'download_sizes' => 'array',
            'expiry_reminder' => 'boolean',
            'expiry_reminded_at' => 'immutable_datetime',
            'is_external' => 'boolean',
            'listed_on_home' => 'boolean',
            'home_pinned' => 'boolean',
            // C-17 (#253): recoverable, because both values are handed to
            // guests anyway and a studio that cannot look one up locks out
            // everybody holding the old one.
            'view_password' => 'encrypted',
            'external_password' => 'encrypted',
            'download_pin' => 'encrypted',
            'requires_verified_email' => 'boolean',
            'expires_at' => 'immutable_datetime',
            'event_date' => 'immutable_date',
            'album_deadline_on' => 'immutable_date',
            'album_reminder_sent_at' => 'immutable_datetime',
            'unpublished_at' => 'immutable_datetime',
            'prerelease_at' => 'immutable_datetime',
        ];
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(ClientCase::class);
    }

    public function projectType(): BelongsTo
    {
        return $this->belongsTo(ProjectType::class);
    }

    /** @return array<string, bool> */
    public function permissionsFor(bool $client): array
    {
        return GalleryPermissions::normalize($this->permissions)[$client ? 'client' : 'guest'];
    }

    public function allows(string $action, bool $client): bool
    {
        return $this->permissionsFor($client)[$action] ?? false;
    }

    public function preset(): BelongsTo
    {
        return $this->belongsTo(GalleryPreset::class, 'gallery_preset_id');
    }

    public function downloadInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'download_invoice_id');
    }

    public function shoot(): BelongsTo
    {
        return $this->belongsTo(Shoot::class);
    }

    /**
     * A `{gallery}` segment resolves by public_id or by `prefix~slug`
     * (reference()), here and only here, so admin, portal and api routes
     * all agree. A slug alone is no longer an address: it is unique within
     * its prefix only.
     */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        return static::findByReference($value);
    }

    public static function findByReference(string $reference): ?self
    {
        [$prefix, $slug] = array_pad(explode('~', $reference, 2), 2, null);

        return $slug === null
            ? static::query()->where('public_id', $reference)->first()
            : static::findByAddress($prefix, $slug);
    }

    public static function findByAddress(string $prefix, string $slug): ?self
    {
        return static::query()->where('prefix', $prefix)->where('slug', $slug)->first();
    }

    /** The gallery that once lived at this address, or null when it never did or the address is taken again. */
    public static function findByFormerAddress(string $prefix, string $slug): ?self
    {
        if (static::findByAddress($prefix, $slug) !== null) {
            return null;
        }

        return GalleryFormerAddress::at($prefix, $slug)->first()?->gallery;
    }

    /** The slug of a link sent before prefixes existed, or null when two galleries have or had it. */
    public static function findByLegacySlug(string $slug): ?self
    {
        $matches = static::query()
            ->where(fn ($query) => $query->where('slug', $slug)
                ->orWhereIn('id', GalleryFormerAddress::formerSlug($slug)->select('gallery_id')))
            ->limit(2)
            ->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * AURIC-344: a move after an erasure. The address being left, and every
     * readable one before it, is kept only as an HMAC (see
     * GalleryFormerAddress), so links already sent keep working without
     * the old name being stored. Quietly: the hook above would write it
     * readably. Every gallery keeps its slug for `/g/` too, not only those
     * from before prefixes: nothing in a row tells them apart, and the
     * current slug answers there for every gallery as well.
     */
    public function moveAddressUnreadably(string $prefix, string $slug): void
    {
        DB::transaction(function () use ($prefix, $slug) {
            $left = GalleryFormerAddress::query()->where('gallery_id', $this->id)->whereNotNull('prefix')->get(['prefix', 'slug'])
                ->map(fn (GalleryFormerAddress $former) => [$former->prefix, $former->slug])
                ->push([$this->prefix, $this->slug]);

            GalleryFormerAddress::query()->where('gallery_id', $this->id)->whereNotNull('prefix')->delete();
            GalleryFormerAddress::at($prefix, $slug)->delete();

            foreach ($left as [$formerPrefix, $formerSlug]) {
                GalleryFormerAddress::at($formerPrefix, $formerSlug)->delete();
                GalleryFormerAddress::query()->create(['gallery_id' => $this->id, 'address_hash' => GalleryFormerAddress::hash($formerPrefix, $formerSlug)]);
            }

            if ($slug !== $this->slug) {
                GalleryFormerAddress::rememberSlug($this, $this->slug);
            }

            $this->forceFill(['prefix' => $prefix, 'slug' => $slug])->saveQuietly();
        });
    }

    public function reference(): string
    {
        return $this->prefix.'~'.$this->slug;
    }

    /**
     * apps/gallery's own address for this gallery — a separate host from
     * the studio this model lives on (config('services.gallery.url')).
     * public_id keeps resolving at `/{public_id}`, so a link sent before
     * prefixes existed never breaks.
     */
    public function publicUrl(): string
    {
        return rtrim((string) config('services.gallery.url'), '/').'/'.$this->prefix.'/'.$this->slug;
    }

    /** Die Portal-Anmeldung, die nach dem Magic Link auf dieser Galerie landet. */
    public function signinUrl(): string
    {
        return rtrim((string) config('portal.url'), '/').'/anmelden'.ReturnTo::query("/galerien/{$this->public_id}");
    }

    /**
     * Galleries of one case share its name as prefix, whichever was created
     * first; one without a case gets a random hash. Fixed at creation, so a
     * renamed case never moves a link already sent.
     */
    private static function prefixFor(?int $caseId): string
    {
        if ($caseId === null) {
            return Str::lower(Str::random(10));
        }

        $sibling = static::query()->withoutGlobalScope('tenant')->where('case_id', $caseId)->value('prefix');

        return $sibling ?? GallerySlug::unique(
            (string) ClientCase::query()->withoutGlobalScopes()->whereKey($caseId)->value('name'),
            fn (string $candidate) => static::query()->withoutGlobalScope('tenant')->where('prefix', $candidate)->exists(),
        );
    }

    public function versions(): HasMany
    {
        return $this->hasMany(GalleryVersion::class);
    }

    public function sets(): HasMany
    {
        return $this->hasMany(GallerySet::class)->orderBy('position');
    }

    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }

    public function views(): HasMany
    {
        return $this->hasMany(GalleryView::class);
    }

    public function lists(): HasMany
    {
        return $this->hasMany(GalleryList::class);
    }

    public function hasLockedAlbum(): bool
    {
        return $this->lists()
            ->where('is_album', true)
            ->where(fn (Builder $query) => $query->whereNotNull('sent_at')->orWhereNotNull('accepted_at'))
            ->exists();
    }

    /** Kopierte Bilder gegen die Zahl, die die Kopie bekommen soll; null, wenn die Galerie keine Kopie ist oder fertig. */
    public function copyProgress(): ?array
    {
        if ($this->copy_total === null) {
            return null;
        }

        $done = $this->assets()->whereNotNull('copied_from_asset_id')->count();

        return $done >= $this->copy_total ? null : ['done' => $done, 'total' => $this->copy_total];
    }

    public function copySource(): BelongsTo
    {
        return $this->belongsTo(self::class, 'copy_source_id');
    }

    public function coverAsset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'cover_asset_id');
    }

    /**
     * Der Fokuspunkt gehoert zum Titelbild der Galerie; eine Fassung mit einem
     * anderen Titelbild kennt ihn nicht.
     *
     * @return array{key: ?string, focal: ?array{x: int, y: int}}
     */
    public function coverFor(?string $key): array
    {
        $focal = $key !== null && $this->cover_focal_x !== null && $key === $this->coverAsset?->key
            ? ['x' => $this->cover_focal_x, 'y' => $this->cover_focal_y]
            : null;

        return ['key' => $key, 'focal' => $focal];
    }

    /**
     * Die Entwurfsbilder in der Reihenfolge, in der sie ausgeliefert würden:
     * Sets in ihrer Position, innerhalb eines Sets nach dessen eigener
     * Regel. Fehlt taken_at — gescannt, exportiert, ohne EXIF —, traegt der
     * Dateiname die Reihenfolge; created_at waere die Reihenfolge, in der
     * die Queue fertig wurde, und die ist bei parallelen Workern Zufall.
     */
    public function draftAssets(): Collection
    {
        return $this->sets()->with(['assets' => fn ($query) => $query->inDraft()])->get()
            ->flatMap(fn (GallerySet $set) => $set->assets
                ->sortBy([
                    // Null sorts first by <=>, but a missing taken_at (scanned,
                    // exported, no EXIF) is a fallback case, not a "comes
                    // first" case — it must lose to every dated asset.
                    [fn (Asset $a, Asset $b) => ($a->{$set->sort_key} === null) <=> ($b->{$set->sort_key} === null), 'asc'],
                    [$set->sort_key, $set->sort_dir],
                    ['filename', 'asc'],
                ])
                ->map(fn (Asset $asset) => [
                    'key' => $asset->key,
                    'set' => $set->name,
                    'set_id' => $set->public_id,
                    'width' => $asset->width,
                    'height' => $asset->height,
                ]))
            ->values();
    }

    /** Was auf der Karte steht: das Shooting antwortet, sonst die Galerie selbst. */
    public function occursOn(): ?CarbonImmutable
    {
        return $this->shoot?->date ?? $this->event_date;
    }

    /**
     * G-14: the studio pulled this gallery back. Every guest entry point —
     * portal and api alike — closes on this, while the versions it stood on
     * stay in the database for the next publish.
     */
    public function isWithdrawn(): bool
    {
        return $this->unpublished_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null
            && $this->expires_at->utc()->toDateString() < now(StudioSettings::current()->localTimezone())->toDateString();
    }

    public function isAlbumDeadlinePassed(): bool
    {
        return $this->album_deadline_on !== null
            && $this->album_deadline_on->toDateString() < now(StudioSettings::current()->localTimezone())->toDateString();
    }

    public function albumExtraCount(int $selected): int
    {
        return $this->album_limit === null ? 0 : max(0, $selected - $this->album_limit);
    }

    public function albumSurchargeCents(int $selected): int
    {
        return $this->album_extra_price_cents === null
            ? 0
            : $this->albumExtraCount($selected) * $this->album_extra_price_cents;
    }

    public function expiringWithinDays(int $threshold = RemindGalleryExpiry::DAYS_AHEAD): ?int
    {
        if ($this->expires_at === null || $this->lifecycle() !== 'published') {
            return null;
        }

        $today = CarbonImmutable::parse(
            now(StudioSettings::current()->localTimezone())->toDateString(),
            'UTC',
        );
        $days = (int) $today->diffInDays($this->expires_at->utc()->startOfDay(), false);

        return $days >= 0 && $days <= $threshold ? $days : null;
    }

    /**
     * R39: prerelease_at only means anything while nobody has published
     * yet — a version, once it exists, is the real thing to show, and a
     * stale flag left set after publish() must not resurrect the "wird
     * vorbereitet" page for it. is_external excluded for the same reason
     * draft() already refuses an external gallery explicitly (Gallery
     * ReadController): it owns no draft assets, so "being prepared" names
     * a state it can never actually be in.
     */
    public function isInPrerelease(): bool
    {
        return $this->prerelease_at !== null
            && $this->currentVersion === null
            && ! $this->is_external
            && ! $this->isWithdrawn()
            && ! $this->isExpired();
    }

    /**
     * Das eine Wort der Liste: zurückgenommen schlägt abgelaufen, das schlägt
     * veröffentlicht. Eine externe Galerie hat keine Fassung und steht mit
     * ihrem Link, solange sie nicht zurückgenommen ist.
     *
     * @return 'withdrawn'|'expired'|'published'|'prerelease'|'draft'
     */
    public function lifecycle(): string
    {
        return match (true) {
            $this->isWithdrawn() => 'withdrawn',
            $this->isExpired() => 'expired',
            $this->is_external || ! empty($this->currentVersion?->assets) => 'published',
            $this->isInPrerelease() => 'prerelease',
            default => 'draft',
        };
    }

    /** Die Übersicht der Startseite: eingetragen, veröffentlicht, nicht zurückgezogen oder abgelaufen, nicht gesperrt, nicht extern. */
    public function scopeListedOnHome(Builder $query): void
    {
        $todayStartUtc = CarbonImmutable::parse(
            now(StudioSettings::current()->localTimezone())->toDateString(),
            'UTC',
        );

        $query->where('galleries.listed_on_home', true)
            ->whereHas('versions')
            ->whereNull('galleries.unpublished_at')
            ->where(fn (Builder $q) => $q->whereNull('galleries.expires_at')->orWhere('galleries.expires_at', '>=', $todayStartUtc))
            ->where('galleries.view_mode', '<>', 'locked')
            ->where('galleries.is_external', false);
    }

    /** Angeheftete zuerst, dann nach Datum der Karte (Shooting vor Galerie), zuletzt veröffentlicht. */
    public function scopeOrderedForHome(Builder $query): void
    {
        $query->select('galleries.*')
            ->leftJoin('shoots', 'shoots.id', '=', 'galleries.shoot_id')
            ->orderByDesc('galleries.home_pinned')
            ->orderByRaw('coalesce(shoots.date, galleries.event_date) desc nulls last')
            ->orderByDesc(
                GalleryVersion::query()->withoutGlobalScopes()->select('published_at')
                    ->whereColumn('gallery_versions.gallery_id', 'galleries.id')->orderByDesc('version')->limit(1)
            )
            ->orderByDesc('galleries.id');
    }

    /** Warum die Galerie nicht auf der Startseite steht, oder null. Dieselben Prüfungen wie scopeListedOnHome(). */
    public function homeBlocker(): ?string
    {
        return match (true) {
            $this->is_external => 'external',
            $this->view_mode === 'locked' => 'locked',
            $this->currentVersion === null => 'draft',
            $this->isWithdrawn() => 'withdrawn',
            $this->isExpired() => 'expired',
            default => null,
        };
    }

    /** Das Titelbild der Startseite: das gewählte, wenn Gäste es sehen, sonst das erste Gästebild. */
    public function homeCoverKey(GalleryVersion $version): ?string
    {
        return $version->cover_key !== null && $version->sees($version->cover_key, false)
            ? $version->cover_key
            : ($version->assetsFor(false)[0]['key'] ?? null);
    }

    public function prereleaseSignups(): HasMany
    {
        return $this->hasMany(GalleryPrereleaseSignup::class);
    }

    /** The most recently published version, or null before this gallery's first publish() call. */
    public function currentVersion(): HasOne
    {
        return $this->hasOne(GalleryVersion::class)->latestOfMany('version');
    }

    /** Every multipart upload session (G-02) ever started into this gallery's quarantine, whatever its state. */
    public function multipartUploads(): HasMany
    {
        return $this->hasMany(MultipartUpload::class);
    }

    /**
     * Snapshots title/assets into a brand new GalleryVersion and leaves every
     * earlier one untouched — no update, no delete. The transaction only
     * wraps the read-then-insert (the same shape DocumentTemplate::
     * newVersion() uses for its own family), so two concurrent publishes
     * either serialize on it or one loses the unique (tenant_id, gallery_id,
     * version) index, never both landing "version 2".
     *
     * An external gallery (X-02) owns no assets of its own to snapshot —
     * publishing one would only ever produce an empty GalleryVersion, so
     * this refuses rather than writing a meaningless row.
     */
    public function publish(): GalleryVersion
    {
        if ($this->is_external) {
            throw new LogicException('Cannot publish an external gallery — it links to assets hosted elsewhere and owns no version history.');
        }

        return DB::transaction(function () {
            $retention = GallerySettings::defaults()['expiryDays'];

            if ($retention !== null && $this->expires_at === null) {
                // Stamped once, on first publish. A second version does not
                // restart the clock: the client has had the photographs since
                // version one, and a re-publish to fix a caption is not a new
                // delivery.
                $this->update(['expires_at' => now(StudioSettings::current()->localTimezone())->addDays((int) $retention)->toDateString()]);
            }

            $next = 1 + (int) $this->versions()->max('version');

            return $this->versions()->create([
                'version' => $next,
                'title' => $this->title,
                'assets' => $this->draftAssets()->all(),
                'design' => $this->design,
                'cover_key' => $this->coverAsset?->key,
                'published_at' => now(),
            ]);
        });
    }

    public function requiresViewPassword(): bool
    {
        return $this->view_password !== null;
    }

    public function requiresDownloadPin(): bool
    {
        return $this->download_pin !== null;
    }

    public function requiresVerifiedEmail(): bool
    {
        return $this->requires_verified_email;
    }

    public function checkViewPassword(string $password): bool
    {
        return $this->view_password !== null && hash_equals($this->view_password, $password);
    }

    public function checkDownloadPin(string $pin): bool
    {
        return $this->download_pin !== null && hash_equals($this->download_pin, $pin);
    }

    /**
     * Sets the view password, or clears it given null, and always bumps
     * view_password_version — the only thing a granted claim is ever checked
     * against (GalleryAccessSession). Touches nothing else: a guest already
     * holding a download or email claim keeps it.
     */
    public function rotateViewPassword(?string $password): void
    {
        $this->refuseClient();

        DB::transaction(function () use ($password) {
            $locked = static::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill([
                'view_password' => $password,
                'view_password_version' => $locked->view_password_version + 1,
            ])->save();
            $this->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** Same shape as rotateViewPassword(), for the independent download gate. */
    public function rotateDownloadPin(?string $pin): void
    {
        $this->refuseClient();

        DB::transaction(function () use ($pin) {
            $locked = static::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill([
                'download_pin' => $pin,
                'download_pin_version' => $locked->download_pin_version + 1,
            ])->save();
            $this->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * Toggles whether a download requires a verified email and always bumps
     * email_verification_version — there is no secret to change here, but the
     * version is still the whole of what invalidates an already-granted
     * claim, so this follows the same rule the other two gates do.
     */
    public function rotateEmailVerification(bool $required): void
    {
        $this->refuseClient();

        DB::transaction(function () use ($required) {
            $locked = static::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill([
                'requires_verified_email' => $required,
                'email_verification_version' => $locked->email_verification_version + 1,
            ])->save();
            $this->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * AURIC-60: the gates are the studio's alone. Checked here rather than at
     * a route so that no caller acting for a contact, portal session or API
     * token, can change one.
     */
    private function refuseClient(): void
    {
        abort_if(auth('portal')->check() || auth('api')->user() instanceof Contact, 403);
    }

    /**
     * R31: the counter a draft-preview pass (GalleryPreviewPass) is checked
     * against — both the head button's short pass and "Vorschaulink
     * erzeugen"'s long one share it, so bumping it is the whole of what
     * revoking a preview link means. Called only when a new link is minted:
     * a fresh link is meant to survive across sessions, so nothing else
     * bumps it early and kills a link nobody asked to replace yet.
     */
    public function rotatePreviewPass(): void
    {
        $this->forceFill(['preview_pass_version' => $this->preview_pass_version + 1])->save();
    }

    protected static function newFactory(): Factory
    {
        return GalleryFactory::new();
    }

    /** An external gallery (X-02) links to assets hosted elsewhere and owns no set to put them in. */
    protected static function booted(): void
    {
        static::deleting(function (Gallery $gallery): void {
            AutomationRun::query()
                ->where('anchorable_type', $gallery->getMorphClass())
                ->where('anchorable_id', $gallery->id)
                ->where('status', 'awaiting_approval')
                ->whereNull('automation_rule_id')
                ->delete();
        });

        // lists_enabled und comments_enabled bleiben als Summe der Matrix
        // stehen, damit jeder Leser der alten Spalten dasselbe sieht. Wer nur
        // eine Spalte schreibt (Vorlagen, API, MCP), setzt die Aktion für
        // beide Gruppen.
        // downloads_enabled folgt download_rule; ein Schreiber der alten
        // Spalte stellt die Regel nur um, wenn sie dadurch kippt.
        static::saving(function (Gallery $gallery) {
            if (! $gallery->isDirty('download_rule') && (! $gallery->exists || $gallery->isDirty('downloads_enabled'))) {
                $current = $gallery->download_rule ?? 'open';
                $gallery->download_rule = ! $gallery->downloads_enabled ? 'off' : ($current === 'off' ? 'open' : $current);
            }

            $gallery->downloads_enabled = $gallery->download_rule !== 'off';

            if ($gallery->exists && $gallery->isDirty('expires_at')) {
                $gallery->expiry_reminded_at = null;
            }

            $permissions = GalleryPermissions::normalize($gallery->permissions);

            if (! $gallery->isDirty('permissions')) {
                foreach (['lists_enabled' => 'favorites', 'comments_enabled' => 'comments'] as $column => $action) {
                    if (! $gallery->exists || $gallery->isDirty($column)) {
                        $permissions = GalleryPermissions::withLegacy($permissions, $action, (bool) $gallery->{$column});
                    }
                }
            }

            $gallery->permissions = $permissions;
            $gallery->lists_enabled = $permissions['client']['favorites'] || $permissions['guest']['favorites'];
            $gallery->comments_enabled = $permissions['client']['comments'] || $permissions['guest']['comments'];
        });

        static::creating(function (Gallery $gallery) {
            $gallery->prefix ??= static::prefixFor($gallery->case_id);
            $gallery->slug ??= GallerySlug::unique(
                $gallery->title ?? 'galerie',
                // Across tenants too: the address carries no tenant.
                fn (string $candidate) => static::query()->withoutGlobalScope('tenant')
                    ->where('prefix', $gallery->prefix)->where('slug', $candidate)->exists(),
            );
        });

        static::deleted(fn (Gallery $gallery) => RecordVisit::forget([$gallery->public_id]));

        static::updated(function (Gallery $gallery) {
            if ($gallery->wasChanged('title')) {
                RecordVisit::retitle($gallery->public_id, $gallery->title ?? $gallery->case?->name ?? '');
            }

            if (! $gallery->wasChanged(['prefix', 'slug'])) {
                return;
            }

            GalleryFormerAddress::at($gallery->prefix, $gallery->slug)->delete();
            GalleryFormerAddress::at($gallery->getOriginal('prefix'), $gallery->getOriginal('slug'))->whereNull('prefix')->delete();
            GalleryFormerAddress::query()->updateOrCreate(
                ['prefix' => $gallery->getOriginal('prefix'), 'slug' => $gallery->getOriginal('slug')],
                ['gallery_id' => $gallery->id],
            );
        });

        static::created(function (Gallery $gallery) {
            if (! $gallery->is_external) {
                $gallery->sets()->create(['name' => 'Highlights', 'position' => 0]);
            }
        });
    }
}

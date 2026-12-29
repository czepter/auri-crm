<?php

namespace App\Gallery\Data;

use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Gallery\Support\GalleryDownloadGate;
use App\Media\Models\DownloadEvent;
use Illuminate\Support\Collection;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class GalleryRowData extends Data
{
    public function __construct(
        public string $id,
        public ?string $title,
        public ?string $projectName,
        public ?string $projectType,
        public ?string $projectTypeLabel,
        public int $assetCount,
        public ?int $version,
        public ?string $expiresAt,
        public ?string $cover,
        public string $status,
        public string $downloadRule,
        public ?string $eventDate = null,
        public ?string $actionGroup = null,
        public ?string $albumListStatus = null,
        public ?int $albumSelectedCount = null,
        public ?int $albumLimit = null,
        public bool $downloadBlockedByPayment = false,
        public ?int $downloadInvoiceOpenAmount = null,
        public int $viewCount = 0,
        public int $downloadCount = 0,
        public bool $neverViewed = true,
        public bool $neverDownloaded = true,
        public ?int $expiringWithinDays = null,
    ) {}

    /**
     * @param  Collection<int, Gallery>  $galleries
     * @return list<self>
     */
    public static function collectFor(Collection $galleries): array
    {
        if ($galleries->isEmpty()) {
            return [];
        }

        $galleryIds = $galleries->pluck('id')->all();

        $albumLists = GalleryList::query()
            ->whereIn('gallery_id', $galleryIds)
            ->where('is_album', true)
            ->orderBy('id')
            ->with('items')
            ->get()
            ->groupBy('gallery_id');

        $downloadCounts = DownloadEvent::query()
            ->join('gallery_versions', 'gallery_versions.id', '=', 'download_events.gallery_version_id')
            ->whereIn('gallery_versions.gallery_id', $galleryIds)
            ->groupBy('gallery_versions.gallery_id')
            ->selectRaw('gallery_versions.gallery_id as gallery_id, count(*) as total')
            ->pluck('total', 'gallery_id');

        return $galleries
            ->map(fn (Gallery $gallery) => self::fromModel(
                $gallery,
                $albumLists->get($gallery->id, collect()),
                (int) ($downloadCounts[$gallery->id] ?? 0),
            ))
            ->values()
            ->all();
    }

    /** @param  Collection<int, GalleryList>|null  $albumLists */
    public static function fromModel(Gallery $gallery, ?Collection $albumLists = null, ?int $downloadCount = null): self
    {
        $status = $gallery->lifecycle();
        $expiringWithinDays = $gallery->expiringWithinDays();

        $lists = $albumLists ?? $gallery->lists()->where('is_album', true)->orderBy('id')->with('items')->get();
        $lists->each->setRelation('gallery', $gallery);

        $album = $lists->first(fn (GalleryList $list) => $list->accepted_at !== null)
            ?? $lists->first(fn (GalleryList $list) => $list->sent_at !== null)
            ?? $lists->first();

        $albumListStatus = match (true) {
            $album?->accepted_at !== null => 'accepted',
            $album?->sent_at !== null => 'submitted',
            $album !== null => 'waiting',
            $gallery->album_limit !== null && $status === 'published' => 'waiting',
            default => null,
        };

        $albumSelectedCount = match (true) {
            $album !== null => $album->pictureCount(),
            $albumListStatus === 'waiting' => 0,
            default => null,
        };

        $downloadBlockedByPayment = $gallery->download_rule === 'after_payment' && ! GalleryDownloadGate::allows($gallery);
        $downloadInvoiceOpenAmount = $downloadBlockedByPayment ? GalleryDownloadGate::openAmount($gallery) : null;

        $viewCount = $gallery->getAttribute('views_count') !== null
            ? (int) $gallery->getAttribute('views_count')
            : $gallery->views()->count();

        $downloads = $downloadCount ?? (int) DownloadEvent::query()
            ->join('gallery_versions', 'gallery_versions.id', '=', 'download_events.gallery_version_id')
            ->where('gallery_versions.gallery_id', $gallery->id)
            ->count();

        $actionGroup = match (true) {
            in_array($status, ['draft', 'prerelease'], true) || $albumListStatus === 'submitted' => 'studio',
            $status === 'published' && $expiringWithinDays !== null => 'expiring',
            $status === 'published' => 'client',
            default => null,
        };

        return new self(
            id: $gallery->public_id,
            title: $gallery->title,
            projectName: $gallery->case?->name,
            projectType: $gallery->case?->type?->key,
            projectTypeLabel: $gallery->case?->type?->name,
            assetCount: $gallery->currentVersion === null ? (int) $gallery->asset_count : count($gallery->currentVersion->assets ?? []),
            version: $gallery->currentVersion?->version,
            expiresAt: $gallery->expires_at?->format('Y-m-d'),
            cover: $gallery->coverAsset === null ? null : "/galerien/{$gallery->public_id}/bilder/{$gallery->coverAsset->public_id}/vorschau?w=400&fmt=jpeg",
            status: $status,
            downloadRule: $gallery->download_rule,
            eventDate: $gallery->occursOn()?->format('Y-m-d'),
            actionGroup: $actionGroup,
            albumListStatus: $albumListStatus,
            albumSelectedCount: $albumSelectedCount,
            albumLimit: $gallery->album_limit,
            downloadBlockedByPayment: $downloadBlockedByPayment,
            downloadInvoiceOpenAmount: $downloadInvoiceOpenAmount,
            viewCount: $viewCount,
            downloadCount: $downloads,
            neverViewed: $viewCount === 0,
            neverDownloaded: $downloads === 0,
            expiringWithinDays: $expiringWithinDays,
        );
    }
}

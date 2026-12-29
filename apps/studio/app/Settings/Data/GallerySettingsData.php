<?php

namespace App\Settings\Data;

use App\Gallery\Support\GallerySettings;
use App\Gallery\Support\GalleryWatermark;
use App\Models\StudioSettings;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class GallerySettingsData extends Data
{
    public function __construct(
        public string $id,
        public ?int $expiryDays,
        public string $downloadRule,
        public bool $listsEnabled,
        public bool $commentsEnabled,
        /** @var array<string, string> */
        public array $design,
        public string $homeMode,
        public ?string $homeRedirectUrl,
        public bool $homeNoindex,
        public ?string $watermarkText,
        public string $watermarkPosition,
        public bool $hasWatermarkLogo,
        public bool $hasCustomWatermarkLogo,
        public ?string $watermarkLogoUrl,
    ) {}

    public static function current(): self
    {
        $studio = StudioSettings::current();
        $effectivePath = GalleryWatermark::effectiveLogoPath($studio);
        $hasLogo = $effectivePath !== null;
        $hasCustomLogo = $studio->gallery_watermark_logo_path !== null;
        $logoUrl = null;

        if ($effectivePath !== null) {
            $disk = Storage::disk('documents');
            $version = $disk->exists($effectivePath)
                ? substr(sha1((string) $disk->get($effectivePath)), 0, 12)
                : (string) ($studio->updated_at?->timestamp ?? 0);
            $logoUrl = route('settings.galleries.watermark-logo', ['v' => $version]);
        }

        return new self(
            id: $studio->public_id,
            expiryDays: GallerySettings::defaults()['expiryDays'],
            downloadRule: $studio->gallery_default_download_rule,
            listsEnabled: (bool) $studio->gallery_default_lists_enabled,
            commentsEnabled: (bool) $studio->gallery_default_comments_enabled,
            design: GallerySettings::design(),
            homeMode: $studio->gallery_home_mode,
            homeRedirectUrl: $studio->gallery_home_redirect_url,
            homeNoindex: (bool) $studio->gallery_home_noindex,
            watermarkText: $studio->gallery_watermark_text,
            watermarkPosition: $studio->gallery_watermark_position ?? 'tiled',
            hasWatermarkLogo: $hasLogo,
            hasCustomWatermarkLogo: $hasCustomLogo,
            watermarkLogoUrl: $logoUrl,
        );
    }
}

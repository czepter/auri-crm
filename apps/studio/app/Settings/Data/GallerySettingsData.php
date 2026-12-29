<?php

namespace App\Settings\Data;

use App\Gallery\Support\GallerySettings;
use App\Models\StudioSettings;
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
        public ?string $watermarkLogoUrl,
    ) {}

    public static function current(): self
    {
        $studio = StudioSettings::current();
        $hasLogo = $studio->gallery_watermark_logo_path !== null;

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
            watermarkLogoUrl: $hasLogo ? route('settings.galleries.watermark-logo') : null,
        );
    }
}

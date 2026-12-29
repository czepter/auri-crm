<?php

namespace App\Settings\Actions;

use App\Media\Support\ImageVariant;
use App\Models\StudioSettings;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class UpdateGalleryWatermarkLogo
{
    public function __invoke(?UploadedFile $file, ?User $actor = null): void
    {
        $row = StudioSettings::query()->firstOrFail();
        $old = $row->gallery_watermark_logo_path;

        if ($file === null && $old === null) {
            return;
        }

        $path = null;

        if ($file !== null) {
            $path = "branding/{$row->tenant_id}/watermark-logo.webp";
            Storage::disk('documents')->put($path, ImageVariant::fromFile($file->getRealPath(), 800, 'webp'));
        }

        if ($old !== null && $old !== $path && $old !== $row->logo_path) {
            Storage::disk('documents')->delete($old);
        }

        $row->update(['gallery_watermark_logo_path' => $path]);

        StudioSettings::forgetCurrent();

        AuditLogger::record(
            event: 'studio_settings.updated',
            actor: $actor,
            context: ['key' => 'gallery_watermark_logo_path', 'old' => $old, 'new' => $path],
            subject: $row->public_id,
        );
    }
}

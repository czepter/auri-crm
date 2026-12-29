<?php

namespace App\Settings\Http\Controllers;

use App\Concerns\AuthorizesStaffSettings;
use App\Gallery\Data\GalleryPresetData;
use App\Gallery\Http\Controllers\GalleryIndexController;
use App\Gallery\Models\GalleryPreset;
use App\Gallery\Support\GalleryDesign;
use App\Http\Controllers\Controller;
use App\Media\Support\Watermark;
use App\Models\StudioSettings;
use App\Settings\Actions\UpdateGalleryWatermarkLogo;
use App\Settings\Actions\UpdateStudioSetting;
use App\Settings\Data\GallerySettingsData;
use App\Settings\Support\LogoResponse;
use App\Support\LiveUpdate;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GallerySettingsController extends Controller
{
    use AuthorizesStaffSettings;

    public function edit(Request $request): Response
    {
        $this->authorizeSettings();

        return Inertia::render('Settings/GalleryPresets', [
            'settings' => LiveUpdate::live(GallerySettingsData::current()),
            'presets' => LiveUpdate::live(
                GalleryPresetData::collect(GalleryPreset::query()->orderBy('name')->get()),
            ),
            'mailTemplates' => LiveUpdate::live(GalleryIndexController::mailTemplates()),
            'galleryHost' => preg_replace('#^https?://#', '', rtrim((string) config('services.gallery.url'), '/')),
            'studioName' => StudioSettings::current()->display_name,
            'selectedPresetId' => is_string($request->query('vorlage')) ? $request->query('vorlage') : null,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->authorizeSettings();

        $validated = $request->validate([
            'gallery_default_expiry_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'gallery_default_download_rule' => ['sometimes', 'required', Rule::in(['open', 'after_payment', 'off'])],
            'gallery_default_lists_enabled' => ['sometimes', 'required', 'boolean'],
            'gallery_default_comments_enabled' => ['sometimes', 'required', 'boolean'],
            'gallery_default_design' => ['nullable', 'array'],
            ...GalleryDesign::rules('gallery_default_design', 'required_with:gallery_default_design'),
            'gallery_home_mode' => ['sometimes', 'required', Rule::in(['none', 'redirect', 'overview'])],
            'gallery_home_redirect_url' => [
                'exclude_unless:gallery_home_mode,redirect', 'required', 'url:http,https', 'max:2000',
                function (string $attribute, mixed $value, Closure $fail) {
                    $host = strtolower((string) parse_url((string) config('services.gallery.url'), PHP_URL_HOST));

                    if (strtolower((string) parse_url((string) $value, PHP_URL_HOST)) === $host) {
                        $fail(__('gallery.home_redirect_self', ['host' => $host]));
                    }
                },
            ],
            'gallery_home_noindex' => ['sometimes', 'required', 'boolean'],
            'gallery_watermark_text' => ['sometimes', 'nullable', 'string', 'max:80'],
            'gallery_watermark_position' => ['sometimes', 'required', Rule::in(Watermark::POSITIONS)],
        ], [
            'gallery_home_redirect_url.required' => __('gallery.home_redirect_required'),
            'gallery_home_redirect_url.url' => __('gallery.home_redirect_scheme'),
        ]);

        $actor = auth('staff')->user();

        foreach ($validated as $key => $value) {
            app(UpdateStudioSetting::class)($key, $value, $actor);
        }

        return back();
    }

    public function storeWatermarkLogo(Request $request, UpdateGalleryWatermarkLogo $updateLogo): RedirectResponse
    {
        $this->authorizeSettings();

        $request->validate([
            'logo' => ['required', 'file', 'mimes:png,webp', 'mimetypes:image/png,image/webp', 'max:10240'],
        ], [
            'logo.mimes' => __('gallery.watermark_logo_raster_only'),
            'logo.mimetypes' => __('gallery.watermark_logo_raster_only'),
        ]);

        $updateLogo($request->file('logo'), auth('staff')->user());

        return back();
    }

    public function destroyWatermarkLogo(UpdateGalleryWatermarkLogo $updateLogo): RedirectResponse
    {
        $this->authorizeSettings();

        $updateLogo(null, auth('staff')->user());

        return back();
    }

    public function watermarkLogo(): StreamedResponse
    {
        $this->authorizeSettings();

        $path = StudioSettings::current()->gallery_watermark_logo_path;

        abort_if($path === null, 404);

        return LogoResponse::for($path);
    }
}

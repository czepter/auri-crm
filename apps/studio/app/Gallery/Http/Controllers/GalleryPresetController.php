<?php

namespace App\Gallery\Http\Controllers;

use App\Concerns\AuthorizesStaffSettings;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryPreset;
use App\Gallery\Models\GallerySet;
use App\Gallery\Support\GalleryDesign;
use App\Gallery\Support\GalleryPermissions;
use App\Http\Controllers\Controller;
use App\Media\Enums\ZipBuildSize;
use App\Support\AuditLogger;
use App\Support\LiveUpdate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Seit G-16 im Einstellungsraum über /galerien, neben den Vorgaben, auf die
 * sich eine Vorlage bezieht: was eine Vorlage offenlässt, steht einen
 * Abschnitt weiter oben und nicht auf einem anderen Screen.
 */
class GalleryPresetController extends Controller
{
    use AuthorizesStaffSettings;

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeSettings();

        $preset = GalleryPreset::create($this->validated($request));

        AuditLogger::record(
            event: 'gallery_preset.created',
            actor: auth('staff')->user(),
            context: ['name' => $preset->name],
            subject: $preset->public_id,
        );

        return back();
    }

    /**
     * Die Einstellungen einer Galerie als benannte Vorlage sichern — der Weg,
     * den man tatsaechlich geht: erst eine Galerie einrichten, bis sie sitzt,
     * dann festhalten, womit die naechste anfangen soll.
     *
     * Zwei Tore, weil zwei Dinge beruehrt werden: die Galerie, aus der gelesen
     * wird, und die Studio-Einstellungen, in die geschrieben wird.
     */
    public function storeFromGallery(Request $request, Gallery $gallery): RedirectResponse
    {
        $this->authorizeSettings();
        $this->authorize('manageMedia', $gallery);

        $validated = $request->validate(['name' => ['required', 'string', 'max:120']]);

        $preset = GalleryPreset::create([
            'name' => $validated['name'],
            'design' => $gallery->design,
            'downloads_enabled' => $gallery->downloads_enabled,
            'lists_enabled' => $gallery->lists_enabled,
            'comments_enabled' => $gallery->comments_enabled,
            ...$gallery->only(['view_mode', 'watermark_text', 'download_rule', 'download_sizes', 'permissions', 'intro_enabled', 'expiry_reminder', 'album_extra_price_cents']),
            'sets' => $gallery->sets()->orderBy('position')->get()->map->only(['name', 'access'])->all(),
            'mail_template_family_id' => $gallery->preset?->mail_template_family_id,
            ...$this->expiryOf($gallery),
        ]);

        $gallery->update(['gallery_preset_id' => $preset->id]);

        AuditLogger::record(
            event: 'gallery_preset.created',
            actor: auth('staff')->user(),
            context: ['name' => $preset->name, 'from_gallery' => $gallery->public_id],
            subject: $preset->public_id,
        );

        LiveUpdate::publish();

        return back();
    }

    /**
     * Ein Datenschutz-Vorlage-Wert (design, downloads_enabled, lists_enabled,
     * comments_enabled) ist bei einer neuen Galerie eine Kette aus Vorlage,
     * Projekt und Studio-Vorgabe (galleryBirth.ts, birthValues()) — hier
     * gibt es keine solche Kette mehr, die Galerie traegt schon einen
     * echten Wert. "Erben" (null auf der Vorlage) heisst deshalb: diesen
     * Wert unangetastet lassen, nicht ihn auf die Studio-Vorgabe zuruecksetzen.
     * Nur was die Vorlage tatsaechlich setzt, wird uebernommen.
     *
     * expiry_mode/expiry_days bleiben aussen vor — die Vorlage traegt eine
     * Spanne ab Anlage, keinen absoluten Ablauf, und "Vorlage anwenden"
     * uebernimmt laut Auftrag nur Gestaltung und Angebote.
     */
    public function applyToGallery(Request $request, Gallery $gallery): RedirectResponse
    {
        $this->authorize('manageMedia', $gallery);

        $validated = $request->validate(['gallery_preset_id' => ['required', 'string']]);
        $preset = GalleryPreset::query()->where('public_id', $validated['gallery_preset_id'])->firstOrFail();

        DB::transaction(function () use ($gallery, $preset): void {
            $locked = Gallery::query()->whereKey($gallery->id)->lockForUpdate()->firstOrFail();
            $locked->update([
                ...$preset->birthAttributes(),
                'gallery_preset_id' => $preset->id,
            ]);
        });

        AuditLogger::record(
            event: 'gallery_preset.applied',
            actor: auth('staff')->user(),
            context: ['preset' => $preset->public_id],
            subject: $gallery->public_id,
        );

        LiveUpdate::publish();

        return back();
    }

    /**
     * Die Galerie traegt ein Datum, die Vorlage eine Spanne. Uebersetzt wird
     * der Abstand zwischen Anlage und Ablauf — das ist, was diese Galerie
     * mitbekommen hat, und nicht die Restlaufzeit von heute aus.
     *
     * @return array{expiry_mode: string, expiry_days: int|null}
     */
    private function expiryOf(Gallery $gallery): array
    {
        if ($gallery->expires_at === null) {
            return ['expiry_mode' => 'never', 'expiry_days' => null];
        }

        return [
            'expiry_mode' => 'days',
            'expiry_days' => max(1, (int) round($gallery->created_at->startOfDay()->diffInDays($gallery->expires_at->startOfDay()))),
        ];
    }

    public function update(Request $request, GalleryPreset $galleryPreset): RedirectResponse
    {
        $this->authorizeSettings();

        $galleryPreset->update($this->validated($request));

        return back();
    }

    /**
     * G-16: der Startpunkt, mit dem "Galerie anlegen" beginnt. Genau eine
     * Vorlage traegt ihn — den Ausschluss erzwingt der partielle Unique-Index
     * auf gallery_presets, hier steht nur, welche der beiden Zeilen weicht.
     */
    public function markDefault(GalleryPreset $galleryPreset): RedirectResponse
    {
        $this->authorizeSettings();

        DB::transaction(function () use ($galleryPreset) {
            GalleryPreset::query()->where('is_default', true)->update(['is_default' => false]);
            $galleryPreset->update(['is_default' => true]);
        });

        return back();
    }

    public function destroy(GalleryPreset $galleryPreset): RedirectResponse
    {
        $this->authorizeSettings();

        AuditLogger::record(
            event: 'gallery_preset.deleted',
            actor: auth('staff')->user(),
            context: ['name' => $galleryPreset->name],
            subject: $galleryPreset->public_id,
        );

        $galleryPreset->delete();

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'expiry_mode' => ['required', Rule::in(GalleryPreset::MODES)],
            'expiry_days' => ['nullable', 'integer', 'min:1', 'max:3650', 'required_if:expiry_mode,days'],
            'downloads_enabled' => ['nullable', 'boolean'],
            'lists_enabled' => ['nullable', 'boolean'],
            'comments_enabled' => ['nullable', 'boolean'],
            'design' => ['nullable', 'array'],
            ...GalleryDesign::rules('design'),
            'sets' => ['nullable', 'array', 'max:20'],
            'sets.*.name' => ['required', 'string', 'max:120'],
            'sets.*.access' => ['required', Rule::in([GallerySet::INTERNAL, GallerySet::GUESTS])],
            'view_mode' => ['nullable', Rule::in(['none', 'text', 'logo', 'locked'])],
            'watermark_text' => ['nullable', 'string', 'max:80'],
            'download_rule' => ['nullable', Rule::in(['open', 'after_payment', 'off'])],
            'download_sizes' => ['nullable', 'array', 'min:1'],
            'download_sizes.*' => ['string', Rule::enum(ZipBuildSize::class)],
            ...GalleryPermissions::rules(),
            'permissions' => ['nullable', 'array'],
            'intro_enabled' => ['nullable', 'boolean'],
            'expiry_reminder' => ['nullable', 'boolean'],
            'album_extra_price_cents' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'mail_template_family_id' => ['nullable', 'string', Rule::exists('document_templates', 'family_id')->where('type', 'mail')],
        ]);
    }
}

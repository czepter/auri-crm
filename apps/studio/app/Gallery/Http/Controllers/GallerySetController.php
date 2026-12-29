<?php

namespace App\Gallery\Http\Controllers;

use App\Gallery\Actions\DeleteGallerySet;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryGridPref;
use App\Gallery\Models\GallerySet;
use App\Http\Controllers\Controller;
use App\Media\Enums\ZipBuildStatus;
use App\Media\Models\ZipBuild;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class GallerySetController extends Controller
{
    public function store(Request $request, Gallery $gallery): RedirectResponse
    {
        $this->authorize('manageMedia', $gallery);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('gallery_sets', 'name')
                ->where('gallery_id', $gallery->id)],
            'description' => ['nullable', 'string', 'max:500'],
        ], self::nameMessages());

        $gallery->sets()->create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'position' => 1 + (int) $gallery->sets()->max('position'),
        ]);

        return back()->with('status', __('gallery.set_saved'));
    }

    public function update(Request $request, Gallery $gallery, GallerySet $set): RedirectResponse
    {
        $this->authorize('manageMedia', $gallery);
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80', Rule::unique('gallery_sets', 'name')
                ->where('gallery_id', $gallery->id)->ignore($set->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'sort_key' => ['sometimes', Rule::in(['taken_at', 'filename'])],
            'sort_dir' => ['sometimes', Rule::in(['asc', 'desc'])],
            'access' => ['sometimes', Rule::in([GallerySet::INTERNAL, GallerySet::GUESTS])],
        ], self::nameMessages());

        DB::transaction(function () use ($gallery, $set, $validated) {
            $set->update($validated);

            if ($set->wasChanged('access')) {
                ZipBuild::query()
                    ->where('guests', true)
                    ->whereIn('status', [ZipBuildStatus::Ready->value, ZipBuildStatus::Building->value])
                    ->whereIn('gallery_version_id', $gallery->versions()->select('id'))
                    ->update(['status' => ZipBuildStatus::Stale->value]);
            }
        });

        return match (true) {
            isset($validated['access']) => back()->with('status', __('gallery.access_saved')),
            isset($validated['name']) => back()->with('status', __('gallery.set_saved')),
            default => back(),
        };
    }

    public function reorder(Request $request, Gallery $gallery): RedirectResponse
    {
        $this->authorize('manageMedia', $gallery);

        $validated = $request->validate([
            'order' => ['required', 'list', 'size:'.$gallery->sets()->count()],
            'order.*' => ['required', 'string', 'distinct', Rule::in($gallery->sets()->pluck('public_id'))],
        ]);

        foreach ($validated['order'] as $position => $publicId) {
            $gallery->sets()->where('public_id', $publicId)->update(['position' => $position]);
        }

        return back();
    }

    public function density(Request $request, Gallery $gallery, GallerySet $set): RedirectResponse
    {
        $this->authorize('manageMedia', $gallery);
        $validated = $request->validate([
            'density' => ['required', Rule::in(['small', 'medium', 'large'])],
        ]);

        GalleryGridPref::query()->updateOrCreate(
            ['user_id' => auth('staff')->id(), 'gallery_set_id' => $set->id],
            ['density' => $validated['density']],
        );

        return back();
    }

    public function destroy(Request $request, Gallery $gallery, GallerySet $set, DeleteGallerySet $delete): RedirectResponse
    {
        $this->authorize('manageMedia', $gallery);
        if ($gallery->sets()->count() === 1) {
            throw ValidationException::withMessages(['set' => __('gallery.last_set')]);
        }

        $validated = $request->validate([
            'target_set_id' => ['required', 'string'],
        ]);

        $target = $gallery->sets()->whereKeyNot($set->id)
            ->where('public_id', $validated['target_set_id'])->firstOrFail();

        $delete($set, $target);

        return back();
    }

    /** @return array<string, string> */
    private static function nameMessages(): array
    {
        return [
            'name.required' => __('gallery.set_name_required'),
            'name.unique' => __('gallery.set_name_taken'),
            'description.max' => __('gallery.set_description_max'),
        ];
    }
}

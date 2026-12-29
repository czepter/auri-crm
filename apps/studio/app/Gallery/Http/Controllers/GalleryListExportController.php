<?php

namespace App\Gallery\Http\Controllers;

use App\Gallery\Actions\StartZipBuild;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Http\Controllers\Controller;
use App\Media\Enums\ZipBuildSize;
use App\Media\Enums\ZipBuildStatus;
use App\Media\Models\Asset;
use App\Media\Models\ZipBuildPart;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GalleryListExportController extends Controller
{
    public function filenames(Gallery $gallery, string $list): Response
    {
        $this->authorize('manageMedia', $gallery);

        $found = $this->findList($gallery, $list);
        abort_unless($gallery->currentVersion !== null, 404);

        $keys = $found->knownKeys();
        $assetsByKey = Asset::query()
            ->where('gallery_id', $gallery->id)
            ->whereIn('key', $keys)
            ->pluck('filename', 'key');

        $filenames = $keys
            ->map(fn (string $key) => $assetsByKey[$key] ?? basename($key))
            ->unique()
            ->values();

        $slug = Str::slug($gallery->title !== '' && $gallery->title !== null ? $gallery->title : 'galerie', '-', 'de') ?: 'galerie';

        return response($filenames->implode("\n"), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$slug}-auswahl.txt\"",
        ]);
    }

    public function download(Gallery $gallery, string $list, StartZipBuild $startZip): RedirectResponse
    {
        $this->authorize('manageMedia', $gallery);

        $version = $gallery->currentVersion;
        abort_if($version === null, 404);

        $found = $this->findList($gallery, $list);
        abort_if($found->pictureCount() === 0, 422);

        $startZip(
            $version,
            ZipBuildSize::Original,
            $found,
            null,
            GalleryDownloadController::PARTS_LIVE_HOURS,
            guests: false,
            enforceSizeGate: false,
        );

        return back();
    }

    public function part(Gallery $gallery, string $list, ZipBuildPart $zipBuildPart): StreamedResponse
    {
        $this->authorize('manageMedia', $gallery);

        $found = $this->findList($gallery, $list);
        $build = $zipBuildPart->zipBuild;

        abort_unless(
            $build !== null
            && $build->galleryVersion?->gallery_id === $gallery->id
            && $build->gallery_list_id === $found->id
            && $build->status === ZipBuildStatus::Ready,
            404,
        );

        $slug = Str::slug((string) $gallery->title, '-', 'de') ?: 'galerie';
        $part = $build->parts()->count() > 1 ? "-teil-{$zipBuildPart->part_number}" : '';

        return Storage::disk('media')->download(
            $zipBuildPart->key,
            "{$slug}-auswahl{$part}.zip",
            ['Content-Type' => 'application/zip'],
        );
    }

    private function findList(Gallery $gallery, string $list): GalleryList
    {
        $found = GalleryList::query()
            ->where('gallery_id', $gallery->id)
            ->where('public_id', $list)
            ->with('items')
            ->firstOrFail();

        $found->setRelation('gallery', $gallery);

        return $found;
    }
}

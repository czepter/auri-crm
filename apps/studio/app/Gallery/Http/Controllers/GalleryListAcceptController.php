<?php

namespace App\Gallery\Http\Controllers;

use App\Gallery\Actions\AcceptGalleryList;
use App\Gallery\Models\Gallery;
use App\Gallery\Models\GalleryList;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

class GalleryListAcceptController extends Controller
{
    public function store(Gallery $gallery, string $list, AcceptGalleryList $accept): RedirectResponse
    {
        $this->authorize('manageMedia', $gallery);

        $accept(
            GalleryList::query()->where('gallery_id', $gallery->id)->where('public_id', $list)->firstOrFail(),
            auth('staff')->user(),
        );

        return back();
    }
}

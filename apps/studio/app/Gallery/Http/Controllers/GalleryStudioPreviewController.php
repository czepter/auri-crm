<?php

namespace App\Gallery\Http\Controllers;

use App\Gallery\Models\Gallery;
use App\Gallery\Support\GalleryPreviewPass;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Exchanges a single-use studio preview handoff for a studio-only session pass. */
class GalleryStudioPreviewController extends Controller
{
    public function __invoke(Request $request, Gallery $gallery, GalleryPreviewPass $pass): JsonResponse
    {
        $token = $request->input('token');
        $studioPass = $pass->redeemStudioHandoff($gallery, is_string($token) ? $token : null);

        abort_if($studioPass === null, 404);

        return response()
            ->json(['pass' => $studioPass, 'gallery' => $gallery->public_id])
            ->header('Cache-Control', 'no-store');
    }
}

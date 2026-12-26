<?php

namespace App\Gallery\Http\Controllers;

use App\Gallery\Models\GalleryVersion;
use App\Gallery\Support\GalleryMailImage;
use App\Gallery\Support\GalleryWatermark;
use App\Gallery\Support\WithheldAssets;
use App\Http\Controllers\Controller;
use App\Media\Support\ImageVariant;
use Illuminate\Http\Response;

class GalleryMailImageController extends Controller
{
    public function __invoke(GalleryVersion $galleryVersion, string $key): Response
    {
        abort_unless(GalleryMailImage::serves($galleryVersion, $key), 404);
        abort_if(WithheldAssets::keys($galleryVersion->gallery, [$key]) !== [], 404);

        $watermark = GalleryWatermark::for($galleryVersion->gallery);

        return response(ImageVariant::deliver($key, GalleryMailImage::WIDTH, 'jpeg', $watermark), 200, [
            'Content-Type' => ImageVariant::mimeType('jpeg'),
            // Short, so a withdrawn gallery stops showing in mails already sent.
            'Cache-Control' => 'private, max-age=300',
        ]);
    }
}
